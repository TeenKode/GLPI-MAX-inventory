(function(root){
 'use strict';
 const request=r=>new Promise((resolve,reject)=>{r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(r.error);});
 class Store{
  constructor(db){this.db=db;this.tail=Promise.resolve();this.revision=0;}
  static async open(name){
   const r=indexedDB.open(name,2);
   r.onupgradeneeded=()=>{for(const name of ['state','photos'])if(!r.result.objectStoreNames.contains(name))r.result.createObjectStore(name);};
   const db=await request(r);db.onversionchange=()=>db.close();return new Store(db);
  }
  async read(){const value=await request(this.db.transaction('state','readonly').objectStore('state').get('current'));this.revision=value?._rev||0;return value;}
  async photo(id){return request(this.db.transaction('photos','readonly').objectStore('photos').get(id));}
  write(value,{addPhotos=[],deletePhotos=[]}={}){
   const snapshot=structuredClone(value);
   const save=()=>new Promise((resolve,reject)=>{
    const tx=this.db.transaction(['state','photos'],'readwrite'),store=tx.objectStore('state');let reason=null;
    const r=store.get('current');r.onsuccess=()=>{if((r.result?._rev||0)!==this.revision){reason=Error('Данные изменены в другой вкладке. Сохраните JSON и обновите страницу.');tx.abort();return;}snapshot._rev=this.revision+1;store.put(snapshot,'current');const photos=tx.objectStore('photos');for(const p of addPhotos)photos.put(p,p.id);for(const id of deletePhotos)photos.delete(id);};
    tx.oncomplete=()=>{this.revision=snapshot._rev;resolve();};tx.onabort=()=>reject(reason||tx.error||Error('Запись в IndexedDB отменена'));tx.onerror=()=>{};
   });
   const result=this.tail.then(save);this.tail=result.catch(()=>{});return result;
  }
 }
 if(typeof module==='object'&&module.exports)module.exports=Store;else root.MobileScanStore=Store;
})(typeof globalThis!=='undefined'?globalThis:this);
