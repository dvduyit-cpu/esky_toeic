import test from 'node:test';
import assert from 'node:assert/strict';
import {imageBounds} from '../../resources/js/image-bounds.js';
test('outer white margins are removed while internal whitespace stays intact',()=>{
 const pixels=new Uint8ClampedArray(100*100*4).fill(255);
 for(const [x,y] of [[20,10],[79,69]]){
  const i=(y*100+x)*4;pixels[i]=pixels[i+1]=pixels[i+2]=0;
 }
 assert.deepEqual(imageBounds(pixels,100,100),{left:17,top:7,width:66,height:66});
});
test('blank images and edge content preserve their complete bounds',()=>{
 const pixels=new Uint8ClampedArray(10*10*4).fill(255);
 assert.deepEqual(imageBounds(pixels,10,10),{left:0,top:0,width:10,height:10});
 for(const i of [0,(10*10-1)*4])pixels[i]=0;
 assert.deepEqual(imageBounds(pixels,10,10),{left:0,top:0,width:10,height:10});
});
