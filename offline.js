(()=>{
 const $=s=>document.querySelector(s),save=$('#saveBible'),remove=$('#removeBible'),status=$('#offlineStatus'),summary=$('#offlineTitle');
 const paths=['/','/bible.html','/journey.html','/offline.js','/app.webmanifest','/icon.php?size=192','/icon.php?size=180','/icon.php?size=512'];
 const extras=['/audience.js','/explore.js','/playback.js','/notifications.js'];
 const shell='apg-public-v1',bible='apg-bible-v1';
 let ready=false,busy=false;
 function connection(){
  const bar=$('#connection');
  bar.hidden=navigator.onLine;
  bar.textContent=ready?'Offline · Bible and Daily Walk are available.':'Offline · Reconnect to save the Bible.';
 }
 function report(message){
  summary.textContent=ready?'Bible saved offline':'Offline Bible';
  save.hidden=ready;remove.hidden=!ready;status.textContent=message;
  connection();
 }
 function lock(value){busy=value;save.disabled=remove.disabled=value}
 async function check(){
  const cache=await caches.open(shell);
  ready=!!(await (await caches.open(bible)).match('/kjv.php'))&&(await Promise.all(paths.map(p=>cache.match(p)))).every(Boolean);
  // Repair earlier downloads without replacing the saved Bible.
  if(ready&&navigator.onLine&&!busy){
   void Promise.allSettled(extras.map(async path=>{
    if(await cache.match(path))return;
    const response=await get(path);
    if(!busy&&await cache.match('/'))await cache.put(path,response);
   }));
  }
  report(ready?'All 66 KJV books and Daily Walk are saved here. Account sync and media need a connection.':'Save all 66 KJV books and Daily Walk in this browser. About 4.5 MB. Clearing site data removes the download.');
 }
 async function worker(){
  const reg=await navigator.serviceWorker.register('/sw.js',{updateViaCache:'none'});
  await navigator.serviceWorker.ready;
  for(let i=0;i<10;i++){
   const ok=await new Promise(resolve=>{
    const ch=new MessageChannel();
    ch.port1.onmessage=e=>resolve(e.data===shell);
    reg.active?.postMessage('offline-version',[ch.port2]);
    setTimeout(()=>{ch.port1.close();resolve(false)},500);
   });
   if(ok)return;
  }
  throw Error();
 }
 async function get(path){
  const r=await fetch(path,{cache:'no-cache',signal:AbortSignal.timeout(45000)});
  if(!r.ok||r.redirected)throw Error();
  if(path==='/'||path.endsWith('.html')){
   const html=await r.clone().text();
   if(!html.includes('Apostle Paul Gospel')||!html.includes('</html>'))throw Error();
  }
  return r;
 }
 save.onclick=async()=>{
  if(busy)return;
  lock(true);status.textContent='Preparing offline reading…';
  try{
   await worker();
   const cache=await caches.open(shell);
   await Promise.all([...paths,...extras.filter(p=>p!=='/audience.js')].map(async path=>cache.put(path,await get(path))));
   status.textContent='Saving and checking the Bible…';
   const response=await get('/kjv.php'),books=await response.clone().json();
   if(books.length!==66||books[0].name!=='Genesis'||books[65].name!=='Revelation'||books.reduce((n,b)=>n+b.chapters.length,0)!==1189||books.reduce((n,b)=>n+b.chapters.reduce((m,c)=>m+c.length,0),0)!==31102)throw Error();
   await (await caches.open(bible)).put('/kjv.php',response);
   await check();
  }catch{status.textContent='Could not finish saving. Check your connection and free space, then retry.'}
  finally{lock(false)}
 };
 remove.onclick=async()=>{
  if(!confirm('Remove the offline Bible and app files? Your notes, bookmarks and journal will stay in this browser.'))return;
  lock(true);
  try{await Promise.all([caches.delete(shell),caches.delete(bible)]);await check()}
  catch{status.textContent='Could not remove the download. Please retry.'}
  finally{lock(false)}
 };
 window.addEventListener('online',connection);window.addEventListener('offline',connection);connection();
 if(!('serviceWorker' in navigator&&'caches' in window&&window.isSecureContext)){
  status.textContent='Offline storage is unavailable in this browser.';save.hidden=true;return;
 }
 navigator.serviceWorker.register('/sw.js',{updateViaCache:'none'}).catch(()=>{});
 check().catch(()=>{status.textContent='Storage unavailable. Please check your browser settings.'});
 window.addEventListener('pageshow',e=>{if(e.persisted&&!busy)check().catch(()=>{})});
})();
