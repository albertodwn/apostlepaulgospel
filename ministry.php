<?php
declare(strict_types=1);
ini_set('display_errors','0');
umask(0077);
if(is_file(__DIR__.'/push.php')){
 define('APG_PUSH',true);require_once __DIR__.'/push.php';
 if($_SERVER['REQUEST_METHOD']==='POST'||isset($_GET['centre']))pushLater();
}

date_default_timezone_set('Africa/Lagos');
$nonce=bin2hex(random_bytes(16));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; frame-src https://www.youtube-nocookie.com; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$dir=dirname(__DIR__).'/.apg-content';
function e($x){return htmlspecialchars((string)$x,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function q($sql,...$params){global $db;$st=$db->prepare($sql);$st->execute($params);return $st;}
try{
 $db=new PDO('sqlite:'.$dir.'/community.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->exec("PRAGMA busy_timeout=4000;
 CREATE TABLE IF NOT EXISTS calendar_items(id INTEGER PRIMARY KEY,kind TEXT,title TEXT,details TEXT,start INTEGER,finish INTEGER,video TEXT,visible INTEGER,changed INTEGER);
 CREATE TABLE IF NOT EXISTS activity(day TEXT,metric TEXT,n INTEGER,PRIMARY KEY(day,metric));");
}catch(Throwable $ex){http_response_code(503);exit('The schedule is temporarily unavailable.');}
$metrics=['home'=>'App loads','schedule'=>'Ministry page views','music'=>'Music plays','video'=>'Video starts or clicks','pdf'=>'Book download clicks','broadcast'=>'YouTube player opens','share'=>'Share actions'];
function countEvent($key){
 global $metrics,$dir;
 if(!is_string($key)||($_SERVER['HTTP_DNT']??'')==='1'||($_SERVER['HTTP_SEC_GPC']??'')==='1')return;
 $keys=[];
 if(isset($metrics[$key])||$key==='teaching')$keys[]=$key;
 elseif($key==='visit'&&($_POST['opt']??'')==='yes'){
  $keys[]='daily';
  if(($_POST['month']??'')==='1')$keys[]='monthly';
  if(($_POST['return']??'')==='1')$keys[]='returning';
 }elseif($key==='chapter'&&($_POST['opt']??'')==='yes'){
  $limits=[50,40,27,36,34,24,21,4,31,24,22,25,29,36,10,13,10,42,150,31,12,8,66,52,5,48,12,14,3,9,1,4,7,3,3,3,2,14,4,28,16,24,21,28,16,16,13,6,6,4,4,5,3,6,4,3,1,13,5,5,3,5,1,1,1,22];
  $ref=$_POST['ref']??'';
  if(!is_string($ref)||!preg_match('/^(0|[1-9][0-9]?)-([1-9][0-9]{0,2})$/D',$ref,$m)||(int)$m[2]>($limits[$m[1]]??0))return;
  $keys[]='chapter';$keys[]='chapter:'.$ref;
 }else return;
 $types=['music'=>'Music','video'=>'Videos','teaching'=>'Teachings'];
 $id=$_POST['item']??'';
 if(isset($types[$key])&&is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)){
  $row=json_decode((string)@file_get_contents("$dir/$id.json"),true);
  if(($row['id']??null)!==$id||empty($row['live'])||($row['date']??PHP_INT_MAX)>time()||($row['type']??null)!==$types[$key])return;
  $keys[]=$key.':'.$id;
 }elseif($key==='teaching')return;
 $values=[];$args=[];
 foreach($keys as $metric){$values[]='(?,?,1)';$args[]=date('Y-m-d');$args[]=$metric;}
 try{q('INSERT INTO activity(day,metric,n) VALUES '.implode(',',$values).' ON CONFLICT(day,metric) DO UPDATE SET n=n+1',...$args);}catch(Throwable $e){}
}
if(isset($_GET['metric'])){
 if($_SERVER['REQUEST_METHOD']==='POST'&&($_SERVER['HTTP_X_APG']??'')==='1')countEvent($_GET['metric']);
 http_response_code(204);exit;
}
if(isset($_GET['summary'])){
 header('Content-Type: application/json');
 exit(json_encode(q("SELECT id,kind,title,start,finish FROM calendar_items WHERE visible=1 AND finish>? AND (kind<>'Announcement' OR start<=?) ORDER BY CASE WHEN start<=? AND kind='Broadcast' THEN 0 WHEN kind='Announcement' THEN 1 ELSE 2 END,start LIMIT 3",time(),time(),time())->fetchAll()));
}
function yt($url){
 $p=parse_url($url);
 if(($p['scheme']??'')!=='https')return '';
 $host=strtolower($p['host']??'');$path=trim($p['path']??'','/');$id='';
 if($host==='youtu.be')$id=$path;
 if(in_array($host,['www.youtube.com','youtube.com','m.youtube.com'],true)){
  if($path==='watch'){parse_str($p['query']??'',$args);$id=$args['v']??'';}
  elseif(preg_match('~^(?:live|embed)/([^/]+)$~D',$path,$m))$id=$m[1];
 }
 return is_string($id)&&preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)?$id:'';
}
function dt($input){
 $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$input);
 return $d&&$d->format('Y-m-d\TH:i')===$input?$d->getTimestamp():0;
}
$manage=isset($_GET['manage']);
if($manage){
 ini_set('session.use_strict_mode','1');session_name('APGEditor');
 session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict']);
 define('APG_TEAM',true);require_once __DIR__.'/team.php';
if(!in_array(teamCurrent()['role']??'',['Owner','Editor'],true)){header('Location: panel.php');exit;}
 $token=$_SESSION['csrf']??=bin2hex(random_bytes(24));
 $hidden='<input type="hidden" name="csrf" value="'.$token.'">';
 function done($message){
  $_SESSION['schedule_notice']=$message;header('Location: ministry.php?manage=1',true,303);exit;
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($token,$_POST['csrf']??'')){http_response_code(403);exit('Refresh and try again.');}
  $id=(int)($_POST['id']??0);
  if(($_POST['action']??'')==='hide'){q('UPDATE calendar_items SET visible=0 WHERE id=?',$id);teamLog('Removed from schedule',(string)$id);done('Removed from the public schedule.');}
  $kind=$_POST['kind']??'';$title=trim($_POST['title']??'');$details=trim($_POST['details']??'');
  $start=dt($_POST['start']??'');$end=dt($_POST['finish']??'');
  $video=$kind==='Broadcast'?yt(trim($_POST['video']??'')):'';
  if(!in_array($kind,['Event','Broadcast','Announcement'],true)||!$title||strlen($title)>400||strlen($details)>8000||!preg_match('//u',$title.$details))done('Check the title and description.');
  if(!$start||$end<=$start)done('Enter an end time later than the start.');
  if($kind==='Broadcast'&&!$video)done('Use a YouTube watch, live or shortened video link.');
  $visible=(int)(($_POST['action']??'')==='publish');
  $args=[$kind,$title,$details,$start,$end,$video,$visible,time()];
  if($id){$args[]=$id;q('UPDATE calendar_items SET kind=?,title=?,details=?,start=?,finish=?,video=?,visible=?,changed=? WHERE id=?',...$args);}
  else q('INSERT INTO calendar_items(kind,title,details,start,finish,video,visible,changed) VALUES(?,?,?,?,?,?,?,?)',...$args);
  teamLog($visible?'Published schedule item':'Saved schedule draft',$title);done($visible?'Published. Announcements appear during the time window you set.':'Private draft saved.');
 }
}
$now=time();
$rows=$manage?q('SELECT * FROM calendar_items ORDER BY changed DESC')->fetchAll():q("SELECT * FROM calendar_items WHERE visible=1 AND (kind<>'Announcement' OR (start<=? AND finish>?)) AND (finish>? OR kind='Broadcast') ORDER BY CASE WHEN kind='Announcement' THEN 0 WHEN start<=? AND finish>? THEN 1 WHEN start>? THEN 2 ELSE 3 END,CASE WHEN finish>? THEN start ELSE -start END",$now,$now,$now,$now,$now,$now,$now)->fetchAll();
function icalText($s){return str_replace(["\\","\r","\n",",",";"],["\\\\","","\\n","\\,","\\;"],$s);}
function icalLine($line){
 while(strlen($line)>72){$n=72;while((ord($line[$n])&192)===128)$n--;echo substr($line,0,$n)."\r\n ";$line=substr($line,$n);}
 echo $line."\r\n";
}
if(!$manage&&isset($_GET['calendar'])){
 $item=null;
 foreach($rows as $entry)if($entry['id']===(int)$_GET['calendar']&&$entry['kind']!=='Announcement')$item=$entry;
 if(!$item){http_response_code(404);exit;}
 $url='https://apostlepaulgospel.online/ministry.php#event-'.$item['id'];
 header('Content-Type: text/calendar; charset=UTF-8');header('Content-Disposition: attachment; filename="APG-event.ics"');
 foreach(['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//APG//Events//EN','BEGIN:VEVENT','UID:event-'.$item['id'].'@apostlepaulgospel.online','DTSTAMP:'.gmdate('Ymd\THis\Z',$item['changed']),'DTSTART:'.gmdate('Ymd\THis\Z',$item['start']),'DTEND:'.gmdate('Ymd\THis\Z',$item['finish']),'SUMMARY:'.icalText($item['title']),'DESCRIPTION:'.icalText($item['details']."\n".$url),'URL:'.$url,'BEGIN:VALARM','ACTION:DISPLAY','TRIGGER:-PT15M','DESCRIPTION:Ministry event starts in 15 minutes','END:VALARM','END:VEVENT','END:VCALENDAR'] as $line)icalLine($line);
 exit;
}
if(!$manage)countEvent('schedule');
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ministry · Apostle Paul Gospel</title>
<style>
*{box-sizing:border-box}body{max-width:900px;margin:auto;padding:20px 16px 70px;color:#112340;background:#faf7ef;font:16px/1.55 system-ui;overflow-wrap:anywhere}
a,summary{color:#775018;cursor:pointer}nav,.row{display:flex;flex-wrap:wrap;align-items:center;gap:14px}nav{justify-content:space-between}
h1,h2{font:normal 30px/1.16 Georgia;margin:12px 0}h1{font-size:clamp(32px,6vw,54px)}
header,section,aside{background:white;border-radius:20px;padding:clamp(18px,4vw,32px);margin:18px 0;border:1px solid #ddd5c4}
header,aside{background:#112340;color:white}header small{color:#f1c57f}small{font-weight:600;color:#805620}
section:target{outline:3px solid #d9a14d}label{display:block;margin-top:14px}
input,textarea,select,button,.action{font:inherit;padding:11px 14px;border-radius:12px;border:1px solid #cfbfa5;max-width:100%;min-width:0}
input,textarea,select{display:block;width:100%;margin:4px 0 16px}
button,.action{background:#112340;color:white;cursor:pointer;text-decoration:none;font-weight:600}
.alt{background:#faf7ef;color:#112340}iframe{width:100%;aspect-ratio:16/9;border:0;border-radius:14px}
p{white-space:pre-wrap}.clock{font-weight:600;color:#805620}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(126px,1fr));gap:8px;margin:14px 0}
.stats div{padding:14px;background:#faf7ef;border-radius:12px;font-size:14px}.stats b{display:block;font:30px Georgia}
.room{border-top:1px solid #d9d1be;padding-top:16px;margin-top:20px}
.room summary{font:bold 22px Georgia}.room p{margin:8px 0}
.messages{max-height:22rem;overflow:auto}.messages article{border-left:3px solid #e5bd75;padding:8px 14px;background:#faf7ef;margin:12px 0;border-radius:0 12px 12px 0}
.room textarea{resize:vertical}.room [role=status]{color:#75501f;font-weight:600}
.clock{font-variant-numeric:tabular-nums}

#hub{margin:24px 0 12px}
#hub .row{gap:8px}
#hub button{font-size:14px;padding:10px 14px;border-radius:30px}
#hub button[aria-pressed=false]{color:inherit;background:transparent}
#hub button[aria-pressed=true]{background:#f1c57f;color:#112340;border-color:transparent}
#hub input{background:transparent;color:inherit}
#hub input::placeholder{color:inherit;opacity:.75}
#hub a{font-weight:600}
[data-start]{scroll-margin-top:14px}
[data-phase=now]{border:2px solid #c18b3c}
[data-phase=now] .clock:before{content:'●';color:#c03a30;margin-right:7px}
.clock{width:fit-content;background:#fff2d7;color:#71420d;padding:7px 13px;border-radius:12px;margin:12px 0}
.local{font-size:14px}
[data-start] iframe{display:block;background:#101c32;margin:16px 0}
[hidden]{display:none!important}
.dark{background:#0b1629;color:#fff7eb;color-scheme:dark}
.dark section,.dark header,.dark .messages article{background:#152441;border-color:#364865}
.dark a,.dark small,.dark summary,.dark .room [role=status]{color:#f1c57f}
.dark button,.dark .action,.dark .clock{background:#f1c57f;color:#112340}
.dark .alt{background:transparent;color:#fff7eb}
.dark [data-phase=now]{border-color:#f1c57f}
@media(max-width:480px){#hub button{padding:10px 12px}.row{gap:10px}header,section{padding:18px}}
</style>
<?php if(!$manage):?><script defer nonce="<?=$nonce?>" src="explore.js"></script><?php endif?>
<nav><a href="./">← Apostle Paul Gospel</a><a href="<?=$manage?'panel.php':'community.php?social=feed'?>"><?=$manage?'Publishing panel':'Community'?></a></nav>
<header><small>APOSTLE PAUL GOSPEL</small><h1><?=$manage?'Ministry dashboard':'Events & broadcasts'?></h1><?=$manage?'Schedule in Lagos time (WAT, UTC+1).':'Gather for worship, prayer and teaching.'?></header>
<?php if($manage):
 if(isset($_SESSION['schedule_notice'])){echo '<aside role="status">'.e($_SESSION['schedule_notice']).'</aside>';unset($_SESSION['schedule_notice']);}
 $edit=q('SELECT * FROM calendar_items WHERE id=?',(int)($_GET['edit']??0))->fetch()?:[];
 $stats=q('SELECT metric,sum(n) FROM activity WHERE day>=? GROUP BY metric',date('Y-m-d',strtotime('-6 days')))->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<section><h2>Last seven days</h2><div class="stats"><?php foreach($metrics as $key=>$name):?><div><b><?=e($stats[$key]??0)?></b><?=e($name)?></div><?php endforeach?></div><small>Aggregate actions in Lagos time, including repeats. These counts do not identify individual visitors.</small></section>
<section id="editor"><h2><?=$edit?'Edit item':'New schedule item'?></h2>
<form method="post"><?=$hidden?><input type="hidden" name="id" value="<?=$edit['id']??0?>">
<label>Type<select name="kind" id="kind"><?php foreach(['Event','Broadcast','Announcement'] as $type):?><option <?=($edit['kind']??'')===$type?'selected':''?>><?=$type?></option><?php endforeach?></select></label>
<label>Title<input name="title" maxlength="100" value="<?=e($edit['title']??'')?>" required></label>
<label>Details or venue<textarea name="details" rows="4" maxlength="2000"><?=e($edit['details']??'')?></textarea></label>
<label>Starts · Lagos time<input name="start" type="datetime-local" value="<?=date('Y-m-d\TH:i',$edit['start']??$now)?>" required></label>
<label>Ends · Lagos time<input name="finish" type="datetime-local" value="<?=date('Y-m-d\TH:i',$edit['finish']??($now+3600))?>" required></label>
<label id="link">YouTube broadcast URL<input name="video" type="url" value="<?=empty($edit['video'])?'':'https://youtu.be/'.e($edit['video'])?>"></label>
<p>Events appear immediately when published. Use a YouTube Live link and start the stream on YouTube. Members can submit messages during the scheduled broadcast. Approved messages stay with the replay.</p>
<p><a href="community.php?review=1#comments" target="_blank" rel="noopener">Review messages ↗</a> · Owner or moderator access required. Announcements appear only during their scheduled window.</p>
<div class="row"><button class="alt" name="action" value="draft">Save privately</button><button name="action" value="publish">Publish</button><?php if($edit):?><a href="?manage=1">Cancel</a><?php endif?></div></form></section>
<a href="ministry.php">View public schedule ↗</a>
<?php else:?>
<script nonce="<?=$nonce?>">try{document.body.classList.toggle('dark',localStorage.apgDark==='true')}catch{}</script>
<div id="hub">
<div class="row" role="group" aria-label="Browse ministry">
<button data-filter="all" aria-pressed="true">All</button>
<button data-filter="schedule" aria-pressed="false">Schedule</button>
<button data-filter="replays" aria-pressed="false">Replays</button>
</div>
<label for="findEvent" hidden>Search events and replays</label>
<input id="findEvent" type="search" placeholder="Search events and replays" maxlength="120">
<a href="notifications.html#device">Manage device alerts →</a>
<p id="results" role="status"></p>
</div>
<section id="emptyView" hidden><h2></h2><p></p><a href="./#videos">Browse videos →</a></section>
<div class="row"><a href="community.php?social=feed&amp;kind=Prayer%20request">Prayer requests</a><a href="community.php?social=feed&amp;kind=Testimony">Testimonies</a><a href="./#reminders">Daily reminders</a></div>
<?php endif?>
<?php if($manage&&!$rows):?><section><h2>No events scheduled yet</h2><p>Upcoming broadcasts and announcements will appear here.</p><a href="./#teachings">Explore teachings →</a></section><?php endif?>
<?php foreach($rows as $row):$id=$row['id'];$announcement=$row['kind']==='Announcement';?>
<section id="event-<?=$id?>" data-start="<?=$row['start']?>" data-end="<?=$row['finish']?>" data-type="<?=$row['kind']?>">
<small><?=e($row['kind'])?><?=$manage?($row['visible']?' · Published':' · Private'):''?></small>
<h2><?=e($row['title'])?></h2>
<?php if(!$announcement||$manage):?><div><?=date('D j M Y, g:i a',$row['start'])?> – <?=date('j M g:i a',$row['finish'])?> WAT</div><div class="local"></div><p class="clock"></p><?php endif?>
<p class="description"><?=e($row['details'])?></p>
<?php if($manage):?><div class="row"><a href="?manage=1&amp;edit=<?=$id?>#editor">Edit</a>
<?php if($row['visible']):?><form method="post"><?=$hidden?><input type="hidden" name="id" value="<?=$id?>"><button name="action" value="hide" class="alt">Unpublish</button></form><?php endif?></div>
<?php else:?>
<div class="row">
<?php if($row['video']):?><button data-video="<?=e($row['video'])?>">Open player</button><a href="https://youtu.be/<?=e($row['video'])?>" rel="noopener" target="_blank">YouTube ↗</a><?php endif?>
<?php if(!$announcement&&$row['finish']>$now):?><a href="?calendar=<?=$id?>">Calendar reminder · 15 min</a><?php endif?>
<button class="alt share">Share</button></div>
<?php if($row['kind']==='Broadcast'):?>
<details class="room" data-room="<?=$id?>" data-source="<?=e($row['video'])?>">
<summary>Broadcast discussion</summary>
<p class="notice">Loading discussion…</p>
<a class="join" href="community.php" target="_blank" rel="noopener" hidden>Sign in to Community ↗</a>
<form hidden><label>Message for the congregation<textarea required maxlength="600" rows="2" placeholder="Share a reflection or prayer…"></textarea></label>
<button>Submit for review</button></form>
<p role="status"></p>
<div class="messages" tabindex="0" aria-label="Latest approved messages"></div>
</details>
<?php endif?>
<?php endif?></section>
<?php endforeach?>
<script nonce="<?=$nonce?>">
const kind=document.querySelector('#kind');
if(kind){
 const link=document.querySelector('#link');
 kind.onchange=()=>{link.hidden=kind.value!=='Broadcast';link.querySelector('input').disabled=link.hidden;link.querySelector('input').required=!link.hidden};
 kind.onchange();
}
function metric(key){fetch('?metric='+key,{method:'POST',headers:{'X-APG':'1'},keepalive:true}).catch(()=>{})}
function closePlayer(section){
 section.querySelector('iframe')?.remove();
 const b=section.querySelector('[data-video]');
 if(b)b.setAttribute('aria-expanded','false');
}
const sections=document.querySelectorAll('[data-start]');
for(const section of sections){
 const local=section.querySelector('.local');
 if(local&&!kind)local.textContent='Your time · '+new Date(section.dataset.start*1000).toLocaleString();
 const btn=section.querySelector('[data-video]');
 if(btn)btn.setAttribute('aria-expanded','false');
 if(btn)btn.onclick=()=>{
 if(section.querySelector('iframe')){closePlayer(section);tick();return}
 for(const other of sections)if(other!==section)closePlayer(other);
 const frame=document.createElement('iframe');
 frame.title=section.querySelector('h2').textContent;frame.allowFullscreen=true;frame.allow='autoplay; encrypted-media; picture-in-picture';
 frame.src='https://www.youtube-nocookie.com/embed/'+btn.dataset.video+'?autoplay=1&playsinline=1';
 section.querySelector('.row').before(frame);btn.setAttribute('aria-expanded','true');tick();metric('broadcast');
 };
 const share=section.querySelector('.share');
 if(share)share.onclick=async()=>{
 const url=location.origin+location.pathname+'#'+section.id;
 try{if(navigator.share)await navigator.share({title:section.querySelector('h2').textContent,url});else{await navigator.clipboard.writeText(url);share.textContent='Copied ✓'}metric('share')}
 catch(err){if(err.name!=='AbortError')prompt('Copy link',url)}
 };
}
for(const room of document.querySelectorAll('.room')){
 const endpoint='community.php?broadcast='+room.dataset.room+'&video='+encodeURIComponent(room.dataset.source);
 const form=room.querySelector('form'),field=form.querySelector('textarea'),send=form.querySelector('button');
 const notice=room.querySelector('.notice'),status=room.querySelector('[role=status]'),list=room.querySelector('.messages'),join=room.querySelector('.join');
 let state,loading=false,timer,previous='';
 function schedule(){
  clearTimeout(timer);
  if(room.open&&!document.hidden)timer=setTimeout(()=>refresh(),state?.state==='closed'?60000:10000);
 }
 async function refresh(post=false){
  if(loading||!room.open)return;
  loading=true;send.disabled=true;
  const options={cache:'no-store',signal:AbortSignal.timeout(15000)};
  if(post){
   options.method='POST';options.body=new URLSearchParams({account:state.account,csrf:state.csrf,body:field.value});
   field.readOnly=true;status.textContent='Sending…';
  }
  try{
   const res=await fetch(endpoint,options),data=await res.json();
   if(!res.ok){
    if(res.status===404){list.replaceChildren();previous='';notice.textContent=data.error;form.hidden=join.hidden=true}
    if(res.status===403||res.status===409)form.hidden=true;
    status.textContent=data.error;return
   }
   if(post){field.value='';status.textContent='Submitted. Your message will appear after approval.'}
   state=data;
   const open=data.state==='open';
   form.hidden=!open||!data.account;join.hidden=!open||!!data.account;
   notice.textContent=data.state==='waiting'?'Discussion opens at the scheduled start.':open?'Approved messages are public. Newest first · Updates every 10 seconds.':'Discussion has closed. Approved messages remain here with the replay.';
   const signature=JSON.stringify(data.messages);
   if(signature!==previous){
    previous=signature;list.replaceChildren();
    if(!data.messages.length)list.textContent='No approved messages yet.';
    for(const m of data.messages){
     const article=document.createElement('article'),label=document.createElement('small'),p=document.createElement('p');
     label.textContent='@'+m.handle+' · '+new Date(m.stamp*1000).toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'});
     p.textContent=m.body;article.append(label,p);list.append(article)
    }
   }
  }catch{
   if(post)status.textContent='Could not confirm submission. Check before sending again.';
   else notice.textContent='Discussion unavailable. Reconnecting…';
  }finally{loading=false;send.disabled=false;field.readOnly=false;schedule()}
 }
 form.onsubmit=e=>{e.preventDefault();refresh(true)};
 room.ontoggle=()=>{clearTimeout(timer);if(room.open)refresh()};
 document.addEventListener('visibilitychange',()=>{if(!document.hidden&&room.open)refresh();else clearTimeout(timer)});
}
const hub=document.querySelector('#hub'),search=document.querySelector('#findEvent');
let filter='all';
const records=Array.from(sections,section=>({
 section,start:Number(section.dataset.start),end:Number(section.dataset.end),type:section.dataset.type,
 text:[section.querySelector('h2'),section.querySelector('.description')].map(x=>x.textContent).join(' ').toLowerCase()
}));
function duration(seconds){
 const d=Math.floor(seconds/86400);
 return (d?d+'d ':'')+[Math.floor(seconds/3600)%24,Math.floor(seconds/60)%60,seconds%60].map(v=>String(v).padStart(2,'0')).join(':');
}
function tick(){
 const now=Math.floor(Date.now()/1000),term=search?.value.trim().toLowerCase()||'';
 let shown=0;
 for(const {section,start,end,type,text} of records){
   const left=start-now,ended=end<=now,replay=ended&&type==='Broadcast';
   const phase=ended?'past':left>0?'upcoming':'now';
   const visible=kind||((!ended||replay)&&(filter==='all'||(filter==='replays'?replay:!ended))&&text.includes(term));
   if(!visible&&filter==='schedule'&&replay&&section.dataset.phase==='now'&&(section.querySelector('iframe')||section.querySelector('.room[open]'))){
     choose('all');return;
   }
   if(!visible){
     if(!section.hidden)section.hidden=true;
     if(section.querySelector('iframe'))closePlayer(section);
     const room=section.querySelector('.room');if(room?.open)room.open=false;
     continue;
   }
   shown++;if(section.hidden)section.hidden=false;
   if(section.dataset.phase!==phase)section.dataset.phase=phase;
   const clock=section.querySelector('.clock');
   if(clock){
     const label=ended?(replay?'Replay · Broadcast ended':'Ended'):left<=0?(type==='Broadcast'?'Scheduled now · Check YouTube for live status':'Happening now'):(left<=900?'Starting soon · ':'Starts in ')+duration(left);
     if(clock.textContent!==label)clock.textContent=label;
   }
   const calendar=section.querySelector('a[href^="?calendar="]');
   if(calendar)calendar.hidden=left<=0;
   const play=section.querySelector('[data-video]');
   if(play){
     const label=section.querySelector('iframe')?'Close player':ended?'Open replay':left>0?'Open waiting room':'Watch broadcast';
     if(play.textContent!==label)play.textContent=label;
   }
 }
 if(!hub)return;
 const empty=document.querySelector('#emptyView'),results=document.querySelector('#results');
 const summary=shown?shown+(shown===1?' result':' results'):'';
 if(summary!==results.textContent)results.textContent=summary;
 empty.hidden=shown>0;
 if(!shown){
   const reason=term?"search":filter;
   if(empty.dataset.reason===reason)return;
   empty.dataset.reason=reason;
   empty.querySelector('h2').textContent=term?'No matches':filter==='replays'?'No replays yet':'No events scheduled yet';
   empty.querySelector('p').textContent=term?'Try another search or choose All.':filter==='replays'?'Past broadcasts will appear here when their scheduled time ends.':'Turn on device alerts to hear about upcoming broadcasts.';
 }
}
function choose(value){
 filter=value;
 for(const button of hub.querySelectorAll('[data-filter]'))button.setAttribute('aria-pressed',String(button.dataset.filter===filter));
 tick();
}
if(hub){
 for(const button of hub.querySelectorAll('[data-filter]'))button.onclick=()=>choose(button.dataset.filter);
 search.oninput=tick;
 function followLink(){
  if(location.hash==='#replays'){search.value='';choose('replays');return}
  if(!/^#event-\d+$/.test(location.hash))return;
  search.value='';choose('all');document.getElementById(location.hash.slice(1))?.scrollIntoView();
 }
 window.addEventListener('hashchange',followLink);followLink();
}
document.addEventListener('visibilitychange',()=>{if(!document.hidden)tick()});
tick();setInterval(tick,1000);
</script></html>
