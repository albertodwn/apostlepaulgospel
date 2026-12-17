(()=>{
 const css=document.createElement('style');
 css.textContent=`
 #lyricsSheet{background:linear-gradient(155deg,#253b60,#0d192e 70%);color:#fff8eb;border:0;border-radius:22px;max-width:min(94vw,680px);width:100%;padding:20px;max-height:94dvh;overflow:auto;box-shadow:0 20px 80px #0006}
 #lyricsSheet::backdrop{background:#050e20c9}
 body:has(#lyricsSheet[open]){overflow:hidden}
 #lyricsSheet .lyricBar{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
 #lyricsSheet strong{font:24px Georgia;display:block;overflow-wrap:anywhere;margin:12px 0}
 #lyricsSheet button,#openLyrics{border:1px solid #d6ae70;color:#142340;background:#f2ca88;font:600 15px system-ui;border-radius:28px;padding:11px 16px;cursor:pointer}
 #openLyrics{display:block;margin:12px auto}
 #lyricsSheet button[aria-pressed=false]{background:transparent;color:#fff}
 #lyricsSheet small{font:14px/1.4 system-ui;letter-spacing:normal;color:#f4d599}
 #lyricsSheet .words{height:48vh;height:48dvh;overflow:auto;overscroll-behavior:contain;margin:12px 0;scrollbar-width:thin;border-block:1px solid #ffffff30;white-space:pre-wrap;text-align:center;padding:18px 0;font:20px/1.65 Georgia;overflow-wrap:anywhere}
 #lyricsSheet .words button{display:block;text-align:center;border:none;border-radius:12px;width:100%;font:inherit;color:#e2e6f0;background:transparent;white-space:pre-wrap;padding:10px}
 #lyricsSheet .words button[aria-current=true]{color:#ffdb95;background:#efc5831c;font-weight:bold}
 #lyricsSheet.large .words{font:600 clamp(24px,5vw,36px)/1.45 system-ui}
 #lyricsSheet [hidden]{display:none!important}
 @media(max-width:480px){#lyricsSheet{padding:14px}#lyricsSheet button{font-size:14px;padding:10px 12px}}
 `;
 document.head.append(css);
 function el(parent,tag,text='',className=''){
  const e=document.createElement(tag);e.textContent=text;e.className=className;parent.append(e);return e
 }
 const dialog=el(document.body,'dialog');dialog.id='lyricsSheet';dialog.setAttribute('aria-labelledby','lyricTitle');
 const bar=el(dialog,'div','','lyricBar'),size=el(bar,'button','Sing along'),close=el(bar,'button','Close ×');
 const title=el(dialog,'strong');title.id='lyricTitle';
 const hint=el(dialog,'small');hint.role='status';
 const words=el(dialog,'div','','words');words.tabIndex=0;words.setAttribute('aria-label','Song lyrics');
 const bottom=el(dialog,'div','','lyricBar'),play=el(bottom,'button','Play'),follow=el(bottom,'button','Auto-scroll');
 const open=document.createElement('button');open.id='openLyrics';open.type='button';open.textContent='Lyrics · Sing along';
 let audio,track,lines=[],active=-1,auto=true,request;
 close.onclick=()=>dialog.close();
 size.setAttribute('aria-pressed','false');
 size.onclick=()=>{size.setAttribute('aria-pressed',String(dialog.classList.toggle('large')));center()};
 function center(){
  if(!auto||active<0)return;
  const node=lines[active].node;
  words.scrollTop+=node.getBoundingClientRect().top-words.getBoundingClientRect().top+(node.offsetHeight-words.clientHeight)/2
 }
 function setFollow(value){auto=value;follow.setAttribute('aria-pressed',String(auto));follow.textContent=auto?'Auto-scroll on':'Auto-scroll off';if(auto)center()}
 follow.onclick=()=>setFollow(!auto);
 for(const ev of ['wheel','touchmove'])words.addEventListener(ev,()=>setFollow(false),{passive:true});
 function update(){
  if(!dialog.open)return;
  play.textContent=audio.paused?'Play':'Pause';
  let next=-1;
  while(next+1<lines.length&&lines[next+1].at<=audio.currentTime)next++;
  if(next===active)return;
  lines[active]?.node.removeAttribute('aria-current');active=next;
  lines[active]?.node.setAttribute('aria-current','true');center()
 }
 function resume(){audio.play().catch(()=>hint.textContent='Could not play this track. Try again.')}
 play.onclick=()=>audio.paused?resume():audio.pause();
 async function show(){
  request?.abort();const controller=request=new AbortController();
  title.textContent=track.title;words.replaceChildren();words.scrollTop=0;lines=[];active=-1;
  follow.hidden=true;setFollow(true);hint.textContent='Loading lyrics…';update();
  try{
   const r=await fetch('panel.php?lyrics='+encodeURIComponent(track.id),{cache:'no-store',signal:controller.signal});
   if(!r.ok)throw Error();
   const text=await r.json();if(controller.signal.aborted)return;
   const parsed=text.split('\n').map(l=>l.trim()).filter(Boolean).map(l=>l.match(/^\[(\d+):(\d\d(?:\.\d+)?)\]\s*(.+)$/));
   if(!parsed.length||parsed.some(l=>!l)){
    words.textContent=text;hint.textContent='Plain lyrics · Scroll at your own pace.';return
   }
   hint.textContent='Tap a line to jump to it.';follow.hidden=false;
   for(const [,minutes,seconds,line] of parsed){
    const at=Number(minutes)*60+Number(seconds),node=el(words,'button',line);
    lines.push({at,node});
    node.onclick=()=>{audio.currentTime=at;setFollow(true);update();resume()}
   }
   update()
  }catch{if(!controller.signal.aborted)hint.textContent='Lyrics unavailable. Close and reopen to try again.'}
 }
 open.onclick=()=>{dialog.showModal();show()};
 dialog.onclose=()=>{if(!dialog.open)request?.abort()};
 window.apgLyrics=(player,song,anchor)=>{
  if(!audio){
   audio=player;
   for(const ev of ['timeupdate','seeked','play','pause','ended'])audio.addEventListener(ev,update)
  }
  if(!song?.hasLyrics){
   request?.abort();if(dialog.open)dialog.close();open.remove();track=null;return
  }
  anchor.after(open);
  if(track?.id===song.id)return;
  track=song;if(dialog.open)show()
 };
})();
