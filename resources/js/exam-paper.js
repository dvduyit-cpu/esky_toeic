export const mediaUrl = value => typeof value === 'string' && /^(?!.*\.\.)[a-zA-Z0-9_/-]+\.(mp3|wav|ogg|png|jpe?g|webp)$/i.test(value) ? '/storage/' + value : null;

export function scrollToExamQuestion(id) {
 const paper = document.querySelector('.exam-paper');
 const target = document.getElementById(`exam-question-${id}`);
 if (!paper || !target) return;
 const top = target.getBoundingClientRect().top - paper.getBoundingClientRect().top + paper.scrollTop - 12;
 paper.scrollTo({top,behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
 target.focus({preventScroll:true});
}

export function groupQuestions(questions, track) {
 // Independent listening items share a row of three; conversations keep their source group.
 if (track === 'toeic' && questions.length && [1,2].includes(Number(questions[0].part))) {
  const rows=[];
  for(let index=0;index<questions.length;index+=3) {
   rows.push({key:`listening-${questions[index].id}`,split:false,questions:questions.slice(index,index+3)});
  }
  return rows;
 }
 const groups = [];
 for (const question of questions) {
  const material = track === 'toeic' ? Number(question.part) !== 5 : ['reading','listening'].includes(question.skill);
  const split = material && !!(question.passage || mediaUrl(question.media_path));
  const shared = track === 'toeic' && [3,4,6,7].includes(Number(question.part));
  const key = shared && question.question_group_id ? `group-${question.question_group_id}` : split ? JSON.stringify([question.passage || '',question.media_path || '']) : `question-${question.id}`;
  const previous = groups[groups.length - 1];
  if (previous?.key === key) previous.questions.push(question);
  else groups.push({key,split,passage:question.passage,media_path:question.media_path,display_media_path:question.display_media_path,questions:[question]});
 }
 return groups;
}

export function examSections(questions, track) {
 const numbered = questions.map((question,index) => ({...question,number:index+1}));
 return track === 'toeic'
  ? Array.from({length:7},(_,index) => ({key:String(index+1),label:`Part ${index+1}`,questions:numbered.filter(question => Number(question.part) === index+1)}))
  : [...new Set(numbered.map(question => question.skill || 'general'))].map(skill => ({key:skill,label:({listening:'Listening',reading:'Reading',writing:'Writing',speaking:'Speaking'})[skill] || 'Exam',name:'Questions',questions:numbered.filter(question => (question.skill || 'general') === skill)}));
}
