(()=>{
 const pref='apgAudience',last='apgVisitDay';
 const allowed=()=>navigator.doNotTrack!=='1'&&!navigator.globalPrivacyControl;
 function send(metric,data){
  if(!allowed()||!navigator.onLine)return;
  return fetch('/ministry.php?metric='+metric,{method:'POST',headers:{'X-APG':'1'},credentials:'omit',referrerPolicy:'no-referrer',body:new URLSearchParams(data),keepalive:true}).catch(()=>{});
 }
 const toggle=document.querySelector('#audienceChoice');
 const {item,kind}=document.currentScript.dataset;
 if(kind==='Videos'){
  const video=document.querySelector('video');
  if(video)video.addEventListener('playing',()=>send('video',{item}));
  // A YouTube iframe does not report playback. Only count explicit outbound clicks.
  document.querySelector('a[href^="https://youtu.be/"]')?.addEventListener('click',()=>send('video',{item}));
 }
 if(kind==='Teachings')document.querySelector('main').dataset.teaching=item;
 if(!toggle&&(document.querySelector('#minLinks')||kind==='Teachings')){
  const counted=new Set(),visible=new Map();
  document.addEventListener('visibilitychange',()=>visible.clear());
  setInterval(()=>{
   if(document.hidden)return;
   const now=performance.now(),seen=new Set();
   for(const el of document.querySelectorAll('[data-teaching]')){
    const id=el.dataset.teaching;
    if(counted.has(id))continue;
    const r=el.getBoundingClientRect();
    if(!r.height||Math.min(r.bottom,innerHeight)-Math.max(0,r.top)<Math.min(r.height/2,120))continue;
    seen.add(id);
    if(!visible.has(id))visible.set(id,now);
    if(now-visible.get(id)>=5000){counted.add(id);send('teaching',{item:id})}
   }
   for(const id of visible.keys())if(!seen.has(id))visible.delete(id);
  },1000);
 }
 try{
  if(toggle){
   toggle.checked=allowed()&&localStorage.getItem(pref)==='yes';
   toggle.disabled=!allowed();
   toggle.onchange=()=>{
    try{
     if(toggle.checked)localStorage.setItem(pref,'yes');
     else{localStorage.removeItem(pref);localStorage.removeItem(last)}
    }catch{toggle.checked=false;toggle.disabled=true}
   };
  }
  if(!allowed()||!navigator.onLine||localStorage.getItem(pref)!=='yes')return;
  const day=new Date(Date.now()+3600000).toISOString().slice(0,10);
  const prev=localStorage.getItem(last);
  if(prev!==day){
   localStorage.setItem(last,day);
   send('visit',{opt:'yes',month:prev?.slice(0,7)===day.slice(0,7)?0:1,return:prev&&prev<day?1:0});
  }
  let current;
  window.apgChapterOpen=ref=>{
   try{
    if(ref!==current&&localStorage.getItem(pref)==='yes'){current=ref;send('chapter',{ref,opt:'yes'})}
   }catch{}
  };
 }catch{}
})();
