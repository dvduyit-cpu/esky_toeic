import test from 'node:test';
import assert from 'node:assert/strict';
import {safeRichText} from '../../resources/js/rich-text.js';

test('plain questions and answers bypass HTML parsing while remaining safe',()=>{
 const previous=globalThis.DOMParser;
 globalThis.DOMParser=class{constructor(){throw new Error('Plain text should not create an HTML document');}};
 try{
  assert.equal(safeRichText('Choose the correct answer.'),'Choose the correct answer.');
  assert.equal(safeRichText('A > B'),'A &gt; B');
  assert.equal(safeRichText(''),'');
 }finally{if(previous)globalThis.DOMParser=previous;else delete globalThis.DOMParser;}
});
