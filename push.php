<?php
declare(strict_types=1);
if(!defined('APG_PUSH')&&PHP_SAPI!=='cli'&&isset($_GET['timer'])){
 header('Content-Type: text/plain; charset=UTF-8');
 header('Cache-Control: no-store');
 $last=(int)@file_get_contents(dirname(__DIR__).'/.apg-content/push-timer.stamp');
 $root=dirname(__DIR__).'/.apg-content/backups';
 $day=gmdate('Y-m-d');
 $manifest="$root/site-$day/manifest.sha256.json";
 if($last>time()-360&&is_file($manifest)&&@file_get_contents("$root/verified-day")===$day.' '.@hash_file('sha256',$manifest))header('X-APG-Scheduled-Checks: passed');
 exit($last>time()-360?'Scheduled check completed within the past six minutes.':'No scheduled check recorded in the past six minutes.');
}
// Keep subscription endpoints and VAPID keys outside both the site and member exports.
if(!defined('APG_PUSH') && PHP_SAPI!=='cli'){http_response_code(404);exit;}
function pushStore(){
 static $db;
 if($db)return $db;
 $db=new PDO('sqlite:'.dirname(__DIR__).'/.apg-content/push.sqlite');
 $db->exec('PRAGMA busy_timeout=2500;
 CREATE TABLE IF NOT EXISTS signing(id INTEGER PRIMARY KEY,pem TEXT);
 CREATE TABLE IF NOT EXISTS devices(endpoint TEXT PRIMARY KEY,uid INTEGER,epoch INTEGER,device TEXT,stamp INTEGER,retry INTEGER DEFAULT 0);
 CREATE INDEX IF NOT EXISTS owner ON devices(uid);');
 return $db;
}
function pushQuery($sql,...$args){
 $q=pushStore()->prepare($sql);$q->execute($args);return $q;
}
function push64($s){return rtrim(strtr(base64_encode($s),'+/','-_'),'=');}
function pushKeys(){
 static $keys;
 if($keys)return $keys;
 $sql='SELECT pem FROM signing WHERE id=1';
 $pem=pushQuery($sql)->fetchColumn();
 if(!$pem){
   $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
   if(!$key||!openssl_pkey_export($key,$pem))throw new RuntimeException();
   pushQuery('INSERT OR IGNORE INTO signing VALUES(1,?)',$pem);
   $pem=pushQuery($sql)->fetchColumn();
 }
 $key=openssl_pkey_get_private($pem);
 $ec=openssl_pkey_get_details($key)['ec'];
 return $keys=[$key,push64(chr(4).str_pad($ec['x'],32,chr(0),STR_PAD_LEFT).str_pad($ec['y'],32,chr(0),STR_PAD_LEFT))];
}
function pushOrigin($url){
 if(!is_string($url)||strlen($url)>3000||!preg_match('~^https://(web\.push\.apple\.com|fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9.-]+\.notify\.windows\.com)/[A-Za-z0-9_./:?=&%+-]+$~D',$url,$m))return null;
 return 'https://'.$m[1];
}
function pushAuth($origin){
 [$key,$public]=pushKeys();
 $jwt=push64('{"typ":"JWT","alg":"ES256"}').'.'.push64(json_encode(['aud'=>$origin,'exp'=>time()+3600,'sub'=>'mailto:contact@apostlepaulgospel.online']));
 if(!openssl_sign($jwt,$der,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException();
 // ES256 JWT signatures use fixed-width R and S, unlike OpenSSL's DER.
 $pos=2;$sig='';
 foreach([1,2] as $i){
   if(ord($der[$pos++])!==2)throw new RuntimeException();
   $len=ord($der[$pos++]);$sig.=str_pad(ltrim(substr($der,$pos,$len),chr(0)),32,chr(0),STR_PAD_LEFT);$pos+=$len;
 }
 return 'Authorization: vapid t='.$jwt.'.'.push64($sig).', k='.$public;
}
function pushSend($url){
 if(!($origin=pushOrigin($url)))return 410;
 $c=curl_init($url);
 curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'',CURLOPT_HTTPHEADER=>[pushAuth($origin),'TTL: 1800','Content-Length: 0','Content-Type:','Topic: apg-updates'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,CURLOPT_WRITEFUNCTION=>static fn($c,$s)=>strlen($s)]);
 curl_exec($c);return curl_getinfo($c,CURLINFO_RESPONSE_CODE);
}
function pushApi($uid,$epoch,$csrf){
 header('Content-Type: application/json');header('Cache-Control: no-store');
 if(!$uid)exit('{"login":true}');
 try{
   if(!function_exists('curl_init'))throw new RuntimeException();
   $device=$_SESSION['pushDevice']??=bin2hex(random_bytes(24));
   if($_SERVER['REQUEST_METHOD']==='GET')exit(json_encode(['key'=>pushKeys()[1],'csrf'=>$csrf,'active'=>(bool)pushQuery('SELECT 1 FROM devices WHERE device=? AND uid=? AND epoch=?',$device,$uid,$epoch)->fetchColumn()]));
   if(!hash_equals($csrf,$_SERVER['HTTP_X_CSRF']??'')){http_response_code(403);exit('{}');}
   $op=$_POST['op']??'';
   if($op==='off'){pushQuery('DELETE FROM devices WHERE device=?',$device);exit('{"ok":true}');}
   if($op==='on'){
     $url=$_POST['endpoint']??'';
     if(!pushOrigin($url))exit('{"unsupported":true}');
     if(pushQuery('SELECT count(*) FROM devices WHERE uid=? AND device<>?',$uid,$device)->fetchColumn()>=12)throw new RuntimeException();
     pushStore()->beginTransaction();
     pushQuery('DELETE FROM devices WHERE device=?',$device);
     pushQuery('INSERT OR REPLACE INTO devices(endpoint,uid,epoch,device,stamp) VALUES(?,?,?,?,?)',$url,$uid,$epoch,$device,time());
     pushStore()->commit();exit('{"ok":true}');
   }
   if($op==='test'){
     $url=pushQuery('SELECT endpoint FROM devices WHERE uid=? AND device=? AND epoch=?',$uid,$device,$epoch)->fetchColumn();
     if(!$url||time()-($_SESSION['pushTest']??0)<30)exit('{"wait":true}');
     $_SESSION['pushTest']=time();$status=pushSend($url);
     exit(json_encode(['ok'=>$status>=200&&$status<300]));
   }
 }catch(Throwable $e){http_response_code(503);}
 exit('{}');
}
function pushRun(){
 $accepted=0;$retry=0;$expired=0;
 $dir=dirname(__DIR__).'/.apg-content';
 if(!is_file("$dir/push.sqlite"))return 'No subscriptions yet';
 $lock=fopen("$dir/push.lock",'c');
 if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return 'Another check is running';
 $db=new PDO("sqlite:$dir/community.sqlite");
 $now=time();$latest=0;
 foreach(glob("$dir/*.json") as $f){
   if(!preg_match('/^[a-f0-9]{32}$/D',basename($f,'.json')))continue;
   $p=json_decode(file_get_contents($f),true);
   if(!empty($p['live'])&&$p['date']<=$now)$latest=max($latest,(int)$p['date']);
 }
 if($db->query("SELECT 1 FROM sqlite_master WHERE name='calendar_items'")->fetchColumn()){
   foreach($db->query("SELECT * FROM calendar_items WHERE visible=1 AND finish>$now AND (kind<>'Announcement' OR start<=$now)") as $e){
     $start=(int)$e['start'];
     $due=$start<=$now?$start:0;
     // Match the notification centre's upcoming and live phases.
     if($start>$now&&$start-$now<=900&&in_array($e['kind'],['Event','Broadcast'],true)){
       $due=$start-900;
     }
     $latest=max($latest,(int)$e['changed'],$due);
   }
 }
 $personal=$db->prepare('SELECT max(t) FROM (SELECT max(stamp) t FROM notices WHERE uid=? AND opened=0 UNION ALL SELECT max(stamp) FROM letters WHERE dst=? AND opened=0)');
 $member=$db->prepare('SELECT coalesce(s.version,0) FROM members m LEFT JOIN safeguards s ON m.id=s.uid WHERE m.id=? AND coalesce(s.blocked,0)=0');
 $until=microtime(true)+8;
 foreach(pushQuery('SELECT * FROM devices WHERE retry<=? ORDER BY stamp',$now)->fetchAll(PDO::FETCH_ASSOC) as $d){
   $url=$d['endpoint'];$id=$d['uid'];$member->execute([$id]);$epoch=$member->fetchColumn();$member->closeCursor();
   if($epoch===false||(int)$epoch!==(int)$d['epoch']){pushQuery('DELETE FROM devices WHERE endpoint=?',$url);continue;}
   $personal->execute([$id,$id]);$stamp=max($latest,(int)$personal->fetchColumn());$personal->closeCursor();
   if($stamp<=$d['stamp']||$stamp<$now-86400)continue;
   $status=pushSend($url);
   if(in_array($status,[404,410],true))pushQuery('DELETE FROM devices WHERE endpoint=?',$url);
   elseif($status>=200&&$status<300)pushQuery('UPDATE devices SET stamp=?,retry=0 WHERE endpoint=?',$stamp,$url);
   else pushQuery('UPDATE devices SET retry=? WHERE endpoint=?',$now+300,$url);
   if($status>=200&&$status<300)$accepted++;
   elseif(in_array($status,[404,410],true))$expired++;
   else $retry++;
   if(microtime(true)>$until)break;
 }
 return "Accepted $accepted, retry $retry, expired $expired";
}
function pushLater(){
 if(!is_file(dirname(__DIR__).'/.apg-content/push.sqlite'))return;
 register_shutdown_function(static function(){
   try{
     if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
     if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();
     elseif(function_exists('litespeed_finish_request'))litespeed_finish_request();
     pushRun();
   }catch(Throwable $e){error_log('APG push check failed');}
 });
}
if(PHP_SAPI==='cli'&&!defined('APG_PUSH')){
 umask(0077);
 $failed=false;
 try{
   $summary=pushRun();
   $checked=time();
   echo gmdate('c',$checked).' '.$summary.PHP_EOL;
   if($summary!=='Another check is running'){
     file_put_contents(dirname(__DIR__).'/.apg-content/push-timer.stamp',(string)$checked,LOCK_EX);
   }
 }catch(Throwable $e){fwrite(STDERR,"Scheduled alert check failed. Check PHP extensions and private storage.\n");$failed=true;}
 try{
   if(is_file(__DIR__.'/backup.php')){
     require_once __DIR__.'/backup.php';
     apgBackup(null,true);
   }
 }catch(Throwable $e){fwrite(STDERR,"Daily site backup failed. Check private storage.\n");$failed=true;}
 if($failed)exit(1);
}
