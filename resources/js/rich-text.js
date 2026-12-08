const tags = new Set(['P','BR','DIV','STRONG','B','EM','I','U','S','UL','OL','LI','BLOCKQUOTE','H2','H3','TABLE','THEAD','TBODY','TR','TH','TD','SUB','SUP']);
const cache = new Map();
export function safeRichText(value) {
 const source = String(value || '');
 if (cache.has(source)) return cache.get(source);
 if (!/[<&]/.test(source)) return source.replace(/>/g,'&gt;');
 const doc = new DOMParser().parseFromString(source, 'text/html');
 function clean(node) {
  if (node.nodeType === 3) return document.createTextNode(node.textContent);
  const result = document.createElement(tags.has(node.nodeName) ? node.nodeName.toLowerCase() : 'span');
  if (['SCRIPT','STYLE','IFRAME','OBJECT','SVG','MATH'].includes(node.nodeName)) return document.createTextNode('');
  const alignment = node.style?.textAlign || node.getAttribute?.('align');
  if (['left','center','right','justify'].includes(alignment)) result.setAttribute('align', alignment);
  for (const child of node.childNodes) result.append(clean(child));
  return result;
 }
 const output = document.createElement('div');
 for (const node of doc.body.childNodes) output.append(clean(node));
 const result = output.innerHTML;
 if (cache.size >= 512) cache.delete(cache.keys().next().value);
 cache.set(source,result);
 return result;
}
