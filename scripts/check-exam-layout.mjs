import { readFileSync, writeFileSync, mkdtempSync, rmSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { pathToFileURL } from 'node:url';
import { execFileSync } from 'node:child_process';

// A browser layout regression check with the real stylesheet and exam DOM structure.
const chrome = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!existsSync(chrome)) throw new Error('Set CHROME_PATH to a Chromium browser executable.');
const directory = mkdtempSync(join(tmpdir(), 'toeic-layout-'));
const css = readFileSync(resolve('resources/css/app.css'), 'utf8');
const tabs = Array.from({length:7}, (_,i) => `<button><strong>Part ${i+1}</strong><small>30 questions</small></button>`).join('');
const nav = Array.from({length:7}, (_,part) => `<div class="exam-nav-part"><button class="exam-nav-part-title">Part ${part+1}</button><div class="exam-question-grid">${Array.from({length:30},(_,i) => `<button class="${i===0?'current':''}">${part*30+i+1}</button>`).join('')}</div></div>`).join('');
const cards = Array.from({length:20},(_,i) => `<fieldset class="card question-card"><legend>Question ${i+1}</legend><p class="question-content">Choose the best answer.</p>${['A','B','C','D'].map(key=>`<label class="answer-option"><input type="radio"><strong>${key}.</strong><span>Example answer</span></label>`).join('')}</fieldset>`).join('');
const markup = `<div class="candidate-shell"><main class="candidate-content"><div class="exam-guard"><div class="exam-protected-content"><div class="exam-workspace"><header class="attempt-toolbar exam-fixed-header"><div class="exam-candidate-name"><small>Role: Candidate</small><span>Full name</span><strong>Candidate</strong></div><div><span>Candidate ID</span><strong>123456</strong></div><div class="exam-header-part"><label>Current part</label><select><option>Part 1</option></select></div><div class="exam-header-clock"><span>Time remaining</span><strong>114:32</strong></div><div class="exam-header-progress"><span>Answered</span><strong>14 / 200</strong></div><div class="exam-header-actions"><span>Saved</span><div class="actions"><button class="secondary">Retry save</button><button>Submit</button></div></div></header><nav class="exam-part-tabs">${tabs}</nav><div class="exam-columns"><div class="exam-paper"><header class="exam-section-heading"><h2>Part 1</h2></header><div class="reading-split listening-row"><aside class="reading-passage-panel"><header class="reading-passage-heading">Source material</header><div class="reading-passage-body"><p>Listening material</p></div></aside><div class="reading-answer-panel">${cards}</div></div></div><aside class="exam-navigator"><div class="exam-nav-title"><h2>Answer sheet</h2><strong>7%</strong></div><p>Answered 14 / 200 questions</p><div class="exam-progress"></div><div class="exam-nav-legend">Answered / Unanswered</div><div class="exam-nav-parts">${nav}</div><button class="exam-submit">Submit exam</button></aside></div></div></div></div></main></div>`;
const checks = `setTimeout(()=>{
 const header=document.querySelector('.exam-fixed-header'), paper=document.querySelector('.exam-paper'), nav=document.querySelector('.exam-navigator'), parts=document.querySelector('.exam-nav-parts');
 const frame=document.querySelector('.exam-workspace'), frameBefore=frame.getBoundingClientRect();
 const original=paper.innerHTML;
 paper.innerHTML='<header class="exam-section-heading"><h2>Part 5</h2></header><p>Short question</p>';
 const frameAfter=frame.getBoundingClientRect();
 const frameStable=Math.abs(frameBefore.width-frameAfter.width)<1&&Math.abs(frameBefore.height-frameAfter.height)<1;
 paper.innerHTML=original;
 const start=header.getBoundingClientRect().top;
 paper.scrollTop=900;parts.scrollTop=600;
 const bounds=nav.getBoundingClientRect();
 const cells=[...document.querySelectorAll('.exam-question-grid button')];
 const row=[...paper.querySelectorAll('.listening-row .question-card')].slice(0,3).map(card=>card.getBoundingClientRect());
 const threeAcross=row.length===3&&row.every(box=>Math.abs(box.top-row[0].top)<1)&&row[1].left>row[0].left;
 const answerSheetRight=innerWidth<=900 || bounds.left>=paper.getBoundingClientRect().right;
 const report={threeAcross,answerSheetRight,width:innerWidth,height:innerHeight,frameStable,headerFixed:Math.abs(header.getBoundingClientRect().top-start)<1,bodyFits:document.documentElement.scrollWidth<=innerWidth+1&&document.documentElement.scrollHeight<=innerHeight+1,paperScrolls:paper.scrollTop>0,paperHeight:paper.clientHeight,navFits:bounds.left>=0&&bounds.right<=innerWidth+1,cellsFit:cells.every(cell=>{const grid=cell.closest('.exam-question-grid').getBoundingClientRect(),box=cell.getBoundingClientRect();return box.left>=grid.left-1&&box.right<=grid.right+1;}),separateAreas:paper.getBoundingClientRect().top>=document.querySelector('.exam-part-tabs').getBoundingClientRect().bottom-1};
 document.body.insertAdjacentHTML('beforeend','<pre id="report">'+JSON.stringify(report)+'</pre>');
},50);`;
try {
 const workspace = markup.match(/<div class="exam-workspace">([\s\S]+)<\/div><\/div><\/div><\/main><\/div>$/)[1];
 const admin = `<div class="shell"><div class="main-shell"><header class="topbar">Admin</header><main class="content"><div class="exam-workspace admin-exam-preview">${workspace}</div></main></div></div>`;
 for (const [kind,body] of [['candidate',markup],['admin',admin]]) {
 for (const size of ['1920,1080','1280,720','540,844']) {
  const file = join(directory,'layout.html');
  writeFileSync(file,`<!doctype html><html style="--theme-color:#0f766e;--theme-on-primary:#fff"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style></head><body>${body}<script>${checks}</script></body></html>`);
  const output = execFileSync(chrome,['--headless','--disable-gpu','--no-first-run','--disable-background-networking',`--user-data-dir=${join(directory,size)}`,`--window-size=${size}`,'--virtual-time-budget=1000','--dump-dom',pathToFileURL(file).href],{encoding:'utf8',windowsHide:true,timeout:20000,maxBuffer:4*1024*1024,stdio:['ignore','pipe','pipe']});
  const match = [...output.matchAll(/<pre id="report">(\{[^<]+\})<\/pre>/g)].at(-1);
  if (!match) throw new Error('Browser did not produce a layout report.');
  const result = JSON.parse(match[1]);
  console.log(JSON.stringify({kind,...result}));
  if (!result.threeAcross || !result.answerSheetRight || !result.frameStable || !result.headerFixed || !result.bodyFits || !result.paperScrolls || !result.navFits || !result.cellsFit || !result.separateAreas || result.paperHeight<100) throw new Error(`Layout regression at ${kind} ${size}`);
 }
 }
} finally {
 if (dirname(resolve(directory)) !== resolve(tmpdir())) throw new Error('Refusing to clean outside the temporary directory.');
 rmSync(directory,{recursive:true,force:true});
}
