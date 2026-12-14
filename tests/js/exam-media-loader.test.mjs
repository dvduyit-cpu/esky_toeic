import test from 'node:test';
import assert from 'node:assert/strict';
import {preloadExamMedia,readyExamMedia,releaseExamMedia} from '../../resources/js/exam-media-loader.js';

test('preloads unique media with limited concurrency, retries failures and reuses downloads', async()=>{
 const originalFetch=globalThis.fetch, OriginalImage=globalThis.Image;
 let running=0,maxRunning=0,fail=true;
 const calls=[];
 globalThis.Image=class { async decode() {} };
 globalThis.fetch=async url=>{
  calls.push(url); running++; maxRunning=Math.max(maxRunning,running);
  await new Promise(resolve=>setTimeout(resolve,5)); running--;
  return {ok:!(url.endsWith('bad.png') && fail),blob:async()=>new Blob(['media'])};
 };
 const urls=['a.png','b.mp3','c.png','bad.png'];
 try {
  let progress;
  assert.deepEqual(await preloadExamMedia([...urls,'a.png'],{onProgress:value=>progress=value}),['bad.png']);
  assert.equal(progress.total,4); assert.equal(progress.completed,4);
  assert.ok(maxRunning<=3); assert.equal(readyExamMedia.size,3);
  fail=false;
  assert.deepEqual(await preloadExamMedia(urls),[]);
  assert.equal(calls.length,5); assert.equal(readyExamMedia.size,4);
  const controller=new AbortController(); controller.abort();
  await preloadExamMedia(['cancelled.png'],{signal:controller.signal});
  assert.equal(calls.length,5);
 } finally {
  releaseExamMedia(urls); globalThis.fetch=originalFetch;
  if(OriginalImage)globalThis.Image=OriginalImage;else delete globalThis.Image;
 }
 assert.equal(readyExamMedia.size,0);
});
