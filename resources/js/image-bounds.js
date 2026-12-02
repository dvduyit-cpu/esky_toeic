// Detect only outer white/transparent margins; keep a small safety border.
export function imageBounds(pixels, width, height, padding = 3) {
 let left=width,top=height,right=-1,bottom=-1;
 for(let y=0;y<height;y++)for(let x=0;x<width;x++){
  const i=(y*width+x)*4;
  if(pixels[i+3]>16 && Math.min(pixels[i],pixels[i+1],pixels[i+2])<250){
   left=Math.min(left,x);right=Math.max(right,x);top=Math.min(top,y);bottom=Math.max(bottom,y);
  }
 }
 if(right<left)return {left:0,top:0,width,height};
 left=Math.max(0,left-padding);top=Math.max(0,top-padding);
 right=Math.min(width-1,right+padding);bottom=Math.min(height-1,bottom+padding);
 return {left,top,width:right-left+1,height:bottom-top+1};
}
