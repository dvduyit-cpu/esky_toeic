import { shallowReactive } from 'vue';

export const readyExamMedia = shallowReactive(new Map());

export async function preloadExamMedia(urls, { signal, onProgress = () => {} } = {}) {
 const unique = [...new Set(urls.filter(Boolean))];
 let completed = 0;
 const failed = [];
 const pending = [...unique];
 onProgress({ completed, total: unique.length, failed: [] });
 async function worker() {
  while (pending.length && !signal?.aborted) {
   const url = pending.shift();
   if (!readyExamMedia.has(url)) {
    const controller = new AbortController();
    const abort = () => controller.abort();
    signal?.addEventListener('abort', abort, { once: true });
    const timeout = setTimeout(abort, 60000);
    let objectUrl;
    try {
     const response = await fetch(url, { signal: controller.signal, credentials: 'same-origin' });
     if (!response.ok) throw new Error('Media download failed');
     const blob = await response.blob();
     if (!blob.size) throw new Error('Empty media');
     objectUrl = URL.createObjectURL(blob);
     if (/\.(png|jpe?g|webp)$/i.test(url)) {
      const image = new Image();
      image.src = objectUrl;
      await image.decode();
     }
     if (signal?.aborted) throw new Error('Cancelled');
     readyExamMedia.set(url, objectUrl);
    } catch {
     if (objectUrl) URL.revokeObjectURL(objectUrl);
     failed.push(url);
    } finally {
     clearTimeout(timeout);
     signal?.removeEventListener('abort', abort);
    }
   }
   completed++;
   onProgress({ completed, total: unique.length, failed: [...failed] });
  }
 }
 await Promise.all(Array.from({ length: Math.min(3, pending.length) }, worker));
 return failed;
}

export function releaseExamMedia(urls) {
 for (const url of new Set(urls)) {
  const objectUrl = readyExamMedia.get(url);
  if (objectUrl) URL.revokeObjectURL(objectUrl);
  readyExamMedia.delete(url);
 }
}
