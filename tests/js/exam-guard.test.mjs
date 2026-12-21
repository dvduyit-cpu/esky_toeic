import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {parse, compileScript} from '@vue/compiler-sfc';
import {ref, computed, nextTick} from 'vue';

const {descriptor} = parse(fs.readFileSync(new URL('../../resources/js/Components/ExamGuard.vue', import.meta.url), 'utf8'));
const script = compileScript(descriptor, {id:'guard-test'}).content
 .replace(/^import .*?;\r?\n/gm, '').replace('export default', 'const component =');
function setup(overrides={}) {
 const document={hidden:false,fullscreenEnabled:false,documentElement:{},querySelectorAll:()=>[]};
 const context=vm.createContext({ref,computed,nextTick,onMounted:()=>{},onUnmounted:()=>{},router:{},document,window:{}});
 const component=vm.runInContext(`${script}\ncomponent;`,context);
 const props={mediaReady:true,submitting:false,enterExam:async()=>{},...overrides};
 return {guard:component.setup(props,{expose:()=>{},emit:()=>{}}),document,props};
}
test('entry waits for media and prevents duplicate clicks while the server is responding',async()=>{
 let calls=0,finish;
 const {guard,props}=setup({mediaReady:false,enterExam:()=>{calls++;return new Promise(resolve=>finish=resolve);}});
 await guard.resume();assert.equal(calls,0);assert.equal(guard.covered.value,true);
 props.mediaReady=true;
 const entering=guard.resume();await guard.resume();
 assert.equal(calls,1);assert.equal(guard.covered.value,true);
 finish();await entering;
 assert.equal(guard.covered.value,false);
 guard.cover('Hidden');await guard.resume();assert.equal(calls,1);
});
test('a lost entry response leaves content hidden and permits retry',async()=>{
 let calls=0;
 const {guard}=setup({enterExam:async()=>{if(++calls===1)throw new Error('timeout');}});
 await guard.resume();assert.equal(guard.covered.value,true);assert.equal(guard.started.value,false);
 assert.equal(guard.entryEnded.value,false);
 await guard.resume();assert.equal(calls,2);assert.equal(guard.covered.value,false);
});
test('expired and revoked entry errors offer reload instead of repeated entry',async()=>{
 for(const status of [401,403,409,419]) {
  let calls=0;
  const {guard}=setup({enterExam:async()=>{calls++;throw {response:{status}};}});
  await guard.resume();await guard.resume();
  assert.equal(calls,1);assert.equal(guard.entryEnded.value,true);assert.equal(guard.covered.value,true);
  assert.doesNotMatch(guard.fullscreenError.value,/Check your connection/);
 }
});
test('switching tabs during entry keeps content covered with a resume instruction',async()=>{
 const {guard,document}=setup({enterExam:async()=>{document.hidden=true;}});
 await guard.resume();
 assert.equal(guard.started.value,true);assert.equal(guard.covered.value,true);
 assert.equal(guard.reason.value,'Click resume to return to the exam.');
});
test('denied fullscreen does not start the timer',async()=>{
 let calls=0;
 const {guard,document}=setup({enterExam:async()=>{calls++;}});
 document.fullscreenEnabled=true;
 document.documentElement.requestFullscreen=async()=>{throw new Error('denied');};
 await guard.resume();assert.equal(calls,0);assert.equal(guard.covered.value,true);
});
