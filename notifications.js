(()=>{
 const $=s=>document.querySelector(s),bell=$('#bell'),list=$('#list'),key='apgReadAlerts1';
 if(!bell&&!list)return;
 if(list)try{document.body.classList.toggle('dark',localStorage.apgDark==='true')}catch{}
 let data,filter='All',busy=false,previous='',local={};
 const add=(parent,tag,text)=>{const node=document.createElement(tag);node.textContent=text;parent.append(node);return node};
 const date=stamp=>new Date(stamp*1000).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'short'});
 function draw(){
  const unread=data.items.filter(i=>!i.read).length+data.extra;
  const count=unread+data.messages;
  if(bell){
   $('#badge').hidden=!count;$('#badge').textContent=count>99?'99+':String(count);
   bell.setAttribute('aria-label','Notifications · '+count+' unread');return;
  }
  $('#total').textContent=unread?unread+' unread alert'+(unread===1?'':'s'):'All alerts read';
  $('#mark').disabled=!unread;
  $('#messages').hidden=!data.messages;
  $('#messages').textContent='Open messages · '+data.messages+' unread';
  $('#account').textContent=data.account?'Read status is saved to your account. Messages stay unread until you open the conversation.':'Guest alerts are saved in this browser. Sign in to Community for personal alerts.';
  list.replaceChildren();
  const rows=data.items.filter(i=>filter==='All'||(filter==='Unread'?!i.read:filter===i.group));
  const blank=$('#blank');
  if(blank){
   blank.hidden=!!rows.length;
   const guest=filter==='Community'&&!data.account;
   blank.querySelector('strong').textContent=guest?'Join the conversation':filter==='Unread'?'You’re all caught up':filter==='Schedule'?'No upcoming events':'No new updates yet';
   blank.querySelector('p').textContent=guest?'Sign in to see replies and personal alerts.':filter==='All'?'New publications and ministry events will appear here.':'Check back soon or explore another section.';
   const a=blank.querySelector('a');a.href=guest?'community.php':filter==='Schedule'?'ministry.php':'journey.html';a.textContent=guest?'Sign in':filter==='Schedule'?'Events & live':'Read today’s devotional';
  }else if(!rows.length)add(list,'p','No updates in this view.');
  for(const item of rows){
   const card=add(list,'article',''),a=add(card,'a','');a.href=item.link;
   add(a,'small',(item.read?'':'● Unread · ')+item.kind);
   add(a,'strong',item.title);
   add(a,'small',item.start&&!item.kind.startsWith('Announcement')?'Starts '+date(item.start):date(item.stamp));
   const controls=add(card,'div','');controls.className='row';
   if(item.calendar)add(controls,'a','Add to calendar').href='ministry.php?calendar='+item.calendar;
   if(!item.read&&item.key)add(controls,'button','Mark read').onclick=()=>update([item.key]);
   if(!item.read&&item.key)a.addEventListener('click',()=>update([item.key]));
  }
  if(data.extra&&['All','Community','Unread'].includes(filter))add(list,'p',data.extra+' older community alerts are included in the unread total.');
 }
 async function update(keys=null,all=false){
  if(busy){
   if(keys&&list)$('#status').textContent='Refreshing alerts. Try again in a moment.';
   return;
  }
  busy=true;
  try{
   try{local=JSON.parse(localStorage.getItem(key)||'{}')||{}}catch{}
   let options={cache:'no-store',signal:AbortSignal.timeout(15000)};
   if(keys){
    if(data.account){
     options.method='POST';options.keepalive=true;
     options.body=new URLSearchParams({keys:keys.join(','),account:data.account,csrf:data.csrf,...(all?{notice:data.notice,reply:data.reply}:{})});
    }else{
     for(const id of keys)local[id]=Date.now();
     for(const id in local)if(local[id]<Date.now()-86400000*90)delete local[id];
     localStorage.setItem(key,JSON.stringify(local));
    }
   }
   const res=await fetch('community.php?centre=1'+(bell?'&badge=1':''),options);
   if(!res.ok)throw Error();
   const result=await res.json();
   if(!Array.isArray(result.items))throw Error();
   if(!result.account)for(const row of result.items)row.read=!!local[row.key];
   data=result;
   if(list)$('#status').textContent='';
   const state=JSON.stringify(data);
   if(state!==previous||keys){draw();previous=state}
  }catch{
   if(list){
    $('#status').textContent='Could not refresh. Check your connection or browser storage and reload.';
    if(!data)$('#total').textContent='Updates unavailable';
   }
  }finally{busy=false}
 }
 if(list){
  $('#mark').onclick=()=>update(data.items.filter(i=>!i.read&&i.key).map(i=>i.key),true);
  for(const btn of document.querySelectorAll('nav button'))btn.onclick=()=>{
   filter=btn.textContent;for(const b of document.querySelectorAll('nav button'))b.setAttribute('aria-pressed',b===btn);
   if(data)draw();
  };
 }
 window.addEventListener('pagehide',()=>{
  if(list&&data?.account){list.replaceChildren();$('#messages').hidden=true;$('#mark').disabled=true;$('#total').textContent='Checking for updates…';data=null;previous=''}
 });
 window.addEventListener('pageshow',e=>{if(e.persisted)update()});
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)update()});
 setInterval(()=>{if(!document.hidden)update()},60000);
 update();
})();
