import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveBlankReferences } from '../../resources/js/blank-references.js';

const group = (labels = ['143','144']) => ({passage:`<p data-label="[143]">Text [${labels[0]}] and [${labels[1]}]</p>`,questions:labels.map((label,index)=>({id:index+1,part:6,number:135+index,content:`Choose [${label}]`,options:{A:'Original'},correct_option:'A'}))});
test('legacy references change together without touching IDs, answers or source',()=>{
 const original=group(), snapshot=structuredClone(original);
 const result=resolveBlankReferences(original);
 assert.deepEqual(result.issues,[]);
 assert.equal(result.group.passage,'<p data-label="[143]">Text [135] and [136]</p>');
 assert.equal(result.group.questions[0].content,'Choose [135]');
 assert.equal(result.group.questions[0].id,original.questions[0].id);
 assert.deepEqual(result.group.questions[0].options,original.questions[0].options);
 assert.equal(result.group.questions[0].correct_option,'A');
 assert.deepEqual(original,snapshot);
});
test('fixed tokens resolve by their reference rather than question order',()=>{
 const original=group();original.passage='Text {{blank_1}} then {{blank_2}}';
 original.questions[0].content='Choose {{blank_2}}';original.questions[1].content='Choose {{blank_1}}';
 const result=resolveBlankReferences(original);
 assert.deepEqual(result.issues,[]);
 assert.equal(result.group.passage,'Text [136] then [135]');
});
test('ambiguous, missing and duplicate references leave the group unchanged',()=>{
 for(const original of [group(['143','143']),{...group(),passage:'Image only'}, {...group(),passage:'Text [145] [146]'}]) {
  const result=resolveBlankReferences(original);
  assert.ok(result.issues.length);assert.equal(result.group,original);
 }
});
