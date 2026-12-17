<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$nonce=bin2hex(random_bytes(16));
header("Content-Security-Policy: script-src 'nonce-$nonce'; img-src 'self'; media-src 'self' blob:; connect-src 'self'; manifest-src 'self'; default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
umask(0077);
$dir=dirname(__DIR__).'/.apg-content';
ini_set('session.use_strict_mode','1');
session_name('APGEditor');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict']);
define('APG_TEAM',true);require_once __DIR__.'/team.php';
$mailPath=$dir.'/member-smtp.secret';
$reviewRole=isset($_GET['review'])?(teamCurrent()['role']??''):'';
$mod=in_array($reviewRole,['Owner','Moderator'],true);
$ownerReview=$reviewRole==='Owner';
$csrf=$_SESSION['communityToken']??=bin2hex(random_bytes(24));
$hidden='<input type="hidden" name="csrf" value="'.$csrf.'">';
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function fail($msg){http_response_code(503);exit($msg);}
try {
 $db=new PDO('sqlite:'.$dir.'/community.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->exec("PRAGMA busy_timeout=4000;
 ");
 $backupDir="$dir/backups";
 if(!is_dir($backupDir))@mkdir($backupDir,0700);
 function snapshot($path){
    global $db;
    $part=$path.'.'.bin2hex(random_bytes(8));
    try{
      $db->exec('VACUUM INTO '.$db->quote($part));
      $copy=new PDO('sqlite:'.$part);
      if($copy->query('PRAGMA quick_check')->fetchColumn()!=='ok')return false;
      unset($copy);
      return rename($part,$path);
    }catch(Throwable $e){return false;}
    finally{if(is_file($part))@unlink($part);}
 }
 $today="$backupDir/community-".gmdate('Y-m-d').".sqlite";
 if(!file_exists($today)&&$db->query("SELECT count(*) FROM sqlite_master WHERE name='members'")->fetchColumn()){
    $lock=@fopen("$backupDir/snapshot.lock","c");
    if($lock&&flock($lock,LOCK_EX|LOCK_NB)){
      if(!is_file($today)&&snapshot($today)){
        $copies=glob("$backupDir/community-????-??-??.sqlite")?:[];
        rsort($copies);
        foreach(array_slice($copies,7) as $stale)@unlink($stale);
      }
      flock($lock,LOCK_UN);
    }
    if($lock)fclose($lock);
 }
 $db->exec("
 CREATE TABLE IF NOT EXISTS safeguards(uid INTEGER PRIMARY KEY, version INTEGER DEFAULT 0, blocked INTEGER DEFAULT 0, recovery TEXT, email TEXT UNIQUE);
 CREATE TABLE IF NOT EXISTS codes(uid INTEGER,purpose TEXT,digest TEXT,address TEXT,expires INTEGER,PRIMARY KEY(uid,purpose));
 CREATE TABLE IF NOT EXISTS members(id INTEGER PRIMARY KEY,handle TEXT UNIQUE,hash TEXT,avatar TEXT DEFAULT '☀',seen INTEGER DEFAULT 0);
 CREATE TABLE IF NOT EXISTS marks(uid INTEGER,post TEXT,kind TEXT,created INTEGER,PRIMARY KEY(uid,post,kind));
 CREATE TABLE IF NOT EXISTS notes(id INTEGER PRIMARY KEY,uid INTEGER,post TEXT,parent INTEGER,body TEXT,status INTEGER DEFAULT 0,stamp INTEGER);
 CREATE INDEX IF NOT EXISTS by_post ON notes(post,status);
 CREATE TABLE IF NOT EXISTS attempts(tag TEXT,stamp INTEGER);");
}catch(Throwable $e){fail('Community is temporarily unavailable.');}
function queryDb($sql,...$args){global $db;$q=$db->prepare($sql);$q->execute($args);return $q;}
function one($sql,...$args){return queryDb($sql,...$args)->fetch();}
$uid=($_SESSION['memberExpiry']??0)>time()?(int)($_SESSION['memberId']??0):0;
$me=one('SELECT id,handle,avatar,seen FROM members WHERE id=?',$uid);
function guard($id){return one('SELECT * FROM safeguards WHERE uid=?',$id)?:['version'=>0,'blocked'=>0,'email'=>null,'recovery'=>null];}
$security=guard($uid);
if(!$me||$security['blocked']||(int)$security['version']!==(int)($_SESSION['memberVersion']??0)){
 $uid=0;$me=false;unset($_SESSION['memberId'],$_SESSION['memberVersion'],$_SESSION['memberExpiry'],$_SESSION['newCode']);
}else $_SESSION['memberExpiry']=time()+86400;
if(is_file(__DIR__.'/push.php')){
 define('APG_PUSH',true);require_once __DIR__.'/push.php';
 if($_SERVER['REQUEST_METHOD']==='POST'||isset($_GET['centre']))pushLater();
}
if(isset($_GET['push'])&&function_exists('pushApi'))pushApi($uid,(int)$security['version'],$csrf);
// Broadcast comments share the publication review queue, scoped to one scheduled video.
function roomKey($event){return 'broadcast-'.$event['id'].'-'.$event['video'];}
if(isset($_GET['broadcast'])){
 header('Content-Type: application/json; charset=utf-8');
 header('Cache-Control: private, no-store');
 function roomError($status,$message){http_response_code($status);exit(json_encode(['error'=>$message]));}
 if(!one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='calendar_items'"))roomError(404,'Broadcast unavailable.');
 $event=one("SELECT * FROM calendar_items WHERE id=? AND visible=1 AND kind='Broadcast' AND video=?",(int)$_GET['broadcast'],(string)($_GET['video']??''));
 if(!$event)roomError(404,'This broadcast has changed or is no longer public. Reload the schedule.');
 $key=roomKey($event);$now=time();
 $state=$now<$event['start']?'waiting':($now<$event['finish']?'open':'closed');
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!$uid||(int)($_POST['account']??0)!==$uid||!hash_equals($csrf,(string)($_POST['csrf']??'')))roomError(403,'Sign in again and refresh this page.');
  if($state!=='open')roomError(409,'Discussion is open only during the scheduled broadcast.');
  $body=trim((string)($_POST['body']??''));
  if($body===''||strlen($body)>2400||!preg_match('/^.{1,600}$/usD',$body))roomError(400,'Write a message of up to 600 characters.');
  $saved=queryDb('INSERT INTO notes(uid,post,parent,body,stamp) SELECT ?,?,0,?,? WHERE (SELECT count(*) FROM notes WHERE uid=? AND stamp>?)<20',$uid,$key,$body,$now,$uid,$now-3600);
  if(!$saved->rowCount())roomError(429,'You’ve reached the hourly comment limit. Please try again later.');
 }
 $messages=queryDb('SELECT n.id,n.body,n.stamp,m.handle FROM notes n JOIN members m ON m.id=n.uid WHERE n.post=? AND n.status=1 ORDER BY n.stamp DESC,n.id DESC LIMIT 50',$key)->fetchAll(PDO::FETCH_ASSOC);
 exit(json_encode(['state'=>$state,'account'=>$uid,'csrf'=>$uid?$csrf:null,'messages'=>$messages]));
}
if(isset($_GET['study'])){
 header('Content-Type: application/json');
 function studyError($status){http_response_code($status);exit('{}');}
 if(!$uid)studyError(401);
 $db->exec("CREATE TABLE IF NOT EXISTS bible_study(uid INTEGER PRIMARY KEY,rev INTEGER DEFAULT 0,items TEXT DEFAULT '{}')");
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($csrf,$_SERVER['HTTP_X_STUDY']??''))studyError(403);
  $raw=file_get_contents('php://input',false,null,0,1500001);
  if(strlen($raw)>1500000)studyError(413);
  $input=json_decode($raw,true);
  if(($input['uid']??null)!==$uid||!is_int($input['rev']??null)||!is_array($input['items']??null))studyError(400);
  foreach($input['items'] as $k=>$v){
   if(!preg_match('/^[A-Za-z0-9_]{1,30}-[1-9][0-9]{0,2}-[1-9][0-9]{0,2}$/D',(string)$k)||!is_array($v)||count($v)!==3||!is_bool($v['h']??null)||!is_bool($v['b']??null)||!is_string($v['note']??null)||strlen($v['note'])>20000)studyError(400);
  }
  queryDb('INSERT OR IGNORE INTO bible_study(uid) VALUES(?)',$uid);
  $write=queryDb('UPDATE bible_study SET items=?,rev=rev+1 WHERE uid=? AND rev=?',json_encode((object)$input['items'],JSON_UNESCAPED_UNICODE),$uid,$input['rev']);
  if(!$write->rowCount())studyError(409);
  exit(json_encode(['rev'=>$input['rev']+1]));
 }
 $row=one('SELECT rev,items FROM bible_study WHERE uid=?',$uid);
 exit(json_encode(['uid'=>$uid,'handle'=>$me['handle'],'csrf'=>$csrf,'rev'=>(int)($row['rev']??0),'items'=>json_decode($row['items']??'{}')]));
}
$posts=[];
if(!isset($_GET['social']))foreach(glob("$dir/*.json") as $file){
 if(basename($file)==="kjv-v1.json")continue;
 $row=json_decode(file_get_contents($file),true);
 if(!empty($row['live'])&&$row['date']<=time())$posts[$row['id']]=$row;
}
if($mod&&one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='calendar_items'")){
 foreach(queryDb("SELECT id,title,video FROM calendar_items WHERE visible=1 AND kind='Broadcast'") as $event){
  $rooms[roomKey($event)]=['title'=>'Broadcast · '.$event['title']];
 }
}
uasort($posts,fn($a,$b)=>$b['date']<=>$a['date']);
$id=(string)($_GET['post']??'');
$post=$posts[$id]??null;
$self='community.php'.($mod?'?review=1':($post?'?post='.$id:''));
function back($msg=''){global $self;$_SESSION['notice']=$msg;header('Location: '.$self,true,303);exit;}
function linkPost($key){return './#post-'.$key;}
define('APG_COMMUNITY',true);
require __DIR__.'/social.php';
if(isset($_GET['series'])||isset($_GET['dashboard'])){
 header('Content-Type: application/json; charset=utf-8');
 header('Cache-Control: private, no-store');
 $episodes=[];$completed=[];
 foreach($posts as $key=>$item){
  if(empty($item['series'])||$item['type']!=='Teachings')continue;
  $s=$item['series'];
  $ep=['id'=>$key,'title'=>$item['title'],'name'=>$s['name'],'number'=>$s['number']];
  if(isset($_GET['series'])){
   $ep['body']=$item['body'];$ep['video']=$s['video'];
   foreach(['audio'=>'Music','pdf'=>'Books'] as $kind=>$type){
    $ref=$s[$kind]??'';
    if(($posts[$ref]['type']??null)===$type)$ep[$kind]=$ref;
   }
  }
  $episodes[$key]=$ep;
 }
 uasort($episodes,fn($a,$b)=>strcasecmp($a['name'],$b['name'])?:$a['number']<=>$b['number']);
 if($uid)$db->exec('CREATE TABLE IF NOT EXISTS episode_progress(uid INTEGER,post TEXT,PRIMARY KEY(uid,post))');
 if(isset($_GET['series'])&&$_SERVER['REQUEST_METHOD']==='POST'){
  if(!$uid||!hash_equals($csrf,$_POST['csrf']??'')||$uid!==(int)($_POST['account']??0)){http_response_code(403);exit('{}');}
  $key=$_POST['episode']??'';$flag=$_POST['done']??'';
  if(!isset($episodes[$key])||!in_array($flag,['0','1'],true)){http_response_code(400);exit('{}');}
  queryDb($flag==='1'?'INSERT OR IGNORE INTO episode_progress(uid,post) VALUES(?,?)':'DELETE FROM episode_progress WHERE uid=? AND post=?',$uid,$key);
 }
 if($uid)foreach(queryDb('SELECT post FROM episode_progress WHERE uid=?',$uid) as $mark)
  if(isset($episodes[$mark['post']]))$completed[]=$mark['post'];
 $seriesData=['episodes'=>array_values($episodes),'completed'=>$completed];
 if(isset($_GET['series']))exit(json_encode($seriesData+['account'=>$uid,'csrf'=>$uid?$csrf:null]));
}
if(isset($_GET['dashboard'])){
 header('Content-Type: application/json; charset=utf-8');
 $catalog=[];$music=['save'=>[],'playlist'=>[]];$saved=[];$verses=[];
 foreach($posts as $item){
  if(in_array($item['type'],['Music','Books'],true))$catalog[$item['id']]=[$item['type'],$item['title']];
 }
 if($uid){
  foreach(queryDb("SELECT post,kind FROM marks WHERE uid=? AND kind IN ('save','playlist') ORDER BY created DESC,rowid DESC",$uid) as $mark){
   $key=$mark['post'];if(!isset($posts[$key]))continue;
   if($posts[$key]['type']==='Music')$music[$mark['kind']][]=$key;
   elseif($mark['kind']==='save')$saved[]=['id'=>$key,'title'=>$posts[$key]['title'],'type'=>$posts[$key]['type']];
  }
  if(one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='bible_study'")){
   $study=one('SELECT items FROM bible_study WHERE uid=?',$uid);
   foreach(json_decode($study['items']??'{}',true)?:[] as $ref=>$v)
    $verses[$ref]=['h'=>!empty($v['h']),'b'=>!empty($v['b']),'note'=>($v['note']??'')!==''];
  }
 }
 exit(json_encode($seriesData+['handle'=>$me['handle']??null,'avatar'=>$me['avatar']??null,'catalog'=>(object)$catalog,'music'=>$music,'saved'=>$saved,'verses'=>(object)$verses]));
}
if(isset($_GET['music'])){
 header('Content-Type: application/json; charset=utf-8');
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!$uid||!hash_equals($csrf,$_POST['csrf']??'')||$uid!==(int)($_POST['account']??0)){http_response_code(403);exit('{}');}
  $song=$_POST['song']??'';$kind=$_POST['kind']??'';
  if(($posts[$song]['type']??'')!=='Music'||!in_array($kind,['save','playlist'],true)){http_response_code(400);exit('{}');}
  if(($_POST['on']??'')==='1')queryDb('INSERT OR IGNORE INTO marks(uid,post,kind,created) VALUES(?,?,?,?)',$uid,$song,$kind,time());
  else queryDb('DELETE FROM marks WHERE uid=? AND post=? AND kind=?',$uid,$song,$kind);
 }
 $music=['account'=>$uid,'csrf'=>$uid?$csrf:null,'playlist'=>[],'save'=>[]];
 if($uid)foreach(queryDb("SELECT post,kind FROM marks WHERE uid=? AND kind IN ('playlist','save') ORDER BY created DESC,rowid DESC",$uid) as $mark){
  if(($posts[$mark['post']]['type']??'')==='Music')$music[$mark['kind']][]=$mark['post'];
 }
 exit(json_encode($music));
}
if(isset($_GET['centre'])){
 header('Content-Type: application/json; charset=utf-8');
 if(!$uid&&$_SERVER['REQUEST_METHOD']==='POST'){http_response_code(401);exit('{}');}
 $now=time();$updates=[];$community=[];$messages=0;$lastReply=0;$lastNotice=0;
 foreach($posts as $p){
  if($p['date']<$now-30*86400)break;
  $updates[]=['key'=>'p-'.$p['id'].'-'.$p['date'],'group'=>'Publications','kind'=>$p['type'],'title'=>$p['title'],'stamp'=>$p['date'],'link'=>'./#post-'.$p['id']];
 }
 if(one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='calendar_items'")){
  foreach(queryDb("SELECT id,kind,start,finish,title,changed FROM calendar_items WHERE visible=1 AND finish>? AND (kind<>'Announcement' OR start<=?)",$now,$now) as $event){
   $start=(int)$event['start'];$kind=$event['kind'];$stamp=(int)$event['changed'];$eid=(int)$event['id'];$phase='listed';
   if($kind==='Announcement')$stamp=max($stamp,$start);
   elseif($now>=$start){$phase='now';$stamp=max($stamp,$start);$kind.=' · Scheduled now';}
   elseif($start-$now<=900){$phase='soon';$stamp=max($stamp,$start-900);$kind.=' · Starting soon';}
   $updates[]=['key'=>"e-$eid-".$event['changed']."-$phase",'group'=>'Schedule','kind'=>$kind,'title'=>$event['title'],'stamp'=>$stamp,'start'=>$start,'link'=>'ministry.php#event-'.$eid,'calendar'=>$event['kind']!=='Announcement'&&$start>$now?$eid:null];
  }
 }
 if($uid){
  $db->exec('CREATE TABLE IF NOT EXISTS update_reads(uid INTEGER,notice TEXT,stamp INTEGER,PRIMARY KEY(uid,notice))');
  if($_SERVER['REQUEST_METHOD']==='POST'){
   if(!hash_equals($csrf,$_POST['csrf']??'')||(int)($_POST['account']??0)!==$uid){http_response_code(403);exit('{}');}
   $db->beginTransaction();
   $keys=array_flip(array_column($updates,'key'));
   foreach(explode(',',(string)($_POST['keys']??'')) as $k)if(isset($keys[$k]))queryDb('INSERT OR REPLACE INTO update_reads VALUES(?,?,?)',$uid,$k,$now);
   if(isset($_POST['notice']))queryDb('UPDATE notices SET opened=1 WHERE uid=? AND id<=?',$uid,(int)$_POST['notice']);
   if(isset($_POST['reply']))queryDb('UPDATE members SET seen=max(seen,?) WHERE id=?',min($now,(int)$_POST['reply']),$uid);
   $db->commit();
   $me=one('SELECT seen FROM members WHERE id=?',$uid);
  }
  $seen=queryDb('SELECT notice FROM update_reads WHERE uid=?',$uid)->fetchAll(PDO::FETCH_COLUMN);
  $seen=array_fill_keys($seen,true);
  foreach($updates as &$u)$u['read']=isset($seen[$u['key']]);unset($u);
  $lastNotice=(int)one('SELECT max(id) AS latest FROM notices WHERE uid=?',$uid)['latest'];
  foreach(queryDb('SELECT id,body,stamp,opened FROM notices WHERE uid=? AND id<=? ORDER BY opened ASC,id DESC LIMIT 50',$uid,$lastNotice) as $n){
   $lastNotice=max($lastNotice,(int)$n['id']);
   $community[]=['group'=>'Community','kind'=>'Community alert','title'=>$n['body'],'stamp'=>$n['stamp'],'read'=>(bool)$n['opened'],'link'=>'community.php?social=alerts'];
  }
  foreach(queryDb('SELECT a.post,a.stamp FROM notes a JOIN notes b ON a.parent=b.id WHERE b.uid=? AND a.uid<>? AND a.status=1 AND b.status=1 AND a.stamp>?',$uid,$uid,$me['seen']) as $n){
   if(!isset($posts[$n['post']]))continue;
   $lastReply=max($lastReply,(int)$n['stamp']);
   $community[]=['group'=>'Community','kind'=>'New reply','title'=>$posts[$n['post']]['title'],'stamp'=>$n['stamp'],'read'=>false,'link'=>'community.php?post='.$n['post']];
  }
  $messages=(int)one('SELECT count(*) AS n FROM letters l JOIN follows a ON a.src=l.src AND a.dst=l.dst JOIN follows b ON b.src=l.dst AND b.dst=l.src WHERE l.dst=? AND l.opened=0',$uid)['n'];
 }
 $extra=$uid?max(0,(int)one('SELECT count(*) AS n FROM notices WHERE uid=? AND opened=0 AND id<=?',$uid,$lastNotice)['n']-50):0;
 $items=array_merge($updates,$community);
 if(isset($_GET['badge']))exit(json_encode(['account'=>$uid,'messages'=>$messages,'extra'=>$extra,'items'=>array_map(fn($v)=>['key'=>$v['key']??null,'read'=>$v['read']??false],$items)]));
 usort($items,fn($a,$b)=>$b['stamp']<=>$a['stamp']);
 exit(json_encode(['items'=>$items,'extra'=>$extra,'messages'=>$messages,'account'=>$uid,'csrf'=>$uid?$csrf:null,'notice'=>$lastNotice,'reply'=>$lastReply]));
}

