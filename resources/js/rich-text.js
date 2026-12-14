const tags = new Set(['P','BR','DIV','STRONG','B','EM','I','U','S','UL','OL','LI','BLOCKQUOTE','H2','H3','TABLE','THEAD','TBODY','TR','TH','TD','SUB','SUP']);
const cache = new Map();
export function withoutQuestionNumber(html) {
 const doc = new DOMParser().parseFromString(html, 'text/html');
 const prefix = doc.body.textContent.match(/^\s*\d{1,4}[.)]\s+/);
 if (!prefix) return html;
 const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
 let remaining = prefix[0].length;
 while (remaining > 0 && walker.nextNode()) {
  const node = walker.currentNode;
  const count = Math.min(remaining, node.textContent.length);
  node.textContent = node.textContent.slice(count);
  remaining -= count;
 }
 return doc.body.innerHTML;
}

export function safeRichText(value) {
 const source = String(value || '');
 if (cache.has(source)) return cache.get(source);
 if (!/[<&]/.test(source)) return source.replace(/>/g,'&gt;').replace(/[-\u2013\u2014]{3,}/g, '_______');
 const doc = new DOMParser().parseFromString(source, 'text/html');
 function clean(node) {
  if (node.nodeType === 3) return document.createTextNode(node.textContent.replace(/[-\u2013\u2014]{3,}/g, '_______'));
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
