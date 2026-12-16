// Keep authenticated pages, publications and conversations out of offline storage.
self.addEventListener('install',event=>event.waitUntil(self.skipWaiting()));
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
self.addEventListener('fetch',event=>{
 if(event.request.method!=='GET'||event.request.mode!=='navigate'||new URL(event.request.url).origin!==location.origin)return;
 event.respondWith(fetch(event.request).catch(()=>new Response(
  '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Apostle Paul Gospel</title><body style="background:#112340;color:#faf7ef;padding:12vw;font:18px system-ui"><h1>Apostle Paul Gospel</h1><p>You’re offline. Reconnect to load this page.</p><button style="padding:14px 24px" onclick="location.reload()">Try again</button></body>',
  {status:503,headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}})));
});
