// One native audio element per player. Keep the operating system's media session
// in sync without starting playback automatically on page load.
window.apgPlayback = function(audio, storageKey, getQueue) {
 const session=navigator.mediaSession;
 let track, actions, album, lastWrite=0, pending=0, owns=false;
 function optional(fn){try{return fn()}catch{}}
 function read(){
   return optional(()=>{
     const row=JSON.parse(localStorage.getItem(storageKey));
     if(row&&typeof row.id==='string'&&Number.isFinite(row.at)&&row.at>=3&&Array.isArray(row.ids))return row;
   });
 }
 function save(){
   if(!storageKey||!track||pending||!audio.readyState)return;
   const at=Math.floor(audio.currentTime);
   optional(()=>{
     if(audio.ended||at<3||audio.duration-at<2){
       if(read()?.id===track.id)localStorage.removeItem(storageKey);
     }else{
       localStorage.setItem(storageKey,JSON.stringify({id:track.id,at,ids:getQueue().map(t=>t.id)}));
     }
   });
   lastWrite=Date.now();
 }
 function position(){
   if(!owns||!session)return;
   optional(()=>{
     if(Number.isFinite(audio.duration)&&audio.duration>0)
       session.setPositionState({duration:audio.duration,position:Math.min(audio.duration,Math.max(0,audio.currentTime)),playbackRate:audio.playbackRate});
     else session.setPositionState();
   });
 }
 function seek(t){
   if(Number.isFinite(t)&&Number.isFinite(audio.duration))audio.currentTime=Math.min(audio.duration,Math.max(0,t));
 }
 function release(){
   if(!owns||!session)return;
   owns=false;
   for(const name of Object.keys(actions))optional(()=>session.setActionHandler(name,null));
   optional(()=>session.setPositionState());
   optional(()=>session.metadata=null);
   optional(()=>session.playbackState='none');
 }
 function activate(){
   if(!track)return;
   if(!session)return;
   owns=true;
   const artwork=[{src:'/icon.php?size=512',sizes:'512x512',type:'image/png'}];
   if(track.cover)artwork.unshift({src:'/panel.php?cover='+encodeURIComponent(track.id),type:track.cover});
   optional(()=>session.metadata=new MediaMetadata({title:track.title,album,artist:'Apostle Paul Gospel',artwork}));
   for(const [name,fn] of Object.entries(actions))optional(()=>session.setActionHandler(name,fn));
   optional(()=>session.playbackState='playing');
   position();
 }
 function restore(){
   if(!pending||!Number.isFinite(audio.duration)||audio.duration<=0)return;
   if(pending<audio.duration-1)seek(pending);
   pending=0;
 }
 audio.addEventListener('loadedmetadata',restore);
 audio.addEventListener('durationchange',restore);
 audio.addEventListener('play',()=>{
   optional(()=>{if(navigator.audioSession)navigator.audioSession.type='playback'});
 });
 audio.addEventListener('playing',activate);
 audio.addEventListener('pause',()=>{
   save();
   if(owns)optional(()=>session.playbackState='paused');
   position();
 });
 audio.addEventListener('ended',()=>{save();if(audio.ended)release()});
 audio.addEventListener('seeked',()=>{save();position()});
 audio.addEventListener('ratechange',position);
 audio.addEventListener('timeupdate',()=>{if(Date.now()-lastWrite>4000)save()});
 window.addEventListener('pagehide',save);
 document.addEventListener('visibilitychange',()=>{if(document.hidden)save()});
 return {
   read,save,release,
   reset(){save();release();track=null;pending=0},
   select(item,label,previous,next,at=0){
     track=item;album=label;pending=at;
     actions={
       play:()=>audio.play().catch(()=>{}),pause:()=>audio.pause(),
       previoustrack:previous,nexttrack:next,
       seekto:e=>seek(e.seekTime),
       seekbackward:e=>seek(audio.currentTime-(e.seekOffset||10)),
       seekforward:e=>seek(audio.currentTime+(e.seekOffset||10))
     };
     if(audio.readyState)restore();
     if(!audio.paused)activate();
   }
 };
};
