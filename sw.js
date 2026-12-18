const shell='apg-public-v1',bible='apg-bible-v1';
const paths=['/','/bible.html','/journey.html','/offline.js','/audience.js','/explore.js','/playback.js','/notifications.js','/app.webmanifest','/icon.php?size=192','/icon.php?size=180','/icon.php?size=512'];
self.addEventListener('install',event=>event.waitUntil(self.skipWaiting()));
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
self.addEventListener('message',event=>{
 if(event.data==='offline-version')event.ports[0]?.postMessage('apg-public-v1');
});
function fallback(){
 return new Response(`<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><meta charset="utf-8"><title>Offline · Apostle Paul Gospel</title>
 <style>body{margin:12vh auto;padding:24px;max-width:480px;background:#112340;color:#fff8ec;font:17px/1.6 system-ui}h1{font:36px Georgia}a,button{display:inline-block;border-radius:20px;color:#112340;background:#f2c883;text-decoration:none;border:none;padding:10px 16px;font:inherit;margin:6px}</style>
 <h1>You’re offline</h1><p>This page needs an internet connection. If you saved the Bible on this device, you can keep reading.</p>
 <a href="/bible.html">Bible</a><a href="/journey.html">Daily walk</a><button onclick="location.reload()">Try again</button></html>`,
 {status:503,headers:{'Content-Type':'text/html;charset=utf-8','Cache-Control':'no-store'}});
}
async function loadPublic(request,path){
 const cache=await caches.open(shell);
 const stored=await cache.match(path);
 if(stored&&self.navigator.onLine===false)return stored;
 try{
  const network=fetch(request);
  const response=stored?await Promise.race([network,new Promise(resolve=>setTimeout(()=>resolve(stored),1800))]):await network;
  if(response===stored)return stored;
  if(!response.ok&&stored)return stored;
  if(stored&&response.status===200&&!response.redirected&&new URL(response.url).origin===location.origin){
   try{await cache.put(path,response.clone())}catch{}
  }
  return response;
 }catch{return stored||(request.mode==='navigate'?fallback():Response.error())}
}
self.addEventListener('fetch',event=>{
 const r=event.request,u=new URL(r.url);
 if(r.method!=='GET'||u.origin!==location.origin)return;
 const path=u.pathname==='/index.html'&&!u.search?'/':u.pathname+u.search;
 if(path==='/kjv.php'){
  event.respondWith(caches.open(bible).then(c=>c.match(path)).then(saved=>saved||fetch(r)).catch(()=>fetch(r)));
 }else if(paths.includes(path)){
  event.respondWith(loadPublic(r,path).catch(()=>fetch(r)));
 }else if(r.mode==='navigate')event.respondWith(fetch(r).catch(fallback));
});

self.addEventListener('push',event=>{
 event.waitUntil(self.registration.showNotification('Apostle Paul Gospel',{
  body:'Open Notifications to check your updates.',icon:'/icon.php?size=192',tag:'apg-updates'
 }));
});
self.addEventListener('notificationclick',event=>{
 event.notification.close();
 event.waitUntil(self.clients.openWindow('/notifications.html'));
});
