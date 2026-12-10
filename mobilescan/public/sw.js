const VERSION='0.7.0';
const BASE=new URL('./',self.location.href);
const CACHE='mobilescan:'+BASE.pathname+':'+VERSION;
const FILES=['app.html','app.js','core.js','storage.js','photos.js','ocr.js','orientation.js','app.css','manifest.webmanifest','icon.svg','icon-192.png','icon-512.png','vendor/zxing.js'];
const url=file=>new URL(file+'?v='+VERSION,BASE).href;
self.addEventListener('install',e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(FILES.map(url))).then(()=>self.skipWaiting())));
self.addEventListener('activate',e=>e.waitUntil(self.clients.claim()));
self.addEventListener('fetch',e=>{
 if(e.request.method!=='GET')return;
 const u=new URL(e.request.url),file=FILES.find(file=>u.origin===BASE.origin&&u.pathname===new URL(file,BASE).pathname);
 if(u.origin===BASE.origin&&(u.pathname.startsWith(new URL('vendor/ocr/',BASE).pathname)||u.pathname.startsWith(new URL('vendor/orientation/',BASE).pathname))){e.respondWith(caches.open('mobilescan-ocr-6.0.1-rus-eng-v1').then(async c=>{const cached=await c.match(e.request);if(cached)return cached;const response=await fetch(e.request);if(response.ok){try{await c.put(e.request,response.clone());}catch(err){/* Online recognition still works if caching is unavailable. */}}return response;}));return;}
 if(!file||u.searchParams.has('v')&&u.searchParams.get('v')!==VERSION)return;
 e.respondWith(caches.open(CACHE).then(async c=>(await c.match(url(file)))||fetch(e.request)));
});
