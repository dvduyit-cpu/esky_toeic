import test from 'node:test';
import assert from 'node:assert/strict';
import {groupQuestions, examSections, mediaUrl, scrollToExamQuestion} from '../../resources/js/exam-paper.js';

test('conversation questions share one material panel and preserve numbering', () => {
 const questions = [1,2,3].map(id => ({id,part:3,question_group_id:42,media_path:'audio/conversation.mp3'}));
 const section = examSections(questions,'toeic')[2];
 const groups = groupQuestions(section.questions,'toeic');
 assert.equal(groups.length,1);
 assert.equal(groups[0].split,true);
 assert.deepEqual(groups[0].questions.map(q => q.number),[1,2,3]);
 assert.equal(examSections(questions,'toeic').length,7);
});

test('different conversations stay separate even when their source files match', () => {
 const groups = groupQuestions([{id:1,part:3,question_group_id:1,media_path:'audio/shared.mp3'},{id:2,part:3,question_group_id:2,media_path:'audio/shared.mp3'}],'toeic');
 assert.equal(groups.length,2);
});

test('photograph and response parts show three independent questions in each row', () => {
 for(const part of [1,2]){
  const questions=Array.from({length:7},(_,index)=>({id:index+1,part,media_path:`images/${index+1}.png`}));
  const groups=groupQuestions(questions,'toeic');
  assert.deepEqual(groups.map(group=>group.questions.length),[3,3,1]);
  assert.ok(groups.every(group=>!group.split));
  assert.deepEqual(groups.flatMap(group=>group.questions.map(q=>q.id)),[1,2,3,4,5,6,7]);
 }
});

test('older snapshots still group by shared material and Part 5 stays individual', () => {
 const questions = [1,2,3].map(id => ({id,part:3,media_path:'audio/conversation.mp3'}));
 assert.equal(groupQuestions(questions,'toeic').length,1);
 assert.equal(groupQuestions(questions.map(q=>({...q,part:5})),'toeic').length,3);
 assert.equal(mediaUrl('../private/audio.mp3'),null);
 assert.equal(mediaUrl('https://example.com/audio.mp3'),null);
});

test('question navigation scrolls only the paper and focuses without moving the header', () => {
 let requestedScroll, requestedFocus;
 const paper = {scrollTop:300,getBoundingClientRect:()=>({top:200}),scrollTo:value=>requestedScroll=value};
 const target = {getBoundingClientRect:()=>({top:900}),focus:value=>requestedFocus=value};
 globalThis.document = {querySelector:()=>paper,getElementById:()=>target};
 globalThis.window = {matchMedia:()=>({matches:true})};
 try {
  scrollToExamQuestion(3);
  assert.deepEqual(requestedScroll,{top:988,behavior:'auto'});
  assert.deepEqual(requestedFocus,{preventScroll:true});
 } finally {delete globalThis.document;delete globalThis.window;}
});
