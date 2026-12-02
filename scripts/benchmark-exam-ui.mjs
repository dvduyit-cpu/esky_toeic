import {createServer} from 'vite';
import vue from '@vitejs/plugin-vue';
import {readFileSync,writeFileSync,mkdtempSync,rmSync,existsSync,mkdirSync} from 'node:fs';
import {resolve,join,dirname} from 'node:path';
import {tmpdir} from 'node:os';
import {spawn} from 'node:child_process';
import {createHash} from 'node:crypto';
const chrome=process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const file=resolve('.exam-performance.html');
if(existsSync(file))throw new Error('Temporary benchmark page already exists.');
const profile=mkdtempSync(join(tmpdir(),'toeic-performance-'));
const data=JSON.parse(readFileSync('database/seeders/data/toeic-ets-2026-test-1.json','utf8'));
const questions=data.questions.map(row=>{
 const media=data.groups[row.group]?.media_path;
 const optimized=media?'optimized/v2/'+createHash('sha1').update(media).digest('hex')+'.webp':null;
 return {id:row.number,number:row.number,part:row.part,kind:'mcq',content:row.content,options:row.options,question_group_id:row.group,passage:data.groups[row.group]?.passage,media_path:media,display_media_path:optimized&&existsSync(join('storage/app/public',optimized))?optimized:media};
});
const script=`
import {createApp,h,ref,computed,nextTick,KeepAlive} from 'vue';
import ExamPaper from '/resources/js/Components/ExamPaper.vue';
import {examSections} from '/resources/js/exam-paper.js';
const sections=examSections(${JSON.stringify(questions)},'toeic');
const active=ref('1'),current=ref(null),answers=ref({});
const section=computed(()=>sections.find(part=>part.key===active.value));
const metrics={};
window.addEventListener('error',event=>{document.body.insertAdjacentHTML('beforeend','<pre id="failure">'+event.message+'</pre>');});
createApp({setup(){return()=>h('div',{class:'exam-workspace',style:'height:720px'},[h('div',{class:'exam-columns'},[h('main',{class:'exam-paper'},[h(KeepAlive,{max:7},{default:()=>h(ExamPaper,{key:active.value,section:section.value,track:'toeic',currentQuestion:current.value,modelValue:answers.value,'onUpdate:modelValue':value=>answers.value=value})})]),h('aside',{class:'exam-navigator'},'Answer sheet')])]);}}).mount('#app');
const paint=async()=>{await nextTick();await new Promise(requestAnimationFrame);await new Promise(requestAnimationFrame);};
async function measure(name,action){const start=performance.now();action();await paint();metrics[name]=Math.round((performance.now()-start)*10)/10;}
async function materialReady(name){const start=performance.now();const images=[...document.querySelectorAll('.exam-paper img')];await Promise.all(images.map(image=>image.decode().catch(()=>{})));await paint();metrics[name]=Math.round((performance.now()-start)*10)/10;metrics.materialErrors=images.filter(image=>!image.naturalWidth).length;}
await paint();
await measure('part7FirstPaintMs',()=>{active.value='7';current.value=147;});
metrics.part7MountedQuestions=document.querySelectorAll('.question-card').length;
await measure('answerSelectionMs',()=>{document.querySelector('.answer-option input')?.click();});
await measure('jumpToQuestion200Ms',()=>{current.value=200;});
metrics.question200Visible=!!document.getElementById('exam-question-200');
await materialReady('question200MaterialReadyMs');
metrics.question200TotalMs=Math.round((metrics.jumpToQuestion200Ms+metrics.question200MaterialReadyMs)*10)/10;
await measure('returnToPart1Ms',()=>{active.value='1';current.value=1;});
await measure('part7CachedSwitchMs',()=>{active.value='7';current.value=147;});
await measure('nextPassageMs',()=>{document.querySelector('.reading-group-navigation button:last-child')?.click();});
await materialReady('nextPassageMaterialReadyMs');
metrics.nextPassageTotalMs=Math.round((metrics.nextPassageMs+metrics.nextPassageMaterialReadyMs)*10)/10;
window.__benchmarkReport=metrics;
`;
let server,browser,socket;
try{
 writeFileSync(file,`<!doctype html><html><head><meta charset="utf-8"><style>${readFileSync('resources/css/app.css','utf8')}</style></head><body style="--theme-color:#0f766e;--theme-on-primary:white"><div id="app"></div><script type="module">${script}</script></body></html>`);
 server=await createServer({configFile:false,plugins:[vue()],server:{host:'127.0.0.1',port:0,open:false},logLevel:'error'});
 await server.listen();
 const address=server.httpServer.address();
 browser=spawn(chrome,['--headless','--disable-gpu','--no-first-run','--disable-background-timer-throttling','--disable-renderer-backgrounding','--remote-debugging-port=0',`--user-data-dir=${profile}`,'--window-size=1440,1000','about:blank'],{windowsHide:true,stdio:'ignore'});
 const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
 const portFile=join(profile,'DevToolsActivePort');
 for(let i=0;!existsSync(portFile)&&i<100;i++)await sleep(100);
 const port=readFileSync(portFile,'utf8').split('\n')[0];
 const tabs=await fetch(`http://127.0.0.1:${port}/json/list`).then(response=>response.json());
 socket=new WebSocket(tabs.find(tab=>tab.type==='page').webSocketDebuggerUrl);
 await new Promise((resolve,reject)=>{socket.addEventListener('open',resolve,{once:true});socket.addEventListener('error',reject,{once:true});});
 let sequence=0;const waiting=new Map();
 socket.addEventListener('message',event=>{const message=JSON.parse(event.data);if(waiting.has(message.id)){const {resolve,reject}=waiting.get(message.id);waiting.delete(message.id);message.error?reject(new Error(message.error.message)):resolve(message.result);}});
 const call=(method,params={})=>new Promise((resolve,reject)=>{const id=++sequence;waiting.set(id,{resolve,reject});socket.send(JSON.stringify({id,method,params}));});
 await call('Page.enable');
 const cpuThrottle=Number(process.env.CPU_THROTTLE || 1);
 await call('Emulation.setCPUThrottlingRate',{rate:cpuThrottle});
 await call('Page.bringToFront');
 await call('Page.navigate',{url:`http://127.0.0.1:${address.port}/.exam-performance.html`});
 let report;
 for(let i=0;i<300;i++){
  await sleep(100);
  const result=await call('Runtime.evaluate',{expression:'window.__benchmarkReport || null',returnByValue:true});
  if(result.result.value){report=result.result.value;break;}
 }
 if(!report){const result=await call('Runtime.evaluate',{expression:'document.body.innerText.slice(-1500)',returnByValue:true});throw new Error('Browser benchmark did not finish: '+result.result.value);}
 mkdirSync('storage/app/exports',{recursive:true});
 writeFileSync('storage/app/exports/exam-performance.json',JSON.stringify({environment:'Local Chromium, 200-question fixture; excludes production host/network latency',cpuThrottle,...report},null,2));
 console.log(JSON.stringify(report));
 socket.send(JSON.stringify({id:++sequence,method:'Browser.close'}));
 if(Object.entries(report).some(([key,value])=>key.endsWith('Ms')&&value>2000)||report.part7MountedQuestions>5||!report.question200Visible||report.materialErrors)throw new Error('Exam interaction performance target failed.');
}finally{
 socket?.close();
 if(browser){await new Promise(resolve=>{if(browser.exitCode!==null)return resolve();browser.once('exit',resolve);setTimeout(()=>{browser.kill();resolve();},1500);});}
 await server?.close();
 rmSync(file,{force:true});
 if(dirname(resolve(profile))!==resolve(tmpdir()))throw new Error('Unsafe temporary profile path');
 rmSync(profile,{recursive:true,force:true,maxRetries:5,retryDelay:100});
}
