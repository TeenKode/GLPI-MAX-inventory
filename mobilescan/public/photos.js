(()=>{
'use strict';
const $=id=>document.getElementById(id);let stream=null,epoch=0,saving=false,asset=null;
async function encode(image,kind){
 const w=image.videoWidth||image.width,h=image.videoHeight||image.height;if(!w||!h)throw Error('Кадр ещё не готов.');
 const scale=Math.min(1,2200/Math.max(w,h)),c=document.createElement('canvas');c.width=Math.round(w*scale);c.height=Math.round(h*scale);c.getContext('2d').drawImage(image,0,0,c.width,c.height);
 let blob=await new Promise(r=>c.toBlob(r,'image/jpeg',.86));if(blob?.size>2000000)blob=await new Promise(r=>c.toBlob(r,'image/jpeg',.65));
 if(!blob||blob.size>2000000)throw Error('Не удалось подготовить фото размером до 2 МБ.');
 return {id:crypto.randomUUID(),kind,blob};
}
window.MobileScanPhotos={encode};
function stop(){epoch++;stream?.getTracks().forEach(t=>t.stop());stream=null;$('photolive').srcObject=null;}
const status=s=>$('photostatus').textContent=s;
async function save(image){
 if(saving)return;saving=true;for(const el of $('photodialog').querySelectorAll('button,input'))el.disabled=true;
 try{status('Сохраняем фото на устройстве…');const photo=await encode(image,'equipment');await window.mobileScanQueuePhoto(photo,asset);stop();$('photodialog').close();}
 catch(e){status(e.message);}finally{saving=false;for(const el of $('photodialog').querySelectorAll('button,input'))el.disabled=false;}
}
$('equipmentphoto').onclick=async()=>{
 try{asset=window.mobileScanPhotoTarget();}catch(e){document.getElementById('status').textContent=e.message;return;}
 stop();window.dispatchEvent(new Event('mobilescan-photo-camera'));$('phototarget').textContent=(asset.typeLabel||asset.type)+' #'+asset.id+' · '+asset.name;$('photofile').value='';$('photodialog').showModal();$('photodialog').scrollTop=0;status('Разрешите доступ к камере.');$('photocapture').disabled=true;const current=epoch;
 try{const next=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:'environment'},width:{ideal:2200},height:{ideal:1600}}});if(epoch!==current){next.getTracks().forEach(t=>t.stop());return;}stream=next;$('photolive').srcObject=next;await $('photolive').play();if(epoch!==current)return;$('photocapture').disabled=false;$('photolive').scrollIntoView({block:'center',behavior:'instant'});status('Снимок будет добавлен в документы этого актива после отправки очереди.');}
 catch(e){if(epoch===current)status('Камера недоступна: '+e.message+'. Можно добавить готовое фото.');}
};
$('photocapture').onclick=()=>save($('photolive'));
$('photofile').onchange=async()=>{const file=$('photofile').files[0];if(!file||saving)return;try{if(!file.type.startsWith('image/')||file.size>40*1048576)throw Error('Выберите фото до 40 МБ.');const image=await createImageBitmap(file);try{await save(image);}finally{image.close();}}catch(e){status(e.message);}};
$('photoclose').onclick=()=>{if(!saving){stop();$('photodialog').close();}};
$('photodialog').addEventListener('cancel',e=>{if(saving)e.preventDefault();else stop();});$('photodialog').addEventListener('close',stop);window.addEventListener('pagehide',stop);
})();