$avatars=['☀','✦','♫','✝','♥','☾','❀','♬'];
if($mode===''&&$_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($csrf,$_POST['csrf']??'')){http_response_code(403);exit('Refresh the page to continue.');}
 $action=$_POST['action']??'';
 function newRecovery($id){
  $raw=bin2hex(random_bytes(16));
  queryDb('INSERT INTO safeguards(uid,recovery) VALUES(?,?) ON CONFLICT(uid) DO UPDATE SET recovery=excluded.recovery',$id,hash('sha256',$raw));
  $_SESSION['newCode']=$raw;
 }
 function limitAction($tag,$max){
  queryDb('DELETE FROM attempts WHERE stamp<?',time()-600);
  $key=hash('sha256',$tag);
  if(one('SELECT count(*) AS n FROM attempts WHERE tag=?',$key)['n']>=$max)back('Please wait ten minutes before trying again.');
  queryDb('INSERT INTO attempts VALUES(?,?)',$key,time());
 }
 function sendCode($id,$purpose,$address){
  $address=strtolower($address);
  $result='If this account has a verified email, check it for a reset code. You can also use your saved recovery code.';
  if(!filter_var($address,FILTER_VALIDATE_EMAIL)||strlen($address)>254||preg_match('/[\r\n]/',$address))back($purpose==='verify'?'Enter a valid email address in account settings.':$result);
  limitAction('destination:'.$address,3);
  $raw=bin2hex(random_bytes(8));
  $label=$purpose==='verify'?'verify your email':'reset your password';
  $body="Use this code to $label on Apostle Paul Gospel within 15 minutes.\n\n$raw\n\nIf you did not request this, ignore this message. Never share this code.";
  queryDb('INSERT OR REPLACE INTO codes VALUES(?,?,?,?,?)',$id,$purpose,hash('sha256',$raw),$address,time()+900);
  global $mailPath;
  $ok=is_file($mailPath)?memberSMTP((string)@file_get_contents($mailPath),$address,$body):function_exists('mail')&&@mail($address,'Apostle Paul Gospel account code',$body,'From: Apostle Paul Gospel <noreply@apostlepaulgospel.online>');
  if(!$ok)queryDb('DELETE FROM codes WHERE uid=? AND purpose=?',$id,$purpose);
  if($purpose==='verify')back($ok?'Check your inbox and enter the verification code below.':'Email delivery is unavailable. Keep your private recovery code.');
  back($result);
 }
 function validPassword($pw){
  return is_string($pw)&&strlen($pw)>=12&&strlen($pw)<=72&&!str_contains($pw,chr(0));
 }
 $ip=$_SERVER['REMOTE_ADDR']??'local';
 define('APG_MAILBOX','contact@apostlepaulgospel.online');
 function mailExchange($stream,$line,$expected){
   if($line!==null){
     $bytes=$line."\r\n";
     if(fwrite($stream,$bytes)!==strlen($bytes))throw new RuntimeException();
   }
   for($i=0;$i<60;$i++){
     $reply=fgets($stream,1024);
     if(!$reply||!str_ends_with($reply,"\n")||!in_array((int)substr($reply,0,3),$expected,true))throw new RuntimeException();
     if(($reply[3]??'')===' ')return;
     if(($reply[3]??'')!=='-')break;
   }
   throw new RuntimeException();
 }
 function memberSMTP($password,$address=null,$body=null){
   $stream=null;
   try{
     $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>'smtp.hostinger.com']]);
     $stream=@stream_socket_client('ssl://smtp.hostinger.com:465',$errno,$error,8,STREAM_CLIENT_CONNECT,$ctx);
     if(!$stream)return false;
     stream_set_timeout($stream,8);
     mailExchange($stream,null,[220]);
     mailExchange($stream,'EHLO apostlepaulgospel.online',[250]);
     mailExchange($stream,'AUTH LOGIN',[334]);
     mailExchange($stream,base64_encode(APG_MAILBOX),[334]);
     mailExchange($stream,base64_encode($password),[235]);
     if($address!==null){
       mailExchange($stream,'MAIL FROM:<'.APG_MAILBOX.'>',[250]);
       mailExchange($stream,'RCPT TO:<'.$address.'>',[250,251]);
       mailExchange($stream,'DATA',[354]);
       $headers=['From: Apostle Paul Gospel <'.APG_MAILBOX.'>','To: <'.$address.'>',
         'Subject: Apostle Paul Gospel account code','Date: '.gmdate(DATE_RFC2822),
         'Message-ID: <'.bin2hex(random_bytes(16)).'@apostlepaulgospel.online>',
         'MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: base64'];
       mailExchange($stream,implode("\r\n",$headers)."\r\n\r\n".chunk_split(base64_encode(str_replace("\n","\r\n",$body))).'.',[250]);
     }
     @fwrite($stream,"QUIT\r\n");
     return true;
   }catch(Throwable $e){return false;}
   finally{if(is_resource($stream))fclose($stream);}
 }
 if($ownerReview&&in_array($action,['connectMail','disconnectMail'],true)){
   limitAction('mailSetup:'.$ip,5);
   if(!password_verify($_POST['current']??'',file_get_contents("$dir/admin.hash")))back('Check your administrator password.');
   if($action==='disconnectMail'){
     if(is_file($mailPath)&&!unlink($mailPath))back('Could not disconnect. Check storage permissions.');
     back('Mailbox disconnected. The site will use its original PHP mail settings.');
   }
   $secret=$_POST['mailpass']??'';
   if(!is_string($secret)||$secret===''||strlen($secret)>512||!memberSMTP($secret))back('Could not sign in to Hostinger Mail. Check the mailbox password and SMTP access. Settings unchanged.');
   $temp=$mailPath.'.'.bin2hex(random_bytes(12));
   if(file_put_contents($temp,$secret)!==strlen($secret)||!chmod($temp,0600)||!rename($temp,$mailPath)){
     @unlink($temp);back('Mailbox sign-in worked but settings could not be saved.');
   }
   back('Hostinger Mail connected. Verify a member email to check inbox delivery.');
 }
 if($ownerReview&&in_array($action,['suspend','restore'],true)){
   $target=(int)($_POST['member']??0);
   if(!one('SELECT id FROM members WHERE id=?',$target))back('Member unavailable.');
   $db->beginTransaction();
   queryDb('INSERT INTO safeguards(uid,blocked,version) VALUES(?,?,1) ON CONFLICT(uid) DO UPDATE SET blocked=excluded.blocked,version=version+1',$target,(int)($action==='suspend'));
   queryDb('DELETE FROM codes WHERE uid=?',$target);
   $db->commit();
   teamLog($action.' member',(string)$target);back($action==='suspend'?'Member suspended. Existing sign-ins have ended.':'Member restored. They can sign in again.');
 }
 if($ownerReview&&$action==='backup'){
   limitAction('export:'.$ip,6);
   if(!password_verify($_POST['current']??'',file_get_contents("$dir/admin.hash")))back('Check your administrator password.');
   $path=$backupDir.'/export-'.bin2hex(random_bytes(12)).'.sqlite';
   if(!snapshot($path))back('Backup unavailable. Check storage and SQLite support.');
   header('Content-Type: application/octet-stream');
   header('Content-Disposition: attachment; filename="APG-community-'.gmdate('Ymd-His').'.sqlite"');
   header('Content-Length: '.filesize($path));
   register_shutdown_function(static function()use($path){@unlink($path);});
   teamLog('Downloaded community backup');readfile($path);exit;
 }
 if(!$uid&&in_array($action,['forgot','reset'],true)){
   $self='community.php#recovery';
   $handle=strtolower(trim((string)($_POST['handle']??'')));
   $_SESSION['resetHandle']=preg_match('/^[a-z][a-z0-9_]{2,23}$/D',$handle)?$handle:'';
   limitAction('reset:'.$ip,10);
   $member=one('SELECT id FROM members WHERE handle=?',strtolower(trim($_POST['handle']??'')));
   $target=(int)($member['id']??0);$g=guard($target);
   if($action==='forgot'){
     sendCode($target,'reset',($target&&!$g['blocked'])?($g['email']??''):'');
   }
   $new=$_POST['new']??'';
   if(!validPassword($new))back('Choose a password between 12 and 72 bytes.');
   $hash=hash('sha256',strtolower(trim($_POST['code']??'')));
   $db->exec('BEGIN IMMEDIATE');
   $g=guard($target);
   $valid=($g['recovery']&&hash_equals($g['recovery'],$hash))||one("SELECT uid FROM codes WHERE uid=? AND purpose='reset' AND address=? AND digest=? AND expires>?", $target,$g['email'],$hash,time());
   if(!$target||$g['blocked']||!$valid){$db->exec('ROLLBACK');back('Check your username and code, or request a fresh code.');}
   queryDb('UPDATE members SET hash=? WHERE id=?',password_hash($new,PASSWORD_DEFAULT),$target);
   queryDb('UPDATE safeguards SET recovery=NULL,version=version+1 WHERE uid=?',$target);
   queryDb('DELETE FROM codes WHERE uid=?',$target);
   $db->exec('COMMIT');
   unset($_SESSION['resetHandle']);
   $self='community.php';
   back('Password reset. Sign in and generate a new recovery code in account settings.');
 }
 if($uid&&in_array($action,['change','recover','email','confirm'],true)){
   limitAction('settings:'.$uid,12);
   $self='community.php';
   if($action==='confirm'){
    $digest=hash('sha256',strtolower(trim($_POST['code']??'')));
    $db->exec('BEGIN IMMEDIATE');
    $row=one("SELECT address FROM codes WHERE uid=? AND purpose='verify' AND digest=? AND expires>?",$uid,$digest,time());
    if(!$row||one('SELECT uid FROM safeguards WHERE email=? AND uid<>?',$row['address'],$uid)){
      $db->exec('ROLLBACK');back('Code expired, incorrect or email already in use.');
    }
    queryDb('INSERT INTO safeguards(uid,email) VALUES(?,?) ON CONFLICT(uid) DO UPDATE SET email=excluded.email',$uid,$row['address']);
    queryDb('DELETE FROM codes WHERE uid=?',$uid);
    $db->exec('COMMIT');back('Recovery email verified.');
   }
   if(!password_verify($_POST['current']??'',one('SELECT hash FROM members WHERE id=?',$uid)['hash']))back('Check your current password.');
   if($action==='email')sendCode($uid,'verify',trim($_POST['email']??''));
   if($action==='recover'){newRecovery($uid);back('New code generated. Any previous recovery code has expired.');}
   if(!validPassword($_POST['new']??''))back('Choose a password between 12 and 72 bytes.');
   $db->beginTransaction();
   queryDb('UPDATE members SET hash=? WHERE id=?',password_hash($_POST['new'],PASSWORD_DEFAULT),$uid);
   queryDb('INSERT INTO safeguards(uid,version) VALUES(?,1) ON CONFLICT(uid) DO UPDATE SET version=version+1',$uid);
   queryDb('DELETE FROM codes WHERE uid=?',$uid);
   newRecovery($uid);
   $db->commit();
   $_SESSION['memberVersion']=guard($uid)['version'];
   session_regenerate_id(true);unset($_SESSION['communityToken']);back('Password updated. Save your new recovery code.');
 }

 if($mod&&in_array($action,['approve','hide'],true)){
  $nid=(int)($_POST['note']??0);
  $note=one('SELECT * FROM notes WHERE id=?',$nid);
  if(!$note||(!isset($posts[$note['post']])&&!isset($rooms[$note['post']])))back('Post unavailable.');
  if($action==='approve'){
   if($note['parent']&&!one('SELECT id FROM notes WHERE id=? AND status=1',$note['parent']))back('The original comment is hidden.');
   queryDb('UPDATE notes SET status=1,stamp=? WHERE id=? AND status=0',time(),$nid);
  }else queryDb('UPDATE notes SET status=-1 WHERE id=? OR parent=?',$nid,$nid);
  teamLog($action.' publication comment',(string)$nid);back('Review saved.');
 }
 if($action==='logout'){
  if(isset($_SESSION['pushDevice'])&&function_exists('pushQuery')){
    try{pushQuery('DELETE FROM devices WHERE device=?',$_SESSION['pushDevice']);}catch(Throwable $e){}
    unset($_SESSION['pushDevice']);
  }
  unset($_SESSION['memberId'],$_SESSION['memberExpiry'],$_SESSION['communityToken'],$_SESSION['newCode'],$_SESSION['memberVersion']);
  session_regenerate_id(true);back('Signed out of Community.');
 }
 if(!$uid&&in_array($action,['register','login'],true)){
  $name=strtolower(trim($_POST['handle']??''));$pw=$_POST['password']??'';
  if(!preg_match('/^[a-z][a-z0-9_]{2,23}$/D',$name)||!validPassword($pw))back('Check your username and password length.');
  $tag=hash('sha256',($_SERVER['REMOTE_ADDR']??'local').$action);
  queryDb('DELETE FROM attempts WHERE stamp<?',time()-600);
  if(one('SELECT count(*) AS n FROM attempts WHERE tag=?',$tag)['n']>=10)back('Please wait ten minutes before trying again.');
  queryDb('INSERT INTO attempts VALUES(?,?)',$tag,time());
  if($action==='register'){
   if(in_array($name,['admin','administrator','apostlepaulgospel','moderator','support'],true))back('Choose another username.');
   $new=queryDb('INSERT OR IGNORE INTO members(handle,hash) VALUES(?,?)',$name,password_hash($pw,PASSWORD_DEFAULT));
   if(!$new->rowCount())back('Choose another username.');
  }
  $user=one('SELECT m.*,coalesce(s.version,0) AS epoch,coalesce(s.blocked,0) AS blocked FROM members m LEFT JOIN safeguards s ON s.uid=m.id WHERE handle=?',$name);
  if(!$user||!password_verify($pw,$user['hash'])||$user['blocked'])back('Check your sign-in details.');
  session_regenerate_id(true);unset($_SESSION['communityToken']);
  $_SESSION['memberVersion']=$user['epoch'];
  $_SESSION['memberId']=$user['id'];$_SESSION['memberExpiry']=time()+86400;if($action==='register'){
   newRecovery($user['id']);
   if(trim($_POST['email']??'')!==''){
     $self='community.php';
     sendCode($user['id'],'verify',trim($_POST['email']));
   }
  }
  back('Welcome, @'.$name);
 }
 if(!$uid)back('Sign in to continue.');
 if($action==='avatar'&&in_array($_POST['avatar']??'',$avatars,true)){
  queryDb('UPDATE members SET avatar=? WHERE id=?',$_POST['avatar'],$uid);back('Profile updated.');
 }
 if($action==='seen'){queryDb('UPDATE members SET seen=? WHERE id=?',time(),$uid);back();}
 if(!$post)back('This publication is unavailable.');
 if(in_array($action,['like','save','playlist'],true)){
  if($action==='playlist'&&$post['type']!=='Music')back();
  if(!queryDb('DELETE FROM marks WHERE uid=? AND post=? AND kind=?',$uid,$id,$action)->rowCount())
   queryDb('INSERT OR IGNORE INTO marks VALUES(?,?,?,?)',$uid,$id,$action,time());
  back();
 }
 if($action==='comment'){
  $body=trim($_POST['body']??'');$parent=(int)($_POST['parent']??0);
  if(!$body||strlen($body)>2400||!preg_match('//u',$body))back('Enter a comment of up to 600 characters.');
  if($parent&&!one('SELECT id FROM notes WHERE id=? AND post=? AND parent=0 AND status=1',$parent,$id))back('Comment unavailable.');
  if(one('SELECT count(*) AS n FROM notes WHERE uid=? AND stamp>?',$uid,time()-3600)['n']>=20)back('Please try again later.');
  queryDb('INSERT INTO notes(uid,post,parent,body,stamp) VALUES(?,?,?,?,?)',$uid,$id,$parent,$body,time());
  back('Sent for administrator review. Your message will appear after approval.');
 }
 back();
}
function commentBox($parent=0){global $hidden;?>
<form method="post"><?=$hidden?><input type="hidden" name="parent" value="<?=$parent?>">
<label><?=$parent?'Reply':'Comment'?><textarea name="body" required maxlength="600" rows="3"></textarea></label>
<small>Your username and message will be public after approval.</small>
<button name="action" value="comment">Submit for review</button></form>
<?php }
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#112340">
<link rel="manifest" href="/app.webmanifest">
<link rel="apple-touch-icon" href="/icon.php?size=180">
<link rel="icon" href="/icon.php?size=192" type="image/png">
<title>Community · Apostle Paul Gospel</title>
<style>
*{box-sizing:border-box}body{max-width:740px;margin:24px auto;padding:0 16px 50px;font:16px/1.5 system-ui;background:#faf7ef;color:#112340;overflow-wrap:anywhere}
h1,h2,h3{font:normal 32px/1.2 Georgia;margin:12px 0}h2{font-size:25px}h3{font-size:21px}a,summary{color:#825414;cursor:pointer}
header,section,aside{padding:20px;border:1px solid #d8d3c9;border-radius:18px;margin:18px 0;background:white}
header,aside{background:#112340;color:#fff9ec}header a,header small{color:#f1c57f}
button,input,textarea,select{font:inherit;padding:11px 14px;border:1px solid #c4b797;border-radius:12px;background:white;color:#112340;margin:6px 0}
input,textarea{width:100%;display:block}button{cursor:pointer;background:#112340;color:white;border:0}button:hover,button.active{background:#f1c57f;color:#112340}
small{display:block;color:#74572b}article{border-top:1px solid #ded6ca;padding:14px 0}p{white-space:pre-wrap}audio{width:100%}.reply{margin-left:20px}nav{display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px}
details{margin:16px 0}summary{padding:8px 0;font-weight:600}
code{display:block;background:#faf7ef;color:#112340;padding:12px;margin:10px 0;border-radius:8px;user-select:all;font-size:17px}
button{max-width:100%}.muted{background:#fff;color:#112340}
input[type=checkbox]{display:inline;width:18px;height:18px;vertical-align:middle}
.socialNav{justify-content:flex-start;gap:6px;margin:16px 0}
.socialNav a{font-size:14px;font-weight:600;padding:10px 13px;border:1px solid #d7c7a6;border-radius:24px;text-decoration:none;background:#fff}
.socialNav a:hover{background:#f5d194;color:#112340}
.portrait{width:74px;height:74px;object-fit:cover;border-radius:50%;display:block;border:2px solid #deb36e;margin:0 0 10px}
.scene{width:100%;max-height:520px;object-fit:contain;border-radius:12px;background:#faf7ef}
@media(max-width:520px){.socialNav a{font-size:13px;text-align:center;flex:auto;padding:11px 8px}section section{padding:12px}input[type=file]{font-size:14px;padding:10px 4px}section label{display:block}}
#stream{max-height:48vh;overflow:auto;scrollbar-width:thin;padding:4px}
#stream article{width:86%;padding:12px 16px;margin:8px 0;border:0;border-radius:18px 18px 18px 4px;background:#f6f2e9}
#stream article.own{margin-left:auto;background:#112340;color:white;border-radius:18px 18px 4px 18px}
#stream p{margin:6px 0}#stream .own small{color:#f1c57f}
.actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.actions button{border-radius:28px}.actions .share{color:#112340;background:#faf7ef}
.story{border-top:3px solid #d5aa67}.story h3{margin-top:8px}.story h3 a{text-decoration:none;color:#112340}
#sync:empty{display:none}.socialNav{position:sticky;top:0;background:#faf7ef;padding:8px 0;z-index:2}
@media(max-width:520px){.socialNav{position:fixed;bottom:0;top:auto;left:0;right:0;gap:4px;padding:7px 5px calc(8px + env(safe-area-inset-bottom));border-top:1px solid #ded6ca}.socialNav a{font-size:12px;padding:12px 4px}body{padding-bottom:calc(134px + env(safe-area-inset-bottom))}}
.deviceLink{display:block;width:fit-content;max-width:100%;background:#112340;color:#fff;border-radius:12px;padding:12px 16px;margin:12px 0 18px;font-weight:600;text-decoration:none}.deviceLink:hover,.deviceLink:focus-visible{background:#f1c57f;color:#112340}
</style>
<?php if(!$mod):?><script defer nonce="<?=$nonce?>" src="explore.js"></script><?php endif?>
<nav><a href="./">← Apostle Paul Gospel</a><a href="dashboard.html">My dashboard</a><a href="bible.html">Bible reader</a><a href="notifications.html">Notifications</a><a href="<?=$mod?'panel.php':'community.php'?>"><?=$mod?'Publishing panel':'My community'?></a></nav>
<header><small>APOSTLE PAUL GOSPEL</small><h1><?=$mod?'Community dashboard':($post?h($post['title']):'Community')?></h1>
<?php if($post):?><a href="<?=linkPost($id)?>">Open <?=h($post['type'])?> ↗</a><?php elseif(!$mod):?><?=$me?'@'.h($me['handle']):'Save favourites and join the conversation.'?><?php endif?></header>
<?php
$resetHandle=$_SESSION['resetHandle']??null;
unset($_SESSION['resetHandle']);
$recovering=!$me&&!$mod&&$resetHandle!==null;
if(!$recovering&&!empty($_SESSION['notice'])){echo '<aside role="status">'.h($_SESSION['notice']).'</aside>';unset($_SESSION['notice']);}?>
<?php if($me&&!$mod&&isset($_SESSION['newCode'])):?>
<section><h2>Save this recovery code</h2><p>Keep this code in your password manager with your username <b>@<?=h($me['handle'])?></b>. It can reset your member password once. It will disappear when you leave this page.</p>
<code><?=h($_SESSION['newCode'])?></code></section>
<?php unset($_SESSION['newCode']);endif?>
<?php socialMenu();if($mode!=='')drawSocial();?>
<script nonce="<?=$nonce?>">
document.querySelectorAll('.share').forEach(b=>b.onclick=async()=>{
 const url=new URL('community.php?social=feed&story='+b.dataset.id,location.href).href;
 try{if(navigator.share)await navigator.share({url,title:'Apostle Paul Gospel'});
 else{await navigator.clipboard.writeText(url);b.textContent='Link copied'}}
 catch(err){if(err.name!=='AbortError')prompt('Copy the post link',url)}
});
const room=document.querySelector('#room'),stream=document.querySelector('#stream'),noticeList=document.querySelector('#noticeList');
const update=document.querySelector('#sync');
if(stream)stream.scrollTop=stream.scrollHeight;
let busy=false;
async function pulse(){
 if(!update||document.hidden||busy)return;
 busy=true;
 try{
  const data=new FormData();
  data.set('csrf',update.dataset.check);
  data.set('after',stream?.lastElementChild?.dataset.mid||'0');
  if(noticeList)data.set('alerts','1');
  const response=await fetch('community.php?social=pulse&person='+(room?.dataset.peer||'0'),{method:'POST',body:data,cache:'no-store',signal:typeof AbortSignal.timeout==='function'?AbortSignal.timeout(12000):undefined});
  if(response.status===403){location.replace('community.php');return}
  if(!response.ok)throw Error();
  const result=await response.json();
  const label=(id,text,count)=>{const el=document.querySelector(id);if(el)el.textContent=text+(count?' ('+count+')':'')};
  label('#inbox','Messages',result.total);label('#alerts','🔔 Alerts',result.alerts);
  document.querySelectorAll('[data-count]').forEach(el=>{const n=result.counts[el.dataset.count];el.textContent=n?n+' new':''});
  if(room){
   if(!result.allowed){location.replace('community.php?social=messages');return}
   document.querySelector('#presence').textContent=result.presence;
   if(result.html){
    const near=stream.scrollHeight-stream.scrollTop-stream.clientHeight<70;
    stream.insertAdjacentHTML('beforeend',result.html);
    if(near)stream.scrollTop=stream.scrollHeight;
   }
  }
  if(noticeList){
   const text=result.items.map(n=>(Number(n.opened)?'':'● ')+n.body);
   if(!text.length)text.push('No alerts yet.');
   noticeList.replaceChildren(...text.map(line=>{const p=document.createElement('p');p.textContent=line;return p}));
  }
  update.textContent='';
 }catch{update.textContent='Updates paused. Retrying shortly.'}
 finally{busy=false}
}
if(update){setInterval(pulse,room?5000:20000);document.addEventListener('visibilitychange',pulse);pulse()}
if(room){
 const rec=document.querySelector('#record'),clip=document.querySelector('#clip'),listen=document.querySelector('#listen'),msg=document.querySelector('#micStatus'),form=document.querySelector('#sendForm');
 const send=form.querySelector('[name=action]');
 let recorder,timer;
 function preview(){
  if(listen.src)URL.revokeObjectURL(listen.src);
  const f=clip.files[0];listen.hidden=!f;
  if(f)listen.src=URL.createObjectURL(f);
  send.disabled=!!f&&f.size>2097152;
  msg.textContent=send.disabled?'Clip is over 2 MB. Choose a smaller file.':f?'Listen before sending.':'Write a message or attach a voice clip.';
 }
 clip.onchange=preview;
 if(window.MediaRecorder&&navigator.mediaDevices?.getUserMedia&&window.DataTransfer){
  rec.hidden=false;
  const reset=()=>{clearTimeout(timer);clip.disabled=false;send.disabled=false;rec.disabled=false;rec.textContent='Record voice'};
  rec.onclick=async()=>{
   if(recorder?.state==='recording'){recorder.stop();return}
   let mic;rec.disabled=true;send.disabled=true;
   try{
    mic=await navigator.mediaDevices.getUserMedia({audio:true});
    const parts=[];recorder=new MediaRecorder(mic,{audioBitsPerSecond:64000});
    recorder.ondataavailable=e=>{if(e.data.size)parts.push(e.data)};
    recorder.onstop=()=>{
     mic.getTracks().forEach(t=>t.stop());reset();
     try{
      const type=recorder.mimeType||parts[0].type;
      const dt=new DataTransfer();
      dt.items.add(new File(parts,'voice.'+(type.includes('mp4')?'m4a':type.includes('ogg')?'ogg':'webm'),{type}));
      clip.files=dt.files;preview();
     }catch{msg.textContent='Could not prepare recording. Attach a clip instead.'}
    };
    recorder.start();rec.disabled=false;clip.disabled=true;rec.textContent='Stop recording';
    msg.textContent='Recording · Stops after 60 seconds.';
    timer=setTimeout(()=>{if(recorder.state==='recording')recorder.stop()},60000);
   }catch{mic?.getTracks().forEach(t=>t.stop());reset();msg.textContent='Microphone unavailable. Attach a clip instead.'}
  };
  addEventListener('pagehide',()=>{if(recorder?.state==='recording')recorder.stop()});
 }
}

</script>
<?php if($mode!=='')exit;?>
<?php if($mod):?>
<?php if($ownerReview):?><nav><a href="#members">Members</a><a href="#backup">Backups</a><a href="#comments">Comments</a></nav>
<section id="mail"><h2>Member email</h2>
<p><b>contact@apostlepaulgospel.online</b></p>
<p><?=is_file($mailPath)?'Hostinger SMTP configured. Reconnect here if you change the mailbox password.':'Using PHP mail. Connect Hostinger Mail for verification and password reset codes.'?></p>
<p>Connecting checks the mailbox login without sending email. The server stores the mailbox password outside the public website, separately from community backups.</p>
<form method="post"><?=$hidden?>
<label>Website administrator password<input name="current" autocomplete="current-password" type="password" required></label>
<label>Hostinger mailbox password<input name="mailpass" autocomplete="off" type="password" required></label>
<button name="action" value="connectMail">Check and connect</button>
<?php if(is_file($mailPath)):?><button name="action" value="disconnectMail" formnovalidate>Disconnect and use PHP mail</button><?php endif?>
</form></section>
<section id="members"><h2>Community members</h2>
<?php $stats=one('SELECT count(*) AS total,coalesce(sum(s.blocked),0) AS paused FROM members m LEFT JOIN safeguards s ON m.id=s.uid');?>
<p><?=h($stats['total']-$stats['paused'])?> active · <?=h($stats['paused'])?> suspended</p>
<form method="get"><input type="hidden" name="review" value="1"><label>Find a member<input name="q" type="search" maxlength="24" value="<?=h($_GET['q']??'')?>"></label><button>Search</button> <a href="?review=1">Clear</a></form>
<?php $offset=max(0,(int)($_GET['offset']??0));$q=substr(trim($_GET['q']??''),0,24);
$results=queryDb('SELECT m.id,m.handle,coalesce(s.blocked,0) AS blocked FROM members m LEFT JOIN safeguards s ON m.id=s.uid WHERE instr(m.handle,lower(?))>0 ORDER BY m.id DESC LIMIT 21 OFFSET ?',$q,$offset)->fetchAll();
foreach(array_slice($results,0,20) as $member):?>
<article><b>@<?=h($member['handle'])?></b> · <?=$member['blocked']?'Suspended':'Active'?>
<details><summary><?=$member['blocked']?'Restore access':'Suspend access'?></summary>
<p><?=$member['blocked']?'This member will be able to sign in again.':'This ends the member’s sign-ins on their next request. Existing approved comments stay visible.'?></p>
<form method="post"><?=$hidden?><input type="hidden" name="member" value="<?=$member['id']?>"><button name="action" value="<?=$member['blocked']?'restore':'suspend'?>">Confirm for @<?=h($member['handle'])?></button></form></details></article>
<?php endforeach;if(!$results)echo '<p>No matching members.</p>';?>
<nav><?php if($offset>0):?><a href="?review=1&amp;q=<?=urlencode($q)?>&amp;offset=<?=max(0,$offset-20)?>">Previous</a><?php endif?>
<?php if(count($results)>20):?><a href="?review=1&amp;q=<?=urlencode($q)?>&amp;offset=<?=$offset+20?>">Next</a><?php endif?></nav></section>
<section id="backup"><h2>Daily site backups</h2>
<?php
$siteCopies=glob("$backupDir/site-????-??-??/manifest.sha256.json")?:[];
rsort($siteCopies);
$lastDay=$siteCopies?substr(basename(dirname($siteCopies[0])),5):'';
$checkedDay=$lastDay!==''&&@file_get_contents("$backupDir/verified-day")===$lastDay.' '.@hash_file('sha256',$siteCopies[0]);
?>
<p><strong><?=$lastDay===gmdate('Y-m-d')?'Today’s site backup is saved.':'Today’s site backup is pending. Check the scheduled job and free space if this continues.'?></strong></p>
<?php if($lastDay):?><p>Most recent backup (UTC) · <?=h($lastDay)?></p>
<p><?=$checkedDay?'File checksums and database integrity passed after backup.':'Integrity check unconfirmed. Check the scheduled job log if this persists.'?></p><?php endif?>
<p>The scheduler keeps three daily copies on this server. They include Community, staff accounts, events, publications, uploads and ministry branding. Keep a separate off-site copy. Owner credentials, mail settings and push subscriptions are excluded.</p>
<details><summary>Restore a copy for inspection</summary>
<p>From the website directory on the server, run <code>php backup.php restore YYYY-MM-DD</code> using a saved date. This checks the files and creates a private recovered folder beside the live database. It leaves live data untouched.</p>
<?php foreach($siteCopies as $copy):?><p><?=h(substr(basename(dirname($copy)),5))?></p><?php endforeach?></details>
<h2>Community backups</h2>
<p><?=is_file($today)?'Today’s snapshot is saved.':'Today’s snapshot is unavailable.'?> The first Community visit each day triggers a snapshot. The server keeps up to seven daily copies.</p>
<details><summary>Download a fresh database copy</summary>
<p>Keep this private. It includes private messages, community images, member emails, password hashes, discussions, favourites and playlists. It excludes publisher articles, publisher uploads and the administrator account.</p>
<form method="post"><?=$hidden?><label>Administrator password<input type="password" name="current" autocomplete="current-password" required></label><button name="action" value="backup">Download SQLite backup</button></form></details></section>
<?php endif?><h2 id="comments">Comment moderation</h2>

<p>Refresh to see new broadcast messages. Approve comments before they appear publicly. Hiding a comment also hides its replies.</p>
<?php $n=0;foreach(queryDb('SELECT notes.*,members.handle FROM notes JOIN members ON uid=members.id WHERE status>=0 ORDER BY status,notes.id DESC') as $note):
$subject=$posts[$note['post']]??$rooms[$note['post']]??null;if(!$subject)continue;$n++;?>
<section><small><?=$note['status']?'Published':'Awaiting review'?> · <?=h($subject['title'])?></small>
<b>@<?=h($note['handle'])?></b><?=$note['parent']?' · Reply':''?><p><?=h($note['body'])?></p>
<form method="post"><?=$hidden?><input type="hidden" name="note" value="<?=$note['id']?>">
<?php if(!$note['status']):?><button name="action" value="approve">Approve</button><?php endif?>
<button name="action" value="hide">Hide</button></form></section>
<?php endforeach;if(!$n)echo '<p>No comments to review.</p>';?>
<?php elseif(!$me):?>
<section><h2>Member access</h2><p>Before joining, please review both documents.<br><a href="privacy.html">Privacy Policy</a> · <a href="terms.html">Terms of Use</a></p><p>Use a separate member account for Community. Your username and avatar appear beside approved comments.</p>
<form method="post"><?=$hidden?>
<label>Username<input autocapitalize="none" spellcheck="false" name="handle" autocomplete="username" required pattern="[A-Za-z][A-Za-z0-9_]{2,23}" minlength="3" maxlength="24"></label>
<small>Start with a letter. Use 3–24 letters, numbers or underscores.</small>
<label>Password<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="current-password"></label>
<small>Use 12–72 bytes. Keep your recovery code in a password manager.</small>
<details><summary>Add a recovery email at registration</summary><label>Email (optional)<input name="email" type="email" autocomplete="email"></label><small>Creating an account with an email requests a verification code. Your email stays private.</small></details>
<button name="action" value="login">Sign in</button> <button name="action" value="register">Create account</button></form></section>
<section id="recovery" style="scroll-margin-top:5rem"><details <?=$recovering?'open':''?>><summary>Forgot your password?</summary>
<?php if($recovering):?><aside role="status"><?=h($_SESSION['notice']??'')?></aside><?php unset($_SESSION['notice']);endif?>
<p>If you verified your email, enter your username to request a code. If you already have a code, go straight to Reset password.</p>
<form method="post"><?=$hidden?><label>Member username<input name="handle" value="<?=h($resetHandle??'')?>" autocapitalize="none" spellcheck="false" maxlength="24" autocomplete="username" required></label>
<button name="action" value="forgot">Email me a reset code</button></form>
<h3>Reset password</h3><p>Email codes expire after 15 minutes. You can also use the private code you saved when you created your account.</p>
<form method="post"><?=$hidden?><label>Member username<input name="handle" value="<?=h($resetHandle??'')?>" autocapitalize="none" spellcheck="false" maxlength="24" autocomplete="username" required></label>
<label>Recovery or email code<input type="password" name="code" spellcheck="false" autocomplete="one-time-code" autocapitalize="none" required></label>
<label>New password (12–72 bytes)<input type="password" name="new" minlength="12" maxlength="72" autocomplete="new-password" required></label>
<button name="action" value="reset">Reset password</button></form></details></section>
<?php elseif(!$post):?>
<section id="settings"><h2>Account settings</h2>
<small><?=$security['recovery']?'Recovery code enabled':'Generate a recovery code below'?> · <?=$security['email']?'Email verified':'No verified email'?></small>
<details <?=one("SELECT uid FROM codes WHERE uid=? AND purpose='verify' AND expires>?",$uid,time())?'open':''?>><summary>Recovery email</summary>
<?php if($security['email']):?><p><?=h($security['email'])?></p><?php endif?>
<form method="post"><?=$hidden?><label>Private email<input type="email" name="email" required></label>
<label>Current password<input type="password" name="current" autocomplete="current-password" required></label>
<button name="action" value="email">Send verification code</button></form>
<form method="post"><?=$hidden?><label>Code from email (valid for 15 minutes)<input name="code" spellcheck="false" autocomplete="one-time-code" autocapitalize="none" required></label>
<button name="action" value="confirm">Verify email</button></form></details>
<details><summary>Generate a new recovery code</summary><p>This replaces any previous recovery code.</p>
<form method="post"><?=$hidden?><label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
<button name="action" value="recover">Generate code</button></form></details>
<details><summary>Change password</summary>
<form method="post"><?=$hidden?><label>Current password<input type="password" name="current" autocomplete="current-password" required></label>
<label>New password (12–72 bytes)<input type="password" name="new" minlength="12" maxlength="72" autocomplete="new-password" required></label>
<button name="action" value="change">Change password</button></form></details></section>

<section><h2><?=h($me['avatar'])?> @<?=h($me['handle'])?></h2>
<form method="post"><?=$hidden?><label>Avatar <select name="avatar"><?php foreach($avatars as $icon):?><option <?=$me['avatar']===$icon?'selected':''?>><?=$icon?></option><?php endforeach?></select></label> <button name="action" value="avatar">Save avatar</button></form></section>
<section id="notifications"><h2>Notifications</h2><a class="deviceLink" href="notifications.html#device">Device notifications →</a><h3>Publication replies</h3>
<?php $n=0;foreach(queryDb('SELECT a.* FROM notes a JOIN notes b ON a.parent=b.id WHERE b.uid=? AND a.uid<>? AND a.status=1 AND b.status=1 AND a.stamp>? ORDER BY a.stamp DESC',$uid,$uid,$me['seen']) as $note):
if(!isset($posts[$note['post']]))continue;$n++;?>
<p><a href="?post=<?=$note['post']?>">New reply on <?=h($posts[$note['post']]['title'])?></a></p>
<?php endforeach;if(!$n):?>No new replies.<?php else:?><form method="post"><?=$hidden?><button name="action" value="seen">Mark read</button></form><?php endif?></section>
<?php foreach(['save'=>'My favourites','playlist'=>'My playlist'] as $kind=>$title):?>
<section><h2><?=$title?></h2>
<?php $n=0;foreach(queryDb('SELECT post FROM marks WHERE uid=? AND kind=? ORDER BY created DESC',$uid,$kind) as $mark):
$key=$mark['post'];if(!isset($posts[$key]))continue;$n++;?>
<article><a href="?post=<?=$key?>"><?=h($posts[$key]['title'])?></a>
<?php if($kind==='playlist'):?><audio controls preload="none" src="panel.php?media=<?=$key?>"></audio><?php endif?></article>
<?php endforeach;if(!$n)echo 'Nothing saved yet.';?></section>
<?php endforeach;?>
<form id="signout" method="post"><?=$hidden?><button name="action" value="logout">Sign out of Community</button></form>
<?php endif?>
<?php if(!$mod&&$post):?>
<section><h2>Discussion</h2>
<?php $likes=one("SELECT count(*) AS n FROM marks WHERE post=? AND kind='like'",$id)['n'];?>
<small><?=$likes?> likes</small>
<?php if($uid):?><form method="post"><?=$hidden?>
<?php foreach(['like'=>['Like','Unlike'],'save'=>['Save favourite','Remove favourite'],'playlist'=>['Add to playlist','Remove from playlist']] as $kind=>$labels):
if($kind==='playlist'&&$post['type']!=='Music')continue;
$on=one('SELECT uid FROM marks WHERE uid=? AND post=? AND kind=?',$uid,$id,$kind);?>
<button class="<?=$on?'active':''?>" name="action" value="<?=$kind?>"><?=$labels[$on?1:0]?></button>
<?php endforeach?></form><?php commentBox();endif?>
<?php $thread=[];foreach(queryDb('SELECT notes.*,members.handle,members.avatar FROM notes JOIN members ON uid=members.id WHERE post=? AND status=1 ORDER BY notes.id',$id) as $note)$thread[$note['parent']][]=$note;
foreach($thread[0]??[] as $top):?>
<article><b><?=h($top['avatar'].' @'.$top['handle'])?></b><p><?=h($top['body'])?></p>
<?php foreach($thread[$top['id']]??[] as $reply):?><div class="reply"><b><?=h($reply['avatar'].' @'.$reply['handle'])?></b><p><?=h($reply['body'])?></p></div><?php endforeach?>
<?php if($uid):?><details><summary>Reply</summary><?php commentBox($top['id']);?></details><?php endif?></article>
<?php endforeach?></section>
<?php elseif(!$mod):?><section><h2>Latest publications</h2>
<?php if(!$posts):?>Discussions open when the first post is published.<?php endif?>
<?php foreach($posts as $key=>$item):?><article><small><?=h($item['type'])?></small><a href="?post=<?=$key?>"><?=h($item['title'])?></a></article><?php endforeach?></section>
<?php endif?><script nonce="<?=$nonce?>">
if(location.hash==='#recovery'){
 const recovery=document.querySelector('#recovery details');
 if(recovery){recovery.open=true;document.querySelector('aside')?.scrollIntoView()}
}
const tracks=Array.from(document.querySelectorAll('audio'));
tracks.forEach((track,i)=>{
 track.onplay=()=>tracks.forEach(other=>{if(track!==other)other.pause()});
 track.onended=()=>{if(tracks[i+1])tracks[i+1].play().catch(()=>{})};
});
</script></html>
