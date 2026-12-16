<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$nonce=bin2hex(random_bytes(16));
header("Content-Security-Policy: script-src 'nonce-$nonce'; media-src 'self'; default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: same-origin');
umask(0077);
$dir=dirname(__DIR__).'/.apg-content';
ini_set('session.use_strict_mode','1');
session_name('APGEditor');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict']);
$mod=isset($_GET['review'])&&is_file("$dir/admin.hash")&&($_SESSION['until']??0)>time();
$csrf=$_SESSION['communityToken']??=bin2hex(random_bytes(24));
$hidden='<input type="hidden" name="csrf" value="'.$csrf.'">';
function h($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function fail($msg){http_response_code(503);exit($msg);}
try {
 $db=new PDO('sqlite:'.$dir.'/community.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->exec("PRAGMA busy_timeout=4000;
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
if(!$me)$uid=0;else $_SESSION['memberExpiry']=time()+86400;
$posts=[];
foreach(glob("$dir/*.json") as $file){
 $row=json_decode(file_get_contents($file),true);
 if(!empty($row['live']))$posts[$row['id']]=$row;
}
uasort($posts,fn($a,$b)=>$b['date']<=>$a['date']);
$id=(string)($_GET['post']??'');
$post=$posts[$id]??null;
$self='community.php'.($mod?'?review=1':($post?'?post='.$id:''));
function back($msg=''){global $self;$_SESSION['notice']=$msg;header('Location: '.$self,true,303);exit;}
function linkPost($key){return './#post-'.$key;}
$avatars=['☀','✦','♫','✝','♥','☾','❀','♬'];
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($csrf,$_POST['csrf']??'')){http_response_code(403);exit('Refresh the page to continue.');}
 $action=$_POST['action']??'';
 if($mod&&in_array($action,['approve','hide'],true)){
  $nid=(int)($_POST['note']??0);
  $note=one('SELECT * FROM notes WHERE id=?',$nid);
  if(!$note||!isset($posts[$note['post']]))back('Post unavailable.');
  if($action==='approve'){
   if($note['parent']&&!one('SELECT id FROM notes WHERE id=? AND status=1',$note['parent']))back('The original comment is hidden.');
   queryDb('UPDATE notes SET status=1,stamp=? WHERE id=? AND status=0',time(),$nid);
  }else queryDb('UPDATE notes SET status=-1 WHERE id=? OR parent=?',$nid,$nid);
  back('Review saved.');
 }
 if($action==='logout'){
  unset($_SESSION['memberId'],$_SESSION['memberExpiry'],$_SESSION['communityToken']);
  session_regenerate_id(true);back('Signed out of Community.');
 }
 if(!$uid&&in_array($action,['register','login'],true)){
  $name=strtolower(trim($_POST['handle']??''));$pw=$_POST['password']??'';
  if(!preg_match('/^[a-z][a-z0-9_]{2,23}$/D',$name)||strlen($pw)<12||strlen($pw)>72)back('Check your username and password length.');
  $tag=hash('sha256',($_SERVER['REMOTE_ADDR']??'local').$action);
  queryDb('DELETE FROM attempts WHERE stamp<?',time()-600);
  if(one('SELECT count(*) AS n FROM attempts WHERE tag=?',$tag)['n']>=10)back('Please wait ten minutes before trying again.');
  queryDb('INSERT INTO attempts VALUES(?,?)',$tag,time());
  if($action==='register'){
   if(in_array($name,['admin','administrator','apostlepaulgospel','moderator','support'],true))back('Choose another username.');
   $new=queryDb('INSERT OR IGNORE INTO members(handle,hash) VALUES(?,?)',$name,password_hash($pw,PASSWORD_DEFAULT));
   if(!$new->rowCount())back('Choose another username.');
  }
  $user=one('SELECT * FROM members WHERE handle=?',$name);
  if(!$user||!password_verify($pw,$user['hash']))back('Check your sign-in details.');
  session_regenerate_id(true);unset($_SESSION['communityToken']);
  $_SESSION['memberId']=$user['id'];$_SESSION['memberExpiry']=time()+86400;back('Welcome, @'.$name);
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
<title>Community · Apostle Paul Gospel</title>
<style>
*{box-sizing:border-box}body{max-width:740px;margin:24px auto;padding:0 16px 50px;font:16px/1.5 system-ui;background:#faf7ef;color:#112340;overflow-wrap:anywhere}
h1,h2,h3{font:normal 32px/1.2 Georgia;margin:12px 0}h2{font-size:25px}h3{font-size:21px}a,summary{color:#825414;cursor:pointer}
header,section,aside{padding:20px;border:1px solid #d8d3c9;border-radius:18px;margin:18px 0;background:white}
header,aside{background:#112340;color:#fff9ec}header a,header small{color:#f1c57f}
button,input,textarea,select{font:inherit;padding:11px 14px;border:1px solid #c4b797;border-radius:12px;background:white;color:#112340;margin:6px 0}
input,textarea{width:100%;display:block}button{cursor:pointer;background:#112340;color:white;border:0}button:hover,button.active{background:#f1c57f;color:#112340}
small{display:block;color:#74572b}article{border-top:1px solid #ded6ca;padding:14px 0}p{white-space:pre-wrap}audio{width:100%}.reply{margin-left:20px}nav{display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px}
</style>
<nav><a href="./">← Apostle Paul Gospel</a><a href="<?=$mod?'panel.php':'community.php'?>"><?=$mod?'Publishing panel':'My community'?></a></nav>
<header><small>APOSTLE PAUL GOSPEL</small><h1><?=$mod?'Comment moderation':($post?h($post['title']):'Community')?></h1>
<?php if($post):?><a href="<?=linkPost($id)?>">Open <?=h($post['type'])?> ↗</a><?php elseif(!$mod):?><?=$me?'@'.h($me['handle']):'Save favourites and join the conversation.'?><?php endif?></header>
<?php if(!empty($_SESSION['notice'])){echo '<aside role="status">'.h($_SESSION['notice']).'</aside>';unset($_SESSION['notice']);}?>
<?php if($mod):?>
<p>Approve comments before they appear publicly. Hiding a comment also hides its replies.</p>
<?php $n=0;foreach(queryDb('SELECT notes.*,members.handle FROM notes JOIN members ON uid=members.id WHERE status>=0 ORDER BY status,notes.id DESC') as $note):
if(!isset($posts[$note['post']]))continue;$n++;?>
<section><small><?=$note['status']?'Published':'Awaiting review'?> · <?=h($posts[$note['post']]['title'])?></small>
<b>@<?=h($note['handle'])?></b><?=$note['parent']?' · Reply':''?><p><?=h($note['body'])?></p>
<form method="post"><?=$hidden?><input type="hidden" name="note" value="<?=$note['id']?>">
<?php if(!$note['status']):?><button name="action" value="approve">Approve</button><?php endif?>
<button name="action" value="hide">Hide</button></form></section>
<?php endforeach;if(!$n)echo '<p>No comments to review.</p>';?>
<?php elseif(!$me):?>
<section><h2>Member access</h2><p>Use a separate member account for Community. Your username and avatar appear beside approved comments.</p>
<form method="post"><?=$hidden?>
<label>Username<input name="handle" autocomplete="username" required pattern="[A-Za-z][A-Za-z0-9_]{2,23}" minlength="3" maxlength="24"></label>
<small>Start with a letter. Use 3–24 letters, numbers or underscores.</small>
<label>Password<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="current-password"></label>
<small>Use 12–72 bytes. Save your password. Email recovery is unavailable.</small>
<button name="action" value="login">Sign in</button> <button name="action" value="register">Create account</button></form></section>
<?php elseif(!$post):?>
<section><h2><?=h($me['avatar'])?> @<?=h($me['handle'])?></h2>
<form method="post"><?=$hidden?><label>Avatar <select name="avatar"><?php foreach($avatars as $icon):?><option <?=$me['avatar']===$icon?'selected':''?>><?=$icon?></option><?php endforeach?></select></label> <button name="action" value="avatar">Save avatar</button></form></section>
<section><h2>Notifications</h2>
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
<form method="post"><?=$hidden?><button name="action" value="logout">Sign out of Community</button></form>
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
const tracks=Array.from(document.querySelectorAll('audio'));
tracks.forEach((track,i)=>{
 track.onplay=()=>tracks.forEach(other=>{if(track!==other)other.pause()});
 track.onended=()=>{if(tracks[i+1])tracks[i+1].play().catch(()=>{})};
});
</script></html>
