(function(root,factory){const value=factory();if(typeof module==='object'&&module.exports)module.exports=value;else root.MobileScanCore=value;})(typeof globalThis!=='undefined'?globalThis:this,()=>{
 'use strict';
 const key=a=>a.type+':'+a.id;
 const norm=v=>String(v??'').normalize('NFKC').trim().toLocaleLowerCase('ru').replace(/ё/g,'е');
 const fields=['id','name','inventoryName','inventoryBarcode','typeLabel','serial','old','location','room','building','entity','assignedUser','technician','group','techGroup','manufacturer','model','assetType','status','contact','contactNumber','comment','uuid','ip','mac','networkName'];
 function matches(a,query,filters={},labels={}){
  if(filters.type&&a.type!==filters.type)return false;
  if(filters.entity!==undefined&&filters.entity!==''&&Number(a.entities_id)!==Number(filters.entity))return false;
  if(filters.location!==undefined&&filters.location!==''&&Number(a.locations_id)!==Number(filters.location))return false;
  const haystack=norm(fields.map(f=>a[f]??'').join(' ')+' '+(labels[a.type]||'')+' '+a.type);
  return norm(query).split(/\s+/).filter(Boolean).every(word=>haystack.includes(word));
 }
 function duplicates(assets,queue,target,code){
  const seen=new Map();
  for(const a of assets)if(key(a)!==key(target)&&norm(a.old)&&norm(a.old)===norm(code))seen.set(key(a),a);
  for(const a of queue)if((a.kind||'save')==='save'&&key(a)!==key(target)&&norm(a.code)===norm(code))seen.set(key(a),a);
  return [...seen.values()];
 }
 function findCode(assets,code,mode='either'){
  const n=norm(code);if(!n)return [];
  return assets.filter(a=>(['either','serial'].includes(mode)&&norm(a.serial)&&norm(a.serial)===n)||(['either','inventory'].includes(mode)&&norm(a.old)&&norm(a.old)===n)||(['either','barcode'].includes(mode)&&norm(a.inventoryBarcode)&&norm(a.inventoryBarcode)===n));
 }
 function report(run){
  if(!run)return {found:[],missing:[],unknown:[]};
  const records=new Map((run.found||[]).map(r=>[key(r),r]));
  return {found:run.assets.filter(a=>records.has(key(a))).map(a=>({...a,...records.get(key(a))})),missing:run.assets.filter(a=>!records.has(key(a))),unknown:run.unknown||[]};
 }
 function csv(rows){
  const cell=v=>{let s=String(v??'');if(/^[\s]*[=+\-@]/.test(s))s="'"+s;return '"'+s.replace(/"/g,'""')+'"';};
  return '\uFEFF'+rows.map(row=>row.map(cell).join(';')).join('\r\n');
 }
 function validateRecord(q,types,user){
  const kind=q?.kind||'save';
  if(!q||!['save','presence','unknown','labels','photo'].includes(kind)||q.user!==user||typeof q.uuid!=='string'||!/^[a-f0-9-]{36}$/i.test(q.uuid))return false;
  if((kind==='photo'&&!q.photoId)||q.photoId&&(kind==='unknown'||typeof q.photoId!=='string'||!/^[a-f0-9-]{36}$/i.test(q.photoId)))return false;
  if(typeof q.code!=='string'||[...q.code].length>255||/[\x00-\x1f\x7f]/.test(q.code))return false;
  if(kind!=='unknown'&&(!Object.hasOwn(types,q.type)||!Number.isSafeInteger(q.id)||q.id<1))return false;
  if(kind==='save'&&(!q.code||typeof q.old!=='string'))return false;
  if(kind==='labels'||kind==='save'&&Object.hasOwn(q,'inventoryName'))for(const field of ['inventoryName','inventoryBarcode','oldInventoryName','oldInventoryBarcode'])if(typeof q[field]!=='string'||[...q[field]].length>255||/[\x00-\x1f\x7f]/.test(q[field]))return false;
  if(['presence','unknown'].includes(kind)&&(typeof q.run!=='string'||!/^[a-f0-9-]{36}$/i.test(q.run)||typeof q.runName!=='string'||!q.code&&kind==='unknown'))return false;
  return true;
 }
 return {key,norm,fields,matches,duplicates,findCode,report,csv,validateRecord};
});
