/* Recognition runs on the device. Photo attachment is explicit and off by default. */
(()=>{
'use strict';const $=id=>document.getElementById(id),base=new URL('./',location.href),CACHE='mobilescan-ocr-6.0.1-rus-eng-v1';
const FILES=['tesseract.min.js','worker.min.js','core/tesseract-core-lstm.wasm.js','core/tesseract-core-simd-lstm.wasm.js','core/tesseract-core-lstm.wasm','core/tesseract-core-simd-lstm.wasm','lang/eng.traineddata.gz','lang/rus.traineddata.gz'];
let source=null,rect=null,start=null,busy=false,worker=null,stream=null,cameraEpoch=0,capturing=false,selecting=false,applying=false;
function stopCamera(){cameraEpoch++;if(stream)stream.getTracks().forEach(t=>t.stop());stream=null;$('ocrlive').srcObject=null;$('ocrlive').hidden=true;$('ocrcapture').hidden=true;}
async function camera(){
 stopCamera();$('ocrrecognize').disabled=true;$('ocrapply').disabled=true;$('ocrcanvas').hidden=true;const epoch=cameraEpoch;status('Разрешите доступ к камере. Наведите её на всю наклейку.');
 try{const next=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:1920},height:{ideal:1080}},audio:false});if(epoch!==cameraEpoch){next.getTracks().forEach(t=>t.stop());return;}stream=next;$('ocrlive').srcObject=next;$('ocrlive').hidden=false;await $('ocrlive').play();$('ocrcapture').hidden=false;$('ocrlive').scrollIntoView({block:'center',behavior:'instant'});status('В кадре должны быть название, инвентарный номер и весь штрихкод.');}catch(e){if(epoch===cameraEpoch)status('Камера недоступна: '+e.message+'. Можно выбрать готовое фото.');}
}
function showSource(){selectionMode(false);canvas.hidden=false;canvas.width=source.width;canvas.height=source.height;rect={x:0,y:0,w:source.width,h:source.height};draw();$('ocrresult').value='';$('ocrname').value='';$('ocrbarcode').value='';$('ocrraw').value='';$('ocrrecognize').disabled=false;}
async function decodeBarcode(image){
 if(!window.ZXing)return '';
 const hints=new Map([[ZXing.DecodeHintType.TRY_HARDER,true]]),reader=new ZXing.BrowserMultiFormatReader(hints);
 try{const img=new Image();img.src=image.toDataURL('image/png');await img.decode();const result=await reader.decodeFromImageElement(img);return {text:result.getText(),points:result.getResultPoints().filter(Boolean).map(p=>({x:p.getX(),y:p.getY()}))};}catch(e){if(e instanceof ZXing.NotFoundException||e instanceof ZXing.ChecksumException||e instanceof ZXing.FormatException)return null;throw e;}finally{reader.reset();}
}
const status=s=>$('ocrstatus').textContent=s;
const path=f=>new URL('vendor/ocr/'+f,base).href;
function extract(raw){
 const lines=raw.split(/\r?\n/).map(x=>x.trim()).filter(Boolean),numbers=[];let name='',anchor=-1;
 const isCode=line=>/^(?:код|code)(?=\s|гу|[:.№#—-]|$)/iu.test(line);
 const isName=line=>/[а-яa-z]{3}/iu.test(line)&&!isCode(line)&&!/(?:ин[веб]|iнв|inv)[.\s:—-]*[№N#n]/iu.test(line);
 for(let i=0;i<lines.length;i++){
  // OCR may read the final letter in «инв.» as е or б. Digits themselves are never guessed.
  const marker=!isCode(lines[i])&&lines[i].match(/(?:ин[веб]|iнв|inv)[.\s:—-]*[№N#n]?[oоº°.]?\s*([\d][\d \t]*)$/iu);
  if(marker){const number=marker[1].replace(/\s/g,'');if(number.length>=2){numbers.push(number);if(anchor<0)anchor=i;}}
  if(isCode(lines[i]))anchor=i;
  if(!name&&isName(lines[i]))name=lines[i];
 }
 if(anchor>0){for(let i=anchor-1;i>=0;i--){if(isName(lines[i])){name=lines[i];break;}}}
 return {numbers:[...new Set(numbers)],name,anchored:anchor>=0};
}
window.MobileScanOCR={extract};
function draw(highlight=rect){
 const canvas=$('ocrcanvas'),ctx=canvas.getContext('2d');if(!source)return;
 ctx.drawImage(source,0,0);ctx.fillStyle='rgba(0,0,0,.35)';ctx.fillRect(0,0,canvas.width,canvas.height);
 const r=highlight;ctx.drawImage(source,r.x,r.y,r.w,r.h,r.x,r.y,r.w,r.h);ctx.strokeStyle='#38d5f0';ctx.lineWidth=Math.max(2,canvas.width/200);ctx.strokeRect(r.x,r.y,r.w,r.h);
}
function point(e){const c=$('ocrcanvas'),r=c.getBoundingClientRect();return {x:Math.max(0,Math.min(c.width,(e.clientX-r.left)*c.width/r.width)),y:Math.max(0,Math.min(c.height,(e.clientY-r.top)*c.height/r.height))};}
const canvas=$('ocrcanvas');
function selectionMode(on){selecting=on;start=null;canvas.style.touchAction=on?'none':'pan-y';$('ocrselect').textContent=on?'Отменить выделение':'Выделить текст на фото';$('ocrselect').setAttribute('aria-pressed',String(on));}
canvas.onpointerdown=e=>{if(!source||busy||!selecting)return;start=point(e);canvas.setPointerCapture(e.pointerId);};
canvas.onpointermove=e=>{if(!start)return;const p=point(e);rect={x:Math.min(start.x,p.x),y:Math.min(start.y,p.y),w:Math.max(1,Math.abs(p.x-start.x)),h:Math.max(1,Math.abs(p.y-start.y))};draw();};
canvas.onpointerup=()=>{if(!start)return;selectionMode(false);status('Область выбрана. Нажмите «Распознать наклейку».');};canvas.onpointercancel=()=>{start=null;};
async function loadPhoto(file){
 if(!file)return;if(!file.type.startsWith('image/')||file.size>40*1048576)throw Error('Выберите фотографию размером до 40 МБ.');
 $('ocrrecognize').disabled=true;$('ocrapply').disabled=true;
 const bitmap=await createImageBitmap(file),scale=Math.min(1,2600/Math.max(bitmap.width,bitmap.height));
 source=document.createElement('canvas');source.width=Math.round(bitmap.width*scale);source.height=Math.round(bitmap.height*scale);source.getContext('2d').drawImage(bitmap,0,0,source.width,source.height);bitmap.close();
 stopCamera();showSource();status('Нажмите «Распознать»: имя и номер читаются из текста, штрихкод — из полос. При необходимости выделите наклейку пальцем.');
}
async function library(){
 if(window.Tesseract)return;
 await new Promise((resolve,reject)=>{const script=document.createElement('script');script.src=path('tesseract.min.js');script.onload=resolve;script.onerror=()=>reject(Error('OCR не загружен. Подключитесь к серверу и подготовьте OCR для офлайн.'));document.head.append(script);});
}
function barcodeTop(left,right,y){
 const width=right-left,x0=Math.max(0,Math.floor(left)),x1=Math.min(source.width,Math.ceil(right)),y0=Math.max(0,Math.floor(y-width*.7)),refY=Math.min(source.height-1,Math.round(y));
 const data=source.getContext('2d').getImageData(x0,y0,x1-x0,refY-y0+1),pixels=data.data,stride=data.width;
 const gray=(x,row)=>{const i=((row-y0)*stride+x)*4;return pixels[i]*.299+pixels[i+1]*.587+pixels[i+2]*.114;};
 let min=255,max=0;for(let x=0;x<stride;x++){const v=gray(x,refY);min=Math.min(min,v);max=Math.max(max,v);}if(max-min<45)return null;
 const threshold=(min+max)/2,tops=[];
 // Follow dark columns upward. Text above the barcode is separated by light pixels.
 // Use long runs from wide bars to tolerate the perspective of a tilted label.
 for(let x=0;x<stride;x++){if(gray(x,refY)>=threshold)continue;let row=refY;while(row>y0&&gray(x,row-1)<threshold)row--;tops.push(row);}
 if(tops.length<10)return null;tops.sort((a,b)=>a-b);return tops[Math.floor(tops.length*.12)];
}
function textArea(barcode){
 if(!barcode?.points?.length)return null;
 const xs=barcode.points.map(p=>p.x),ys=barcode.points.map(p=>p.y),left=Math.min(...xs),right=Math.max(...xs),width=right-left,y=ys.reduce((a,b)=>a+b,0)/ys.length;
 if(width<40||Math.max(...ys)-Math.min(...ys)>width/3)return null;
 // Find where the repeated vertical bars actually begin; the scan line can be near their bottom.
 const edge=barcodeTop(left,right,y),bottom=Math.min(source.height,edge===null?y-width*.28:edge-Math.max(1,width*.006));
 const x=Math.max(0,left-width*.2),top=Math.max(0,edge===null?y-width*.9:edge-width*.65);
 return bottom-top>20?{x,y:top,w:Math.min(source.width,right+width*.2)-x,h:bottom-top}:null;
}
function crop(area,imageSource=source){
 const image=document.createElement('canvas'),scale=Math.min(3,3000/area.w,2600/area.h,Math.sqrt(4500000/(area.w*area.h)));image.width=Math.max(1,Math.round(area.w*scale));image.height=Math.max(1,Math.round(area.h*scale));
 const ctx=image.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,image.width,image.height);ctx.drawImage(imageSource,area.x,area.y,area.w,area.h,0,0,image.width,image.height);return image;
}
function turn(image,area,angle){
 if(angle===0)return {image,area:{...area}};
 const rad=angle*Math.PI/180,cos=Math.abs(Math.cos(rad))<1e-10?0:Math.cos(rad),sin=Math.abs(Math.sin(rad))<1e-10?0:Math.sin(rad);
 const out=document.createElement('canvas');out.width=Math.ceil(image.width*Math.abs(cos)+image.height*Math.abs(sin));out.height=Math.ceil(image.width*Math.abs(sin)+image.height*Math.abs(cos));
 const ctx=out.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,out.width,out.height);ctx.translate(out.width/2,out.height/2);ctx.rotate(rad);ctx.drawImage(image,-image.width/2,-image.height/2);
 const points=[[area.x,area.y],[area.x+area.w,area.y],[area.x,area.y+area.h],[area.x+area.w,area.y+area.h]].map(([x,y])=>({x:(x-image.width/2)*cos-(y-image.height/2)*sin+out.width/2,y:(x-image.width/2)*sin+(y-image.height/2)*cos+out.height/2}));
 const x=Math.max(0,Math.min(...points.map(p=>p.x))),y=Math.max(0,Math.min(...points.map(p=>p.y)));
 return {image:out,area:{x,y,w:Math.min(out.width,Math.max(...points.map(p=>p.x)))-x,h:Math.min(out.height,Math.max(...points.map(p=>p.y)))-y}};
}
function barAngle(image,barcode){
 const points=barcode?.points||[];if(points.length<2)return null;
 const dx=points[1].x-points[0].x,dy=points[1].y-points[0].y,length=Math.hypot(dx,dy);if(length<40)return null;
 const pad=length*.16,left=Math.max(0,Math.floor(Math.min(...points.map(p=>p.x))-pad)),top=Math.max(0,Math.floor(Math.min(...points.map(p=>p.y))-pad)),right=Math.min(image.width,Math.ceil(Math.max(...points.map(p=>p.x))+pad)),bottom=Math.min(image.height,Math.ceil(Math.max(...points.map(p=>p.y))+pad));
 const box=image.getContext('2d').getImageData(left,top,right-left,bottom-top),w=box.width,h=box.height,gray=new Float32Array(w*h);
 for(let i=0;i<gray.length;i++){const p=i*4;gray[i]=box.data[p]*.299+box.data[p+1]*.587+box.data[p+2]*.114;}
 const histogram=new Float64Array(180),step=Math.max(1,Math.floor(length/500));let total=0;
 for(let y=1;y<h-1;y+=step)for(let x=1;x<w-1;x+=step){const i=y*w+x,gx=-gray[i-w-1]+gray[i-w+1]-2*gray[i-1]+2*gray[i+1]-gray[i+w-1]+gray[i+w+1],gy=-gray[i-w-1]-2*gray[i-w]-gray[i-w+1]+gray[i+w-1]+2*gray[i+w]+gray[i+w+1],weight=Math.hypot(gx,gy);if(weight<90)continue;const bin=(Math.round(Math.atan2(gy,gx)*180/Math.PI)%180+180)%180;histogram[bin]+=weight;total+=weight;}
 if(!total)return null;let peak=0,best=0;
 for(let a=0;a<180;a++){let score=0;for(let d=-3;d<=3;d++)score+=histogram[(a+d+180)%180];if(score>best){best=score;peak=a;}}
 if(best/total<.12)return null;let sum=0,weights=0;
 for(let d=-4;d<=4;d++){const weight=histogram[(peak+d+180)%180];sum+=(peak+d)*weight;weights+=weight;}
 return sum/weights;
}
function orientationPatch(image,barcode){
 const points=barcode?.points||[];if(points.length<2)return image;
 const size=Math.hypot(points[1].x-points[0].x,points[1].y-points[0].y);if(size<40)return image;
 const cx=(points[0].x+points[1].x)/2,cy=(points[0].y+points[1].y)/2,x=Math.max(0,cx-size*.8),y=Math.max(0,cy-size*.75),w=Math.min(image.width,cx+size*.8)-x,h=Math.min(image.height,cy+size*.75)-y;
 const out=document.createElement('canvas'),scale=Math.min(1,1000/Math.max(w,h));out.width=Math.round(w*scale);out.height=Math.round(h*scale);out.getContext('2d').drawImage(image,x,y,w,h,0,0,out.width,out.height);return out;
}
async function recognize(){
 if(!source||!rect||busy||applying)return;if(rect.w<8||rect.h<8)throw Error('Выделите область с текстом.');
 busy=true;$('ocrrecognize').disabled=true;$('ocrapply').disabled=true;selectionMode(false);
 const original=source,originalRect={...rect},full=rect.x===0&&rect.y===0&&rect.w===source.width&&rect.h===source.height;let finished=false;
 const run=window.MobileScanOCR.lastRun={orientation:null,angles:[],passes:0,fallback:false};
 try{
  $('ocrbarcode').value='';$('ocrresult').value='';$('ocrname').value='';$('ocrraw').value='';status('Определяем ориентацию наклейки…');
  let initial=null,seed=0,seedImage=original,barcodeError='';try{initial=await decodeBarcode(source);if(!initial){for(const angle of [90,45,135]){const frame=turn(original,originalRect,angle);initial=await decodeBarcode(frame.image);if(initial){seed=angle;seedImage=frame.image;break;}}}}catch(e){barcodeError=' Ошибка чтения штрихкода: '+e.message;}
  let barcodeText=initial?.text||'';$('ocrbarcode').value=barcodeText;
  const digits=$('ocrmode').value==='digits',points=initial?.points||[];
  const selection=!full?crop(originalRect,original):null;
  const slope=barAngle(seedImage,initial),direction=points.length>=2?-Math.atan2(points[1].y-points[0].y,points[1].x-points[0].x)*180/Math.PI:0,preferred=((seed+(slope===null?direction:-slope))%360+360)%360;
  const reserve=[];for(const angle of [...(digits?[0]:[]),preferred,(preferred+180)%360,0,90,180,270,...(digits?[]:[45,225,135,315])]){if(!reserve.some(a=>Math.min(Math.abs(a-angle),360-Math.abs(a-angle))<1))reserve.push(angle);}
  let confident=false,planned=preferred,baseFrame=null,baseBarcode=null;
  if(!digits){
   status('Определяем направление текста…');
   try{
    baseFrame=turn(original,originalRect,preferred);baseBarcode=preferred===seed?initial:await decodeBarcode(baseFrame.image);
    const patch=selection?turn(selection,{x:0,y:0,w:selection.width,h:selection.height},preferred).image:orientationPatch(baseFrame.image,baseBarcode);
    const prediction=await window.MobileScanOrientation.predict(patch);run.orientation=prediction;
    confident=prediction.confidence>=.8&&prediction.margin>=.5;
    if(confident)planned=(preferred-prediction.angle+360)%360;
   }catch(e){run.modelError=e.message||String(e);}
  }
  const angles=confident?[planned]:reserve;run.fallback=!confident&&!digits;
  await library();status('Читаем текст наклейки…');
  worker=await Tesseract.createWorker('rus+eng',1,{workerPath:path('worker.min.js'),corePath:path('core/'),langPath:path('lang/'),workerBlobURL:false,cacheMethod:'none',logger:m=>{if(m.status==='recognizing text')status('Распознавание: '+Math.round(m.progress*100)+'%');}});
  let best=null,complete=false;
  for(const angle of angles){
   run.angles.push(angle);status(run.fallback?'Направление не определено однозначно. Запасная проверка…':'Направление определено. Читаем наклейку…');const frame=baseFrame&&angle===preferred?baseFrame:turn(original,originalRect,angle);source=frame.image;rect=frame.area;
   let barcode=null;try{barcode=baseFrame&&angle===preferred?baseBarcode:angle===seed?initial:await decodeBarcode(source);}catch(e){/* OCR continues even when this orientation has no readable barcode. */}
   if(barcode?.text){barcodeText=barcode.text;$('ocrbarcode').value=barcodeText;}
   const manual=selection?turn(selection,{x:0,y:0,w:selection.width,h:selection.height},angle).image:null;
   const auto=!digits&&full?textArea(barcode):null,area=manual?{x:0,y:0,w:manual.width,h:manual.height}:auto||rect;
   const attempts=digits?[{area,psm:'7'}]:[{area,psm:'6'},{area,psm:'11'},...(auto?[{area:rect,psm:'11'}]:[])];
   const numbers=new Set();
   for(let i=0;i<attempts.length;i++){
    status(`Читаем текст: проход ${i+1}/${attempts.length}…`);run.passes++;
    await worker.setParameters({tessedit_pageseg_mode:attempts[i].psm,tessedit_char_whitelist:digits?'0123456789':'',preserve_interword_spaces:'1'});
    const result=await worker.recognize(manual||crop(attempts[i].area)),raw=result.data.text,parsed=extract(raw),value=raw.trim().replace(/\s/g,'');
    parsed.numbers.forEach(n=>numbers.add(n));const validDigits=digits&&/^\d{2,255}$/.test(value);
    const score=(digits?(validDigits?1000:0):(parsed.numbers.length===1?1000:0)+(parsed.name&&parsed.anchored?100:0))+(result.data.confidence||0);
    if(!best||score>best.score)best={angle,raw,score,auto,numbers:[...numbers]};
    if(!digits&&parsed.numbers.length===1&&parsed.name&&parsed.anchored){complete=true;break;}
   }
   if(complete)break;
   const evidence=best?extract(best.raw):null;
   if(confident&&angles.length===1&&!evidence?.anchored){run.fallback=true;for(const extra of reserve)if(Math.min(Math.abs(extra-planned),360-Math.abs(extra-planned))>=1)angles.push(extra);}
  }
  const chosen=turn(original,originalRect,best?.angle||0);source=chosen.image;rect=chosen.area;canvas.width=source.width;canvas.height=source.height;draw(best?.auto||rect);
  const raw=best?.raw||'',parsed=extract(raw),number=digits?raw.trim().replace(/\s/g,''):(parsed.numbers.length===1?parsed.numbers[0]:'');
  $('ocrraw').value=raw;$('ocrresult').value=/^\d+$/.test(number)&&(digits||(best?.numbers.length||0)<=1)?number:'';$('ocrname').value=!digits&&parsed.anchored?parsed.name:'';$('ocrbarcode').value=barcodeText;
  const missing=[!$('ocrresult').value&&'инвентарный номер',!$('ocrname').value&&'имя',!$('ocrbarcode').value&&'штрихкод'].filter(Boolean);
  status((missing.length?'Не распознано: '+missing.join(', ')+'. Нажмите «Выделить текст на фото», обведите три строки над полосами и повторите чтение. Можно исправить поля вручную.':'Распознаны все три поля. Проверьте их перед сохранением.')+barcodeError);finished=true;
 }finally{
  if(!finished){source=original;rect=originalRect;}
  try{if(worker)await worker.terminate();}finally{worker=null;busy=false;$('ocrrecognize').disabled=false;$('ocrapply').disabled=false;}
 }
}
async function prepare(){
 if(!('caches' in window))throw Error('Офлайн OCR требует HTTPS.');
 status('Загружаем OCR и языки на устройство…');const cache=await caches.open(CACHE);
 const urls=[...FILES.map(path),...(window.MobileScanOrientation?.files||[])];
 for(let i=0;i<urls.length;i++){const url=urls[i];if(!await cache.match(url)){const response=await fetch(url);if(!response.ok)throw Error('Не удалось загрузить файл распознавания.');await cache.put(url,response);}status(`OCR: ${i+1}/${urls.length} файлов сохранено…`);}
 status('OCR подготовлен для работы без сети. Фото остаются на устройстве.');window.dispatchEvent(new Event('mobilescan-ocr-ready'));
}
const guard=fn=>async()=>{try{await fn();}catch(e){status(e.message||String(e));}};
function applyLabel(){$('ocrattach').disabled=$('ocrpurpose').value==='lookup';$('ocrtarget').textContent=$('ocrpurpose').value==='lookup'?'Поиск в загруженном каталоге.':$('assetid').value?$('asset').textContent.split('\n').slice(0,2).join(' · '):'Актив не выбран. Сначала выберите карточку в сканере.';$('ocrapply').textContent=$('ocrpurpose').value==='lookup'?'Найти актив':$('mode').value==='presence'?'Отметить найденным и продолжить':'Сохранить в очередь и продолжить';}
$('ocrpurpose').onchange=applyLabel;
$('ocropen').onclick=()=>{$('ocrattach').checked=false;window.dispatchEvent(new Event('mobilescan-ocr-camera'));applyLabel();$('ocrdialog').showModal();$('ocrdialog').scrollTop=0;camera();};
$('ocrcamera').onclick=()=>{if(!busy)camera();};
$('ocrcapture').onclick=guard(async()=>{
 if(busy||capturing||!stream||!$('ocrlive').videoWidth)return;
 capturing=true;$('ocrcapture').disabled=true;const epoch=cameraEpoch;let bitmap=null,timer=null;
 try{
  status('Снимаем наклейку. Держите телефон неподвижно…');
  const track=stream.getVideoTracks()[0];
  if(window.ImageCapture){try{const blob=await Promise.race([new ImageCapture(track).takePhoto(),new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('photo timeout')),8000);})]);bitmap=await createImageBitmap(blob);}catch(e){/* Devices without still-photo support use the video frame. */}finally{clearTimeout(timer);}}
  if(epoch!==cameraEpoch)return;
  const frame=bitmap||$('ocrlive'),width=bitmap?.width||frame.videoWidth,height=bitmap?.height||frame.videoHeight,scale=Math.min(1,3000/Math.max(width,height));
  source=document.createElement('canvas');source.width=Math.round(width*scale);source.height=Math.round(height*scale);source.getContext('2d').drawImage(frame,0,0,source.width,source.height);
  stopCamera();showSource();$('ocrmode').value='label';await recognize();
 }finally{bitmap?.close();capturing=false;$('ocrcapture').disabled=false;}
});
$('ocrclose').onclick=()=>{if(busy||applying){status('Дождитесь завершения текущего действия.');return;}stopCamera();$('ocrdialog').close();};
$('ocrdialog').addEventListener('close',()=>{stopCamera();source=null;rect=null;start=null;canvas.width=canvas.height=1;$('ocrphoto').value='';$('ocrattach').checked=false;});window.addEventListener('pagehide',stopCamera);document.addEventListener('visibilitychange',()=>{if(document.hidden)stopCamera();});
$('ocrdialog').addEventListener('cancel',e=>{if(busy||applying)e.preventDefault();});
$('ocrphoto').onchange=guard(async()=>{if(!busy)await loadPhoto($('ocrphoto').files[0]);});
$('ocrrecognize').onclick=guard(recognize);
$('ocrpreparecatalog').onclick=()=>{$('ocrdialog').showModal();guard(prepare)();};
$('ocrfull').onclick=()=>{if(source&&!busy){selectionMode(false);rect={x:0,y:0,w:source.width,h:source.height};draw();}};
$('ocrselect').onclick=()=>{if(source&&!busy){selectionMode(!selecting);if(selecting){canvas.scrollIntoView({block:'center',behavior:'instant'});status('Выделите на фото название, код ГУ и строку «инв. №». Полосы оставьте за рамкой.');}}};
$('ocrapply').onclick=guard(async()=>{
 if(busy||applying)return;const number=$('ocrresult').value.trim();if(!/^\d{1,255}$/.test(number)){status('Введите и проверьте цифры инвентарного номера.');return;}
 applying=true;$('ocrapply').disabled=true;
 const controls=[...$('ocrdialog').querySelectorAll('button,input,select')].filter(el=>el.id!=='ocrapply').map(el=>[el,el.disabled]);
 controls.forEach(([el])=>{el.disabled=true;});
 try{status('Сохраняем проверенные данные…');await window.mobileScanApplyOCR({number,name:$('ocrname').value.trim(),barcode:$('ocrbarcode').value.trim(),purpose:$('ocrpurpose').value,photo:$('ocrpurpose').value==='lookup'||!source||!$('ocrattach').checked?null:await MobileScanPhotos.encode(source,'label')});$('ocrdialog').close();}
 finally{controls.forEach(([el,disabled])=>{el.disabled=disabled;});applying=false;$('ocrapply').disabled=false;}
});
})();
