/* PP-LCNet document orientation, entirely local. Pinned model/runtime: vendor/orientation/SOURCES.md. */
(()=>{
'use strict';
const base=new URL('vendor/orientation/',location.href),files=['ort.wasm.min.js','ort-wasm-simd-threaded.mjs','ort-wasm-simd-threaded.wasm','inference.onnx'].map(f=>new URL(f,base).href);
let loading=null;
async function session(){
 if(!loading)loading=(async()=>{
  if(!window.ort)await new Promise((resolve,reject)=>{const script=document.createElement('script');script.src=files[0];script.onload=resolve;script.onerror=()=>reject(Error('Модель направления текста недоступна.'));document.head.append(script);});
  ort.env.wasm.numThreads=1;ort.env.wasm.proxy=false;ort.env.wasm.wasmPaths=base.href;
  return ort.InferenceSession.create(files[3],{executionProviders:['wasm'],graphOptimizationLevel:'all'});
 })().catch(e=>{loading=null;throw e;});
 return loading;
}
async function predict(image){
 const engine=await session(),scale=256/Math.min(image.width,image.height),w=Math.round(image.width*scale),h=Math.round(image.height*scale),canvas=document.createElement('canvas');canvas.width=224;canvas.height=224;
 const ctx=canvas.getContext('2d');ctx.drawImage(image,-Math.floor((w-224)/2),-Math.floor((h-224)/2),w,h);
 const pixels=ctx.getImageData(0,0,224,224).data,data=new Float32Array(3*224*224),mean=[.485,.456,.406],std=[.229,.224,.225];
 for(let c=0;c<3;c++)for(let i=0;i<224*224;i++)data[c*224*224+i]=(pixels[i*4+c]/255-mean[c])/std[c];
 const input=new ort.Tensor('float32',data,[1,3,224,224]);let output;
 try{output=await engine.run({[engine.inputNames[0]]:input});const scores=[...output[engine.outputNames[0]].data],rank=scores.map((value,i)=>({value,i})).sort((a,b)=>b.value-a.value);return {angle:rank[0].i*90,confidence:rank[0].value,margin:rank[0].value-rank[1].value};}
 finally{input.dispose();if(output)for(const tensor of Object.values(output))tensor.dispose();}
}
window.MobileScanOrientation={predict,files};
})();
