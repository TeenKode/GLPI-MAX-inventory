/* Mobile Scan 0.7.0: data is committed to IndexedDB before reporting success. */
(()=>{
'use strict';
const $=id=>document.getElementById(id),C=MobileScanCore,base=new URL('./',location.href),api=new URL('ajax/api.php',base);
const legacyKey='mobilescan-v1:'+base.pathname,dbName='mobilescan-v3:'+base.pathname;
const defaults={Computer:'Компьютер',Monitor:'Монитор',Printer:'Принтер',NetworkEquipment:'Сетевое устройство',Peripheral:'Периферия',Phone:'Телефон'};
let state={schema:3,user:null,userName:'',types:defaults,assets:[],queue:[],sent:[],runs:[],activeRun:null,options:{entities:[],locations:[]}},store=null,session=null,selected=null,working=false,readOnly=true,reader=null,torch=false,releaseLock=null;
let labels={...defaults},cameraEpoch=0,installPrompt=null;
function go(page){for(const el of document.querySelectorAll('[data-page]'))el.hidden=el.dataset.page!==page;for(const el of document.querySelectorAll('[data-tab]'))el.setAttribute('aria-selected',String(el.dataset.tab===page));window.scrollTo(0,0);}
const now=()=>new Date().toISOString(),uuid=()=>crypto.randomUUID(),run=()=>state.runs.find(r=>r.uuid===state.activeRun),presence=()=>$('mode').value==='presence';
function message(s){$('status').textContent=s;}
function fail(e){message(e.message||String(e));}
function text(tag,value,cls){const el=document.createElement(tag);el.textContent=value;if(cls)el.className=cls;return el;}
function optionList(id,entries,placeholder){
 const field=$(id),previous=field.value;field.replaceChildren();
 if(placeholder)field.add(new Option(placeholder[0],placeholder[1]));
 for(const [value,label] of entries)field.add(new Option(label,String(value)));
 if([...field.options].some(o=>o.value===previous))field.value=previous;
}
function refreshOptions(){
 const entries=Object.entries(labels);
 optionList('type',entries);optionList('catalogtype',entries,['Все типы','all']);optionList('filtertype',entries,['Все типы','']);
 const entities=new Map(state.assets.map(a=>[String(a.entities_id??0),a.entity||'Без организации']));
 const locations=new Map(state.assets.map(a=>[String(a.locations_id??0),a.location||'Без местоположения']));
 optionList('filterentity',[...entities].sort((a,b)=>a[1].localeCompare(b[1])),['Все организации','']);
 optionList('filterlocation',[...locations].sort((a,b)=>a[1].localeCompare(b[1])),['Все местоположения','']);
 optionList('catalogentity',(state.options.entities||[]).map(x=>[x.id,x.name||'Корневая организация']),['Все доступные','']);
 const entity=$('catalogentity').value;
 optionList('cataloglocation',[[0,'Без местоположения'],...(state.options.locations||[]).filter(x=>entity===''||x.entities_id===Number(entity)).map(x=>[x.id,x.name])],['Все местоположения','']);
 optionList('runselect',state.runs.map(r=>[r.uuid,r.name+(r.ended?' · завершена':'')]),['Выберите проверку','']);
 $('runselect').value=state.activeRun||'';
}
async function commit(change,photos={}){
 if(readOnly||!store)throw Error('Хранилище недоступно для записи. Экспортируйте данные и обновите страницу.');
 const previous=structuredClone(state);change(state);
 try{await store.write(state,photos);}catch(e){state=previous;throw e;}
}
function act(fn){return async event=>{
 if(working)return;if(readOnly){message('Хранилище недоступно для записи.');return;}
 working=true;render();try{await fn(event);}catch(e){fail(e);}finally{working=false;render();}
};}
async function request(action,data){
 const options={credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}};
 if(data!==undefined){if(!session)throw Error('Подключитесь к GLPI.');options.method='POST';options.headers['Content-Type']='application/json';options.headers['X-Mobilescan-Token']=session.token;options.body=JSON.stringify(data);}
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),20000);options.signal=controller.signal;
 let r;try{r=await fetch(api+'?action='+action,options);}catch(e){throw Error('Нет связи с GLPI. Данные на устройстве сохранены.');}finally{clearTimeout(timer);}
 if(r.status===401||r.redirected){session=null;$('authnotice').hidden=false;const e=Error('Сессия GLPI истекла. Нажмите «Войти заново и вернуться в сканер», затем загрузите каталог.');e.status=401;throw e;}
 let body;try{body=await r.json();}catch(e){throw Error('Сервер вернул страницу вместо данных. Нажмите «Войти в GLPI» и повторите загрузку каталога.');}
 if(!r.ok){const details=body.conflicts?.map(x=>`${x.typeLabel||labels[x.type]} #${x.id} ${x.name}`).join('; ');const reason=typeof body.error==='string'?body.error:(typeof body.message==='string'&&body.message?body.message:typeof body.title==='string'&&body.title?body.title:'Ошибка HTTP '+r.status);const e=Error(reason+(details?' '+details:''));e.status=r.status;throw e;}
 return body;
}
async function connect(loadOptions=true){
 const s=await request('session');
 if(s.version!=='0.7.0')throw Error('Версия страницы отличается от сервера. Обновите страницу с сетью.');
 if(state.user&&state.user!==s.user&&(state.queue.length||state.runs.length))throw Error('Данные принадлежат другому пользователю. Экспортируйте их и войдите под прежним пользователем.');
 const changed=state.user&&state.user!==s.user;
 session=s;labels={...defaults,...s.types};
 await commit(st=>{if(changed){st.assets=[];st.sent=[];st.options={entities:[],locations:[]};}st.user=s.user;st.userName=s.userName;st.types=labels;});
 if(changed)clearTarget();
 if(loadOptions){const options=await request('options',{});await commit(st=>{st.options=options;});}
 $('authnotice').hidden=true;refreshOptions();message('Подключено: '+s.userName+' (#'+s.user+').');
}
function filters(){return {type:$('filtertype').value,entity:$('filterentity').value,location:$('filterlocation').value};}
function pool(){return presence()&&run()?run().assets:state.assets;}
function matches(){return pool().filter(a=>C.matches(a,$('search').value,filters(),labels));}
function assetLine(a){return `${a.typeLabel||labels[a.type]||a.type} #${a.id} · ${a.name||'Без названия'}`;}
function assetDescription(a){return `${assetLine(a)}\n${a.location||'Место не задано'} · ${a.entity||'—'}\nОтветственный: ${a.assignedUser||'—'}\nS/N: ${a.serial||'—'} · Инв. № ${a.old||'—'}\nИмя в инвентаризации: ${a.inventoryName||'—'}\nИнвентарный штрихкод: ${a.inventoryBarcode||'—'}`;}
function markSelection(){for(const b of $('results').querySelectorAll('.result')){const active=!!selected&&b.dataset.assetKey===C.key(selected);b.classList.toggle('selected',active);b.setAttribute('aria-pressed',String(active));b.querySelector('.selectionmark').hidden=!active;}$('asset').classList.toggle('selected',!!selected);}
function clearTarget(){selected=null;$('assetid').value='';$('asset').textContent='Актив не выбран.';$('code').value='';$('inventoryname').value='';$('inventorybarcode').value='';$('step').textContent='Выберите карточку или отсканируйте её код.';markSelection();}
function showAsset(a){selected=a;$('type').value=a.type;$('assetid').value=a.id;$('code').value='';$('inventoryname').value=a.inventoryName||'';$('inventorybarcode').value=a.inventoryBarcode||'';$('asset').textContent='✓ Выбран актив\n'+assetDescription(a);$('step').textContent=presence()?'Подтвердите наличие.':'Номер, имя и штрихкод можно распознать с одного кадра.';markSelection();}
function renderResults(list=matches()){
 const root=$('results');root.replaceChildren(text('p',`Найдено: ${list.length}.`+(list.length>100?' Показаны первые 100 — уточните поиск.':''),'muted'));
 for(const a of list.slice(0,100)){const b=text('button',`${assetLine(a)}\n${a.location||'Место не задано'} · ${a.entity||'—'}\nS/N: ${a.serial||'—'} · Инв.: ${a.old||'—'}`,'result');b.dataset.assetKey=C.key(a);b.append(text('span','✓ Выбрано','selectionmark'));b.disabled=working||readOnly;b.onclick=()=>{if(!working){showAsset(a);message('Карточка выбрана.');$('asset').scrollIntoView({behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth',block:'start'});}};root.append(b);}markSelection();
}
function renderQueue(){
 $('queuecount').textContent=`Ожидают отправки: ${state.queue.length}. Ошибки: ${state.queue.filter(q=>q.error).length}.`+(state.queue.length?' Сохраните резервную копию перед длительной работой.':'');
 const root=$('queue');root.replaceChildren();
 for(const q of state.queue){
  const row=text('div','', 'row');row.append(text('p',q.kind==='unknown'?`Неизвестная наклейка: ${q.code}`:`${q.kind==='presence'?'Найдено':q.kind==='labels'?'Поля наклейки':q.kind==='photo'?'Фото техники':'Номер'} · ${assetLine(q)}`));
  row.append(text('p',q.kind==='photo'?'Фотография техники':q.kind==='save'?`«${q.old}» → «${q.code}»`:q.kind==='labels'?`${q.inventoryName||'Без имени'} · штрихкод ${q.inventoryBarcode||'пусто'}`:`${q.runName} · ${q.code||'Без наклейки'}`));
  row.append(text('p',q.error?'Ошибка: '+q.error:'Сохранено на устройстве · '+new Date(q.created).toLocaleString(),'muted'));
  if(q.photoId)row.append(text('p','Фото будет добавлено в документы актива','muted'));
  const del=text('button','Убрать','secondary');del.disabled=working||readOnly;del.onclick=act(async()=>{if(!confirm('Убрать запись из очереди? Отметка наличия в локальном отчёте также будет отменена.'))return;await commit(st=>{st.queue=st.queue.filter(x=>x.uuid!==q.uuid);if(q.kind!=='save'){const r=st.runs.find(r=>r.uuid===q.run);if(r){r.found=r.found.filter(x=>x.uuid!==q.uuid);r.unknown=r.unknown.filter(x=>x.uuid!==q.uuid);}}},{deletePhotos:q.photoId?[q.photoId]:[]});});row.append(del);root.append(row);
 }
 const sent=$('sent');sent.replaceChildren();for(const s of [...state.sent].reverse().slice(0,100))sent.append(text('p',`${new Date(s.sentAt).toLocaleString()} · ${s.kind} · ${s.name||s.code||''} #${s.id||''} · подтверждено сервером`,'row'));
}
function renderReport(){
 const r=run(),report=C.report(r);$('reportpanel').hidden=!presence();
 $('runinfo').textContent=r?`${r.name} · начало ${new Date(r.started).toLocaleString()} · ${r.userName} · ${r.assets.length} активов${r.ended?' · завершена '+new Date(r.ended).toLocaleString():''}`:'Проверка не выбрана.';
 $('reportcounts').textContent=`Найдено: ${report.found.length}. Не отмечено: ${report.missing.length}. Неизвестные наклейки: ${report.unknown.length}.`;
 const root=$('report');root.replaceChildren();const filter=$('reportfilter').value;let count=0;
 for(const kind of ['found','missing','unknown']){
  if(filter!=='all'&&filter!==kind)continue;
  for(const a of report[kind]){if(count++>=200)continue;root.append(text('p',kind==='unknown'?`Неизвестно · ${a.code} · ${new Date(a.created).toLocaleString()} · ${a.userName}`:`${kind==='found'?'Найдено':'Не отмечено'} · ${assetLine(a)} · ${a.location||'—'}${kind==='found'?' · '+new Date(a.created).toLocaleString()+' · '+a.userName:''}`,'row'));}
 }
 if(count>200)root.append(text('p','Показаны первые 200 строк. CSV содержит полный отчёт.'));
}
function render(){
 $('network').textContent=navigator.onLine?'Сеть доступна':'Без сети';
 $('navcount').textContent=state.queue.length;
 for(const el of document.querySelectorAll('[data-write]'))el.disabled=working||readOnly;
 $('inventorypanel').hidden=!presence();$('add').hidden=presence();$('markfound').hidden=!presence();$('unknown').hidden=!presence();$('labelinputs').hidden=presence();
 $('modehelp').textContent=presence()?'Отмечайте найденное оборудование и неизвестные наклейки. Номера в карточках не меняются.':'Выберите актив и присвойте ему инвентарный номер. Перед записью проверяются прежний номер и дубликаты.';
 $('scanheading').textContent=presence()?'2. Отметьте найденное оборудование':'2. Сканируйте инвентарный номер';
 $('cataloginfo').textContent=`Карточек: ${state.assets.length}.`+(state.catalogAt?' Загружено: '+new Date(state.catalogAt).toLocaleString()+'.':' Каталог ещё не загружен.')+(state.scope?' Отбор: '+state.scope+'.':'');
 renderResults();renderQueue();renderReport();
}
async function storageInfo(){
 try{const persisted=await navigator.storage?.persisted?.();const estimate=await navigator.storage?.estimate?.();
 $('storageinfo').textContent=`Данные сохранены в IndexedDB. ${persisted?'Защита от автоматической очистки включена.':'Режим обычного хранения. Для резервной копии скачайте JSON во вкладке «Очередь».'}`+(estimate?.usage?' Занято '+(estimate.usage/1048576).toFixed(1)+' МБ.':'');}catch(e){$('storageinfo').textContent='IndexedDB используется для сохранения данных. Сохраняйте резервный JSON.';}
}
async function download(){
 await connect();const user=session.user,types=$('catalogtype').value==='all'?Object.keys(labels):[$('catalogtype').value];
 const entity=$('catalogentity').value,location=$('cataloglocation').value,assets=[];
 for(const type of types){let after=0;do{
  const page=await request('catalog',{type,after,entity,location});
  if(!Array.isArray(page.assets)||page.assets.some(a=>a.type!==type||!Number.isSafeInteger(a.id)||a.id<=after||typeof a.old!=='string'))throw Error('Некорректный ответ каталога.');
  assets.push(...page.assets);if(assets.length>100000)throw Error('Слишком большой каталог. Уточните организацию, кабинет или тип.');
  message(`Загрузка ${labels[type]}: ${assets.length} карточек…`);
  if(page.next===null)break;if(!Number.isSafeInteger(page.next)||page.next<=after)throw Error('Некорректная страница каталога.');after=page.next;
 }while(true);}
 if(state.user!==user)throw Error('Пользователь изменился. Повторите загрузку.');
 const scope=[$('catalogtype').selectedOptions[0]?.textContent,$('catalogentity').selectedOptions[0]?.textContent,$('cataloglocation').selectedOptions[0]?.textContent].filter(Boolean).join(' / ');
 await commit(st=>{st.assets=assets;st.catalogAt=now();st.scope=scope;});
 clearTarget();refreshOptions();await storageInfo();message(`Загружено ${assets.length} карточек. Каталог сохранён для работы без сети.`);
}
function lookup(value){
 clearTarget();const code=value.trim();$('serialquery').value=code;if(!code)throw Error('Код пуст.');
 const found=C.findCode(pool(),code,$('lookupmode').value);renderResults(found);
 if(!found.length){$('code').value=code;throw Error('Код не найден в текущем каталоге или списке проверки. В режиме наличия можно записать неизвестную наклейку.');}
 if(found.length>1)throw Error('Код совпал у нескольких активов. Выберите правильную карточку из результатов.');
 showAsset(found[0]);message('Актив найден. Проверьте карточку перед продолжением.');
}
function target(){
 if(!selected||selected.type!==$('type').value||selected.id!==Number($('assetid').value))throw Error('Сначала выберите и проверьте карточку актива.');
 return selected;
}
async function add({confirmed=false,next=false,photo=null}={}){
 if(!state.user)throw Error('Сначала подключитесь к GLPI.');const a=target(),code=$('code').value.trim();
 if(!code||[...code].length>255||/[\x00-\x1f\x7f]/.test(code))throw Error('Укажите номер от 1 до 255 символов без переводов строки.');
 if(state.queue.some(q=>['save','labels'].includes(q.kind||'save')&&C.key(q)===C.key(a)))throw Error('Этот актив уже ожидает изменения данных.');
 const conflicts=C.duplicates(state.assets,state.queue,a,code);
 if(conflicts.length)throw Error('Номер уже используется: '+conflicts.map(assetLine).join('; '));
 if(navigator.onLine&&session){try{const check=await request('duplicates',{type:a.type,id:a.id,code});if(check.conflicts.length)throw Error('Номер занят: '+check.conflicts.map(assetLine).join('; '));}catch(e){if(!e.message.startsWith('Нет связи'))throw e;}}
 const fields=labelValues(a);
 if(!confirmed&&!confirm(assetDescription(a)+`\n\nНОВЫЙ ИНВЕНТАРНЫЙ НОМЕР: ${code}\nИмя: ${fields.inventoryName}\nШтрихкод: ${fields.inventoryBarcode}\n\nДобавить изменение в очередь?`))return false;
 const q={...a,...fields,kind:'save',code,user:state.user,userName:state.userName,uuid:uuid(),created:now()};
 if(photo)q.photoId=photo.id;
 await commit(st=>{st.queue.push(q);}, {addPhotos:photo?[photo]:[]});if(next||$('twoscan').checked)clearTarget();else $('code').value='';
 message('Изменение сохранено на устройстве. Для записи в GLPI отправьте очередь.');
 return true;
}
function labelValues(a){return {inventoryName:$('inventoryname').value.trim(),inventoryBarcode:$('inventorybarcode').value.trim(),oldInventoryName:a.inventoryName||'',oldInventoryBarcode:a.inventoryBarcode||''};}
async function saveLabels(){
 const a=target(),fields=labelValues(a);
 if(state.queue.some(q=>['save','labels'].includes(q.kind||'save')&&C.key(q)===C.key(a)))throw Error('Для этого актива уже есть изменение в очереди.');
 if(fields.inventoryName===fields.oldInventoryName&&fields.inventoryBarcode===fields.oldInventoryBarcode)throw Error('Поля не изменились.');
 if(fields.inventoryBarcode&&state.assets.some(x=>C.key(x)!==C.key(a)&&C.norm(x.inventoryBarcode)===C.norm(fields.inventoryBarcode)))throw Error('Такой инвентарный штрихкод уже есть у другого актива.');
 if(!confirm(`${assetLine(a)}\nИмя в инвентаризации: ${fields.inventoryName}\nШтрихкод: ${fields.inventoryBarcode}\nСохранить эти поля в очередь?`))return;
 await commit(st=>{st.queue.push({...a,...fields,kind:'labels',code:fields.inventoryBarcode,user:state.user,userName:state.userName,uuid:uuid(),created:now()});});clearTarget();message('Имя и штрихкод сохранены в очередь. Отправьте её в GLPI.');
}
function activeRun(){const r=run();if(!r||r.ended)throw Error('Начните новую проверку наличия.');return r;}
async function markFound({confirmed=false,photo=null}={}){
 const r=activeRun(),a=target();if(!r.assets.some(x=>C.key(x)===C.key(a)))throw Error('Актив вне исходного списка этой проверки.');
 if(r.found.some(x=>C.key(x)===C.key(a)))throw Error('Актив уже отмечен в этой проверке.');
 if(!confirmed&&!confirm(assetDescription(a)+'\n\nПодтвердить, что оборудование найдено?'))return false;
 const record={...a,kind:'presence',uuid:uuid(),user:state.user,userName:state.userName,created:now(),run:r.uuid,runName:r.name,code:$('serialquery').value.trim()||a.old||a.serial||''};
 if(record.code.length>255)throw Error('Слишком длинный код.');
 if(photo)record.photoId=photo.id;
 await commit(st=>{st.runs.find(x=>x.uuid===r.uuid).found.push({...record});st.queue.push(record);}, {addPhotos:photo?[photo]:[]});clearTarget();message('Отметка «найдено» сохранена. Инвентарный номер не менялся.');return true;
}
async function unknown(){
 const r=activeRun(),code=$('code').value.trim()||$('serialquery').value.trim();
 if(!code||[...code].length>255||/[\x00-\x1f\x7f]/.test(code))throw Error('Отсканируйте неизвестную наклейку.');
 if(C.findCode(r.assets,code).length)throw Error('Код найден в списке проверки. Выберите карточку и отметьте наличие.');
 if(r.unknown.some(x=>C.norm(x.code)===C.norm(code)))throw Error('Эта неизвестная наклейка уже записана.');
 const entities=[...new Set(r.assets.map(a=>a.entities_id))];
 let entity=entities.length===1?entities[0]:Number($('filterentity').value);
 if(entities.length!==1&&$('filterentity').value==='')throw Error('Для неизвестной наклейки выберите организацию в фильтре поиска.');
 if(!confirm(`Неизвестная наклейка «${code}»\nПроверка: ${r.name}\nДобавить в отчёт без создания актива?`))return;
 const q={kind:'unknown',uuid:uuid(),run:r.uuid,runName:r.name,user:state.user,userName:state.userName,created:now(),entities_id:entity,code};
 await commit(st=>{st.runs.find(x=>x.uuid===r.uuid).unknown.push(q);st.queue.push(q);});clearTarget();$('serialquery').value='';message('Неизвестная наклейка сохранена в отчёте.');
}
async function sync(){
 await connect(false);if(!state.queue.length){message('Очередь пуста.');return;}
 if(!confirm(`Отправить ${state.queue.length} записей? Изменения номеров будут применены к карточкам, отметки наличия — записаны в журнал.`))return;
 let sent=0;for(const snapshot of [...state.queue]){
  const q={...snapshot,kind:snapshot.kind||'save'};let result;
  try{result=q.kind==='photo'?{ok:true}:await request(q.kind,q);if(!result.ok)throw Error('Сервер не подтвердил запись.');if(q.photoId)result=await uploadPhoto(q);}catch(e){await commit(st=>{const row=st.queue.find(x=>x.uuid===q.uuid);if(row){row.error=e.message;row.attemptedAt=now();}});if(!navigator.onLine||e.status===401||e.status===403)break;continue;}
  if(!result.ok)throw Error('Сервер не подтвердил запись.');
  // If this commit fails, stop: replay of the same UUID is acknowledged by the server.
  await commit(st=>{
   st.queue=st.queue.filter(x=>x.uuid!==q.uuid);st.sent.push({...q,documentId:result.documentId||null,error:null,sentAt:now()});st.sent=st.sent.slice(-500);
   if(['save','labels'].includes(q.kind)){const a=st.assets.find(x=>C.key(x)===C.key(q));if(a){if(q.kind==='save')a.old=q.code;if(typeof q.inventoryName==='string'){a.inventoryName=q.inventoryName;a.inventoryBarcode=q.inventoryBarcode;}}}
  },{deletePhotos:q.photoId?[q.photoId]:[]});sent++;message(`Подтверждено сервером: ${sent}. Осталось в очереди: ${state.queue.length}…`);renderQueue();
 }
 clearTarget();message(`Подтверждено сервером: ${sent}. Осталось в очереди: ${state.queue.length}.`);
}
async function uploadPhoto(q){
 const photo=await store.photo(q.photoId);if(!photo)throw Error('Фото не найдено на устройстве. Восстановите резервный JSON.');
 const form=new FormData();form.append('metadata',JSON.stringify({uuid:q.photoId,type:q.type,id:q.id,user:q.user,kind:photo.kind}));form.append('photo',photo.blob,'mobilescan.jpg');
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),60000);
 try{const r=await fetch(new URL('ajax/photo.php',base),{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'X-Mobilescan-Token':session.token},body:form,signal:controller.signal});if(r.status===401||r.redirected){const e=Error('Войдите в GLPI заново. Фото осталось в очереди.');e.status=401;throw e;}const body=await r.json();if(!r.ok||!body.ok){const e=Error(body.error||'Фото не принято сервером.');e.status=r.status;throw e;}return body;}
 catch(e){if(e.name==='AbortError'||e instanceof TypeError)throw Error('Не удалось отправить фото. Снимок сохранён на устройстве.');throw e;}finally{clearTimeout(timer);}
}
window.mobileScanPhotoTarget=()=>{if(working||readOnly)throw Error('Дождитесь завершения текущего действия.');return {...target()};};
window.mobileScanQueuePhoto=async(photo,asset)=>{
 if(working||readOnly)throw Error('Дождитесь завершения текущего действия.');working=true;render();
 try{if(!state.user)throw Error('Сначала подключитесь к GLPI.');if(!selected||C.key(target())!==C.key(asset))throw Error('Выбран другой актив. Откройте камеру заново.');const q={...asset,kind:'photo',code:'',uuid:uuid(),photoId:photo.id,user:state.user,userName:state.userName,created:now()};await commit(st=>st.queue.push(q),{addPhotos:[photo]});message('Фото техники сохранено. Для добавления в документы GLPI отправьте очередь.');return true;}finally{working=false;render();}
};
function downloadFile(content,name,type){const url=URL.createObjectURL(new Blob([content],{type})),a=document.createElement('a');a.href=url;a.download=name;a.click();setTimeout(()=>URL.revokeObjectURL(url),10000);}
async function backup(){try{
 const photos=[];for(const id of new Set(state.queue.map(q=>q.photoId).filter(Boolean))){const p=await store.photo(id);if(!p)throw Error('Не найдено фото из очереди.');const data=await new Promise((resolve,reject)=>{const r=new FileReader();r.onload=()=>resolve(r.result);r.onerror=()=>reject(r.error);r.readAsDataURL(p.blob);});photos.push({id:p.id,kind:p.kind,data});}
 downloadFile(JSON.stringify({format:'mobilescan-3',base:base.pathname,...state,photos}), 'glpi-scans-'+now().slice(0,10)+'.json','application/json');
 }catch(e){fail(e);}}
async function importQueue(){
 const file=$('import').files[0];if(!file)return;if(file.size>200*1048576)throw Error('Файл больше 200 МБ.');
 const data=JSON.parse(await file.text());if(!['mobilescan-1','mobilescan-2','mobilescan-3'].includes(data.format)||data.base!==base.pathname||!Array.isArray(data.queue)||data.queue.length>100000)throw Error('Неподходящий файл.');
 await connect(false);if(data.user!==state.user)throw Error('Резервная копия принадлежит другому пользователю.');
 const incoming=[],known=new Set(state.queue.map(x=>x.uuid)),targets=new Set(state.queue.filter(q=>['save','labels'].includes(q.kind||'save')).map(C.key));
 for(const raw of data.queue){
  const q={...raw,kind:raw.kind||'save'};if(!C.validateRecord(q,labels,state.user))throw Error('Файл содержит некорректную запись. Импорт отменён.');
  if(known.has(q.uuid))continue;
  if(['save','labels'].includes(q.kind)&&targets.has(C.key(q)))throw Error('В очереди уже есть изменение для '+assetLine(q)+'. Импорт отменён.');
  known.add(q.uuid);if(['save','labels'].includes(q.kind))targets.add(C.key(q));incoming.push(q);
 }
 if(data.photos!==undefined&&!Array.isArray(data.photos))throw Error('Некорректный список фотографий.');
 const photos=[];const photoIds=new Set();
 for(const q of incoming)if(q.photoId){if(photoIds.has(q.photoId)||state.queue.some(x=>x.photoId===q.photoId))throw Error('Фото повторяется в резервной копии.');const p=data.photos?.find(p=>p.id===q.photoId);if(!p||!['label','equipment'].includes(p.kind)||typeof p.data!=='string'||p.data.length>3000000||!/^data:image\/jpeg;base64,[a-z0-9+/]+=*$/i.test(p.data))throw Error('Не найдено корректное фото в резервной копии.');const blob=await (await fetch(p.data)).blob();const bitmap=await createImageBitmap(blob);if(bitmap.width>3000||bitmap.height>3000){bitmap.close();throw Error('Слишком большое фото.');}bitmap.close();photos.push({id:p.id,kind:p.kind,blob});photoIds.add(p.id);}
 const runs=[];
 if(data.format!=='mobilescan-1'&&Array.isArray(data.runs))for(const r of data.runs){
  if(state.runs.some(x=>x.uuid===r.uuid))continue;
  if(typeof r.uuid!=='string'||!/^[a-f0-9-]{36}$/i.test(r.uuid)||typeof r.name!=='string'||!Array.isArray(r.assets)||!Array.isArray(r.found)||!Array.isArray(r.unknown)||r.user!==state.user)throw Error('Некорректный отчёт в резервной копии.');
  if(r.assets.some(a=>!Object.hasOwn(labels,a.type)||!Number.isSafeInteger(a.id)||typeof a.name!=='string'))throw Error('Некорректная карточка в отчёте.');
  if([...r.found,...r.unknown].some(q=>!C.validateRecord(q,labels,state.user)))throw Error('Некорректная отметка в отчёте.');runs.push(r);
 }
 if(!confirm(`Добавить ${incoming.length} записей и ${runs.length} отчётов? Убедитесь, что файл относится к этому серверу GLPI.`))return;
 await commit(st=>{st.queue.push(...incoming);st.runs.push(...runs);},{addPhotos:photos});refreshOptions();$('import').value='';message('Импорт завершён. Проверьте очередь перед отправкой.');
}
function reportExport(){
 const r=run();if(!r)throw Error('Выберите проверку.');const data=C.report(r),rows=[['Проверка','Результат','Тип','ID','Название','Организация','Местоположение','Серийный','Инвентарный','Код наклейки','Дата сканирования','Сотрудник']];
 for(const kind of ['found','missing','unknown'])for(const a of data[kind])rows.push([r.name,{found:'Найдено',missing:'Не отмечено',unknown:'Неизвестная наклейка'}[kind],a.typeLabel||labels[a.type]||'',a.id||'',a.name||'',a.entity||'',a.location||'',a.serial||'',a.old||'',a.code||'',a.created||'',a.userName||'']);
 downloadFile(C.csv(rows),'glpi-inventory-'+r.uuid+'.csv','text/csv;charset=utf-8');
}
function stop(){cameraEpoch++;if(reader){reader.reset();reader=null;}const stream=$('video').srcObject;if(stream)stream.getTracks().forEach(t=>t.stop());$('video').srcObject=null;$('video').hidden=true;torch=false;$('torch').disabled=true;$('torch').textContent='Фонарик недоступен';}
async function devices(){const list=await navigator.mediaDevices.enumerateDevices();optionList('device',list.filter(x=>x.kind==='videoinput').map((x,i)=>[x.deviceId,x.label||'Камера '+(i+1)]),['Задняя камера автоматически','']);}
async function camera(purpose){
 stop();if(!window.isSecureContext||!navigator.mediaDevices?.getUserMedia)throw Error('Камера требует HTTPS, доверенного сертификата и разрешения браузера.');
 if(!window.ZXing)throw Error('Библиотека сканирования не загружена. Откройте страницу с сетью.');
 $('video').hidden=false;reader=new ZXing.BrowserMultiFormatReader(new Map([[ZXing.DecodeHintType.TRY_HARDER,true]]));const epoch=cameraEpoch;
 const device=$('device').value;const video=device?{deviceId:{exact:device},width:{ideal:1280}}:{facingMode:{ideal:'environment'},width:{ideal:1280}};
 try{await reader.decodeFromConstraints({audio:false,video},$('video'),result=>{
  if(!result||epoch!==cameraEpoch)return;const code=result.getText();stop();navigator.vibrate?.(80);
  try{if(purpose==='lookup')lookup(code);else if(purpose==='barcode'){$('inventorybarcode').value=code;message('Штрихкод прочитан в отдельное поле. Напечатанный инвентарный номер можно распознать через OCR.');}else{$('code').value=code;message('Номер распознан. Проверьте карточку и добавьте запись.');}}catch(e){fail(e);}
 });}catch(e){stop();throw Error('Не удалось включить камеру: '+e.message);}
 if(epoch!==cameraEpoch)return;
 $('video').scrollIntoView({block:'center',behavior:'instant'});
 await devices();const track=$('video').srcObject?.getVideoTracks()[0];const supported=!!track?.getCapabilities?.().torch;$('torch').disabled=!supported;$('torch').textContent=supported?'Включить фонарик':'Фонарик не поддерживается этой камерой';
}
async function boot(){
 $('login').href=new URL('front/scan.php',base).href;
 $('relogin').href=$('login').href;
 const certificate=new URL('../../glpi-local-ca.crt',base);$('certificate').href=certificate.href;
 certificate.protocol='http:';certificate.port='';$('certificate-http').href=certificate.href;
 $('export').onclick=backup;$('stop').onclick=stop;
 for(const button of document.querySelectorAll('[data-tab]'))button.onclick=()=>{if(button.dataset.tab==='check'){$('mode').value='presence';render();}go(button.dataset.tab);};
 $('installapp').onclick=async()=>{if(installPrompt){await installPrompt.prompt();await installPrompt.userChoice;installPrompt=null;}else message('В Chrome откройте меню ⋮ → «Установить приложение» или «Добавить на главный экран». Затем откройте сканер с его значка.');};
 try{
  if(navigator.locks){await new Promise((resolve,reject)=>{navigator.locks.request('mobilescan-writer:'+base.pathname,{ifAvailable:true},async lock=>{if(!lock){reject(Error('Сканер уже открыт в другой вкладке. Закройте её и обновите страницу.'));return;}resolve();await new Promise(r=>{releaseLock=r;});}).catch(reject);});}
  store=await MobileScanStore.open(dbName);const saved=await store.read();
  if(saved)state={...state,...saved};else{
   const old=localStorage.getItem(legacyKey);if(old){const data=JSON.parse(old);if(!Array.isArray(data.queue)||!Array.isArray(data.assets))throw Error('Некорректное прежнее хранилище.');state={...state,...data};}
   state.schema=3;state.queue=state.queue.map(q=>({...q,kind:q.kind||'save'}));await store.write(state);
   // Leave a recovery copy until the user explicitly clears site data.
  }
  if(!Array.isArray(state.assets)||!Array.isArray(state.queue)||!Array.isArray(state.runs))throw Error('Повреждено локальное хранилище.');
  readOnly=false;labels={...defaults,...state.types};refreshOptions();render();await storageInfo();
 }catch(e){try{const old=JSON.parse(localStorage.getItem(legacyKey)||'null');if(old)state={...state,...old};}catch(_){}render();fail(e);return;}
 $('connect').onclick=act(()=>connect());$('download').onclick=act(download);$('sync').onclick=act(sync);$('add').onclick=act(add);$('savelabels').onclick=act(saveLabels);$('markfound').onclick=act(markFound);$('unknown').onclick=act(unknown);$('import').onchange=act(importQueue);
 $('persistent').onclick=act(async()=>{const granted=await navigator.storage?.persist?.();await storageInfo();message(granted?'Защита от автоматической очистки включена.':'Данные сохраняются в обычном режиме. Решение о постоянном хранении принимает браузер. Установите сканер на главный экран и сохраняйте резервный JSON.');});
 $('load').onclick=act(async()=>{const type=$('type').value,id=Number($('assetid').value);if(!Object.hasOwn(labels,type)||!Number.isSafeInteger(id)||id<1)throw Error('Укажите тип и числовой ID.');const cached=state.assets.find(a=>a.type===type&&a.id===id);if(!navigator.onLine&&cached){showAsset(cached);return;}const a=await request('asset',{type,id});await commit(st=>{st.assets=st.assets.filter(x=>C.key(x)!==C.key(a));st.assets.push(a);});refreshOptions();showAsset(a);});
 $('mode').onchange=()=>{stop();clearTarget();render();};
 $('search').oninput=()=>{clearTarget();renderResults();};for(const id of ['filtertype','filterentity','filterlocation'])$(id).onchange=()=>{clearTarget();renderResults();};
 $('catalogentity').onchange=refreshOptions;
 $('type').onchange=clearTarget;$('assetid').oninput=()=>{selected=null;markSelection();$('asset').textContent='Нажмите «Проверить и загрузить карточку».';$('code').value='';};
 $('findserial').onclick=()=>{try{lookup($('serialquery').value);}catch(e){fail(e);}};$('serialquery').oninput=clearTarget;
 $('serialcamera').onclick=act(()=>{clearTarget();return camera('lookup');});$('camera').onclick=act(()=>camera(presence()||!selected?'lookup':$('scanpurpose').value==='barcode'?'barcode':'inventory'));
 $('torch').onclick=async()=>{try{const track=$('video').srcObject?.getVideoTracks()[0];if(!track?.getCapabilities?.().torch)throw Error('Фонарик недоступен.');await track.applyConstraints({advanced:[{torch:!torch}]});torch=!torch;$('torch').textContent=torch?'Выключить фонарик':'Включить фонарик';}catch(e){fail(e);}};
 $('device').onchange=()=>{if(reader)act(()=>camera(presence()||!selected?'lookup':$('scanpurpose').value==='barcode'?'barcode':'inventory'))();};
 $('startrun').onclick=act(async()=>{const assets=state.assets.filter(a=>C.matches(a,$('search').value,filters(),labels));if(!assets.length)throw Error('Нет активов в текущем отборе каталога.');const name=$('runname').value.trim();if(!name||name.length>255)throw Error('Введите название проверки до 255 символов.');if(state.runs.some(r=>!r.ended))throw Error('Сначала выберите и завершите незавершённую проверку.');if(!confirm(`Проверка «${name}»: ${assets.length} активов из текущего каталога. Зафиксировать исходный список?`))return;const r={uuid:uuid(),name,started:now(),user:state.user,userName:state.userName,assets:structuredClone(assets),found:[],unknown:[]};await commit(st=>{st.runs.push(r);st.activeRun=r.uuid;});refreshOptions();clearTarget();message('Проверка начата. Сканируйте наклейки и подтверждайте наличие.');});
 $('finishrun').onclick=act(async()=>{const r=activeRun();if(!confirm(`Завершить «${r.name}»? Неотмеченные активы останутся в отчёте.`))return;await commit(st=>{st.runs.find(x=>x.uuid===r.uuid).ended=now();});refreshOptions();clearTarget();});
 $('runselect').onchange=act(async()=>{const id=$('runselect').value||null;await commit(st=>{st.activeRun=id;});clearTarget();});
 $('reportfilter').onchange=renderReport;$('reportexport').onclick=()=>{try{reportExport();}catch(e){fail(e);}};
 $('history').onclick=act(async()=>{await connect(false);const data=await request('history',{});const root=$('serverhistory');root.replaceChildren();for(const e of data.events)root.append(text('p',`${e.date_scanned||e.date_creation} UTC · ${e.kind} · ${e.name||'Неизвестная наклейка'} #${e.items_id||''} · ${e.code} · ${e.run_name||''}`,'row'));if(!data.events.length)root.textContent='Журнал пуст.';});
 try{await connect();}catch(e){fail(e);}render();
 if('serviceWorker' in navigator){try{const registration=await navigator.serviceWorker.register(new URL('sw.js',base));await navigator.serviceWorker.ready;if(registration.waiting)message('Доступна новая версия. Закройте вкладки сканера и откройте его заново.');else message($('status').textContent+'\nОфлайн-страница готова.');}catch(e){message($('status').textContent+'\nОфлайн-загрузка не готова: '+e.message);}}
}
window.addEventListener('online',()=>{render();message('Связь появилась. Для отправки нажмите «Отправить очередь».');});window.addEventListener('offline',()=>{render();message('Без сети. Работайте с загруженным каталогом; сканы сохраняются на устройстве.');});
window.addEventListener('pagehide',()=>{stop();releaseLock?.();});
window.addEventListener('beforeinstallprompt',e=>{e.preventDefault();installPrompt=e;});
window.addEventListener('mobilescan-ocr-camera',()=>stop());
window.addEventListener('mobilescan-photo-camera',()=>stop());
window.addEventListener('mobilescan-ocr-ready',()=>storageInfo());
window.mobileScanApplyOCR=async data=>{
 if(working)throw Error('Дождитесь завершения текущего действия.');
 if(readOnly||!store)throw Error('Хранилище недоступно для записи. Подключитесь к GLPI и повторите.');
 working=true;render();
 try{
  if(data.purpose==='lookup'){lookup(data.number);go('scan');return true;}
  target();
  if(presence()){await markFound({confirmed:true,photo:data.photo});}
  else{$('code').value=data.number;if(data.name)$('inventoryname').value=data.name;if(data.barcode)$('inventorybarcode').value=data.barcode;await add({confirmed:true,next:true,photo:data.photo});}
  go('scan');return true;
 }finally{working=false;render();}
};
window.mobileScanReady=boot();
})();
