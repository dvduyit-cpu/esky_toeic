// Only text nodes are changed: numbers in HTML attributes and media URLs stay intact.
const marker = /\{\{blank_([1-9]\d*)\}\}|\[(\d+)\]/g;
const textParts = value => String(value || '').split(/(<[^>]*>)/g);
function references(value) {
 return textParts(value).filter((_, index) => index % 2 === 0)
  .flatMap(text => [...text.matchAll(marker)].map(match => match[1] ? `blank_${match[1]}` : match[2]));
}
function replace(value, mapping) {
 return textParts(value).map((text, index) => index % 2 ? text : text.replace(marker, (original, token, number) => {
  const target = mapping.get(token ? `blank_${token}` : number);
  return target === undefined ? original : `[${target}]`;
 })).join('');
}

export function resolveBlankReferences(group) {
 if (!group.questions.length || !group.questions.every(question => Number(question.part) === 6)) return {group, issues:[], mappings:[]};
 const issues = [], mapping = new Map();
 const passageRefs = references(group.passage);
 const questionRefs = group.questions.map(question => references(question.content));
 if (!passageRefs.length) issues.push('Không tìm thấy nhãn chỗ trống trong văn bản; nếu tư liệu là ảnh, cần kiểm tra ảnh thủ công.');
 if (passageRefs.length !== group.questions.length) issues.push('Số nhãn chỗ trống khác số câu hỏi trong cụm.');
 if (new Set(passageRefs).size !== passageRefs.length) issues.push('Nhãn chỗ trống trong bài đọc bị trùng.');
 questionRefs.forEach((refs, index) => {
  const question = group.questions[index];
  if (refs.length !== 1) issues.push(`Câu ${question.number}: cần đúng một nhãn chỗ trống trong lời hỏi.`);
  else if (!passageRefs.includes(refs[0])) issues.push(`Câu ${question.number}: nhãn không có trong bài đọc.`);
  else if (mapping.has(refs[0])) issues.push(`Câu ${question.number}: nhãn đã liên kết với câu khác.`);
  else if (!Number.isInteger(question.number)) issues.push('Thiếu số thứ tự câu trong đề.');
  else mapping.set(refs[0], question.number);
 });
 if (issues.length) return {group, issues, mappings:[]};
 return {
  issues:[], mappings:[...mapping].map(([source, number]) => ({source, number})),
  group:{...group,passage:replace(group.passage, mapping),questions:group.questions.map(question => ({...question,passage:replace(question.passage, mapping),content:replace(question.content, mapping)}))},
 };
}
