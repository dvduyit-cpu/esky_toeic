<script setup>
import { computed, ref, watch } from 'vue';
import { imageBounds } from '../image-bounds';
import { readyExamMedia } from '../exam-media-loader';
const props=defineProps({src:String,alt:{type:String,default:'Question material'},maxHeight:String});
const crop=ref(null),failed=ref(false);
const cache=imageCache;
const imageSource=computed(()=>readyExamMedia.get(props.src) || props.src);
watch(imageSource,()=>{failed.value=false;});
watch(()=>props.src,()=>{crop.value=cache.get(props.src)||null;failed.value=false;},{immediate:true});
const frameStyle=computed(()=>{
 const ratio=crop.value?.ratio || 4/3;
 return {aspectRatio:String(ratio),maxHeight:props.maxHeight || 'none',width:props.maxHeight?`min(100%, calc(${props.maxHeight} * ${ratio}))`:'100%'};
});
const imageStyle=computed(()=>crop.value?{
 width:`${100/crop.value.width}%`,height:`${100/crop.value.height}%`,
 left:`${-crop.value.left/crop.value.width*100}%`,top:`${-crop.value.top/crop.value.height*100}%`,
}:{});
function loaded(event){
 if(cache.has(props.src)){crop.value=cache.get(props.src);return;}
 const image=event.target;
 if (props.src?.startsWith('/storage/optimized/v2/')) {
  crop.value={left:0,top:0,width:1,height:1,ratio:image.naturalWidth/image.naturalHeight};
  cache.set(props.src,crop.value);
  return;
 }
 const scale=Math.min(1,512/Math.max(image.naturalWidth,image.naturalHeight));
 const canvas=document.createElement('canvas');
 canvas.width=Math.max(1,Math.round(image.naturalWidth*scale));canvas.height=Math.max(1,Math.round(image.naturalHeight*scale));
 try{
  const context=canvas.getContext('2d',{willReadFrequently:true});
  context.drawImage(image,0,0,canvas.width,canvas.height);
  const bounds=imageBounds(context.getImageData(0,0,canvas.width,canvas.height).data,canvas.width,canvas.height);
  crop.value={left:bounds.left/canvas.width,top:bounds.top/canvas.height,width:bounds.width/canvas.width,height:bounds.height/canvas.height};
  // Store the cropped aspect ratio using the original image dimensions.
  crop.value.ratio=image.naturalWidth*crop.value.width/(image.naturalHeight*crop.value.height);
  if(cache.size>=100)cache.delete(cache.keys().next().value);
  cache.set(props.src,crop.value);
 }catch{
  crop.value={left:0,top:0,width:1,height:1,ratio:image.naturalWidth/image.naturalHeight};
 }finally{canvas.width=0;canvas.height=0;}
}
</script>
<script>
const imageCache=new Map();
</script>
<template><div class="trimmed-question-image" :style="frameStyle"><img v-if="!failed" :src="imageSource" :alt="alt" loading="eager" decoding="async" :style="imageStyle" @load="loaded" @error="failed=true"/><span v-else role="status">Image unavailable</span></div></template>
