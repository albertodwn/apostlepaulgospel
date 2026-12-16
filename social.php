<?php
if(!defined('APG_COMMUNITY')){http_response_code(404);exit;}
$db->exec("CREATE TABLE IF NOT EXISTS stories(
 id INTEGER PRIMARY KEY,uid INTEGER,kind TEXT,body TEXT,photo BLOB,status INTEGER DEFAULT 0,stamp INTEGER);
 CREATE INDEX IF NOT EXISTS by_writer ON stories(uid,kind,status);
 CREATE INDEX IF NOT EXISTS by_state ON stories(status,kind,id);
 CREATE TABLE IF NOT EXISTS follows(src INTEGER,dst INTEGER,stamp INTEGER,PRIMARY KEY(src,dst));
 CREATE TABLE IF NOT EXISTS letters(id INTEGER PRIMARY KEY,src INTEGER,dst INTEGER,body TEXT,stamp INTEGER,opened INTEGER DEFAULT 0);
 CREATE INDEX IF NOT EXISTS mailbox ON letters(dst,src,opened);
 CREATE TABLE IF NOT EXISTS notices(id INTEGER PRIMARY KEY,uid INTEGER,body TEXT,stamp INTEGER,opened INTEGER DEFAULT 0);
 CREATE INDEX IF NOT EXISTS inbox ON notices(uid,opened);");
$kinds=['Post','Prayer request','Testimony'];
$mode=(string)($_GET['social']??'');
$who=(int)($_GET['person']??0);
$db->exec("CREATE TABLE IF NOT EXISTS answered(story INTEGER PRIMARY KEY,stamp INTEGER)");
$wallTabs=['open'=>'Open requests','answered'=>'Answered','testimonies'=>'Testimonies'];
if($uid)$wallTabs['mine']='My posts';
$wallTab=(string)($_GET['view']??'open');
if(!isset($wallTabs[$wallTab]))$wallTab='open';
if($mode==='wall')$db->exec('CREATE TABLE IF NOT EXISTS prayer_support(story INTEGER,uid INTEGER,PRIMARY KEY(story,uid))');
$queue=$mod&&$mode==='review';
function person($key){
 return one("SELECT s.id,s.uid,s.body,m.handle,m.avatar,length(s.photo) AS pic FROM stories s JOIN members m ON m.id=s.uid LEFT JOIN safeguards g ON g.uid=m.id WHERE s.uid=? AND s.kind='Profile' AND s.status=1 AND coalesce(g.blocked,0)=0",$key);
}
function notifyMember($key,$body){
 queryDb('INSERT INTO notices(uid,body,stamp) VALUES(?,?,?)',$key,$body,time());
}
function connected($a,$b){
 return $a&&$b&&$a!=$b&&person($a)&&person($b)&&one('SELECT src FROM follows WHERE src=? AND dst=?',$a,$b)&&one('SELECT src FROM follows WHERE src=? AND dst=?',$b,$a);
}
function picture($row,$profile=false,$admin=false){
 if(!$row['pic'])return;
 $url='community.php?social=image&amp;photo='.(int)$row['id'].($admin?'&amp;review=1':'');
 echo '<img loading="lazy" class="'.($profile?'portrait':'scene').'" src="'.$url.'" alt="'.($profile?'Profile picture':'Attached image').'">';
}
function socialText($value,$limit){
 if(!is_string($value)||trim($value)===''||strlen($value)>$limit*4||!preg_match('//u',$value))back('Please check the text length.');
 return trim($value);
}
function photoUpload(){
 $f=$_FILES['picture']??[];
 if(($f['error']??4)===4)return null;
 if($f['error']!==0||$f['size']>4194304||!function_exists('imagecreatefromstring'))back('Choose a JPG, PNG or WebP up to 4 MB, or post without a picture.');
 $info=@getimagesize($f['tmp_name']);
 if(!$info||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)||$info[0]*$info[1]>12500000)back('Use a JPG, PNG or WebP up to 12 megapixels.');
 $im=@imagecreatefromstring(file_get_contents($f['tmp_name']));
 if(!$im)back('Could not read this image.');
 $scale=min(1,1200/max($info[0],$info[1]));
 $res=imagescale($im,max(1,(int)($info[0]*$scale)),max(1,(int)($info[1]*$scale)));
 if(!$res)back('Choose a smaller picture.');
 ob_start();imagejpeg($res,null,82);$bytes=ob_get_clean();
 if(!$bytes)back('Could not prepare the picture.');
 return $bytes;
}
$db->exec("CREATE TABLE IF NOT EXISTS availability(uid INTEGER PRIMARY KEY,stamp INTEGER);
 CREATE TABLE IF NOT EXISTS recordings(letter INTEGER PRIMARY KEY,mime TEXT,clip BLOB);
 CREATE TABLE IF NOT EXISTS praise(story INTEGER,uid INTEGER,PRIMARY KEY(story,uid));
 CREATE TABLE IF NOT EXISTS responses(id INTEGER PRIMARY KEY,story INTEGER,uid INTEGER,body TEXT,status INTEGER DEFAULT 0,stamp INTEGER);
 CREATE INDEX IF NOT EXISTS response_order ON responses(story,status,id);");
function visibleStory($id){
 $story=one("SELECT uid FROM stories WHERE id=? AND kind<>'Profile' AND status=1",$id);
 return $story&&person($story['uid'])?$story:null;
}
function conversation($uid,$who){
 return array_reverse(queryDb('SELECT l.id,l.src,l.body,l.stamp,r.letter FROM letters l LEFT JOIN recordings r ON r.letter=l.id WHERE (src=? AND dst=?) OR (src=? AND dst=?) ORDER BY l.id DESC LIMIT 50',$who,$uid,$uid,$who)->fetchAll());
}
function lastVisit($who){
 $seen=one('SELECT stamp FROM availability WHERE uid=?',$who);
 if(!$seen)return '';
 return time()-$seen['stamp']<70?'Online':'Last seen '.gmdate('j M, H:i',$seen['stamp']).' UTC';
}
function chatBubble($letter,$uid,$friend){?>
<article data-mid="<?=$letter['id']?>" class="<?=$letter['src']==$uid?'own':'other'?>"><small><?=$letter['src']==$uid?'You':'@'.h($friend)?> · <?=gmdate('j M H:i',$letter['stamp'])?> UTC</small>
<?php if($letter['letter']):?><audio controls preload="none" src="?social=voice&amp;clip=<?=$letter['id']?>"></audio><?php endif?>
<?php if($letter['body']!==''):?><p><?=h($letter['body'])?></p><?php endif?></article>
<?php }
if($mode==='voice'){
 $clip=(int)($_GET['clip']??0);
 $entry=one('SELECT src,dst FROM letters WHERE id=? AND (src=? OR dst=?)',$clip,$uid,$uid);
 if(!$uid||!$entry||!connected($entry['src'],$entry['dst'])){http_response_code(404);exit;}
 $rec=one('SELECT * FROM recordings WHERE letter=?',$clip);
 if(!$rec){http_response_code(404);exit;}
 $size=strlen($rec['clip']);$start=0;$end=$size-1;
 header('Content-Type: '.$rec['mime']);header('Accept-Ranges: bytes');
 if(preg_match('/^bytes=(\d+)-(\d*)$/D',$_SERVER['HTTP_RANGE']??'',$m)){
   $start=(int)$m[1];if($m[2]!=='')$end=min((int)$m[2],$end);
   if($start>$end){http_response_code(416);header("Content-Range: bytes */$size");exit;}
   http_response_code(206);header("Content-Range: bytes $start-$end/$size");
 }
 header('Content-Length: '.($end-$start+1));exit(substr($rec['clip'],$start,$end-$start+1));
}
if($mode==='pulse'){
 header('Content-Type: application/json');
 if(!$uid||$_SERVER['REQUEST_METHOD']!=='POST'||!hash_equals($csrf,$_POST['csrf']??'')){http_response_code(403);exit('{}');}
 session_write_close();
 queryDb('UPDATE availability SET stamp=? WHERE uid=? AND stamp<?',time(),$uid,time()-30);
 $counts=[];
 foreach(queryDb('SELECT l.src,count(*) AS n FROM letters l JOIN follows a ON a.src=l.src AND a.dst=l.dst JOIN follows b ON b.src=l.dst AND b.dst=l.src WHERE l.dst=? AND l.opened=0 GROUP BY l.src',$uid) as $row)$counts[$row['src']]=$row['n'];
 $out=['counts'=>$counts,'total'=>array_sum($counts),'alerts'=>one('SELECT count(*) AS n FROM notices WHERE uid=? AND opened=0',$uid)['n']];
 if(isset($_POST['alerts']))$out['items']=queryDb('SELECT body,opened FROM notices WHERE uid=? ORDER BY id DESC LIMIT 50',$uid)->fetchAll();
 if($who){
  $out['allowed']=connected($uid,$who);
  if($out['allowed']){
   $out['presence']=lastVisit($who);$out['html']='';
   $friend=person($who)['handle'];ob_start();
   foreach(conversation($uid,$who) as $letter)if($letter['id']>(int)($_POST['after']??0))chatBubble($letter,$uid,$friend);
   $out['html']=ob_get_clean();
  }
 }
 exit(json_encode($out));
}

if($mode==='image'){
 $row=one('SELECT uid,status,photo FROM stories WHERE id=?',(int)($_GET['photo']??0));
 if(!$row||!$row['photo']||(!$mod&&$uid!=$row['uid']&&($row['status']!=1||!person($row['uid'])))){http_response_code(404);exit;}
 header('Content-Type: image/jpeg');exit($row['photo']);
}
if($mode!==''){
 if(!in_array($mode,['wall','feed','profile','people','messages','alerts','review'],true)||($mode==='review'&&!$mod)||(!$uid&&!$queue&&in_array($mode,['messages','alerts'],true))){
   header('Location: community.php');exit;
 }
 $self='community.php?social='.$mode.($mode==='wall'?'&view='.$wallTab:'').($mode==='feed'&&in_array($_GET['kind']??'', $kinds,true)?'&kind='.urlencode($_GET['kind']):'').($mode==='feed'&&isset($_GET['story'])?'&story='.(int)$_GET['story']:'').($who?'&person='.$who:'').($queue?'&review=1':'');
}
if($mode!==''&&$_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($csrf,$_POST['csrf']??'')){http_response_code(403);exit('Refresh and try again.');}
 $action=$_POST['action']??'';
 $key=(int)($_POST['story']??0);
 if($queue&&in_array($action,['allowReply','removeReply'],true)){
   $reply=one('SELECT * FROM responses WHERE id=?',(int)($_POST['reply']??0));
   if(!$reply)back('Comment unavailable.');
   if($action==='allowReply'){
     $story=visibleStory($reply['story']);
     if(!$story||!person($reply['uid']))back('The post or profile is no longer public.');
     if(queryDb('UPDATE responses SET status=1 WHERE id=? AND status=0',$reply['id'])->rowCount()&&$story['uid']!=$reply['uid'])notifyMember($story['uid'],'A comment was approved on your community post.');
   }else queryDb('DELETE FROM responses WHERE id=?',$reply['id']);
   teamLog($action==='allowReply'?'Approved reply':'Removed reply',(string)$reply['id']);back('Comment review saved.');
 }
 if($mode==='wall'&&$uid&&$action==='prayed'){
   if(!visibleStory($key)||!one("SELECT id FROM stories WHERE id=? AND kind='Prayer request' AND status=1",$key))back('This request is unavailable.');
   if(isset($_POST['undo']))queryDb('DELETE FROM prayer_support WHERE story=? AND uid=?',$key,$uid);
   elseif(!one('SELECT 1 FROM answered WHERE story=?',$key))queryDb('INSERT OR IGNORE INTO prayer_support(story,uid) VALUES(?,?)',$key,$uid);
   $self.='#prayer-'.$key;
   back();
 }
 if($uid&&!$queue&&$action==='prayer'){
   if(one("SELECT id FROM stories WHERE uid=? AND id=? AND status=1 AND kind='Prayer request'",$uid,$key)){
    if(isset($_POST['answered']))queryDb('INSERT OR IGNORE INTO answered VALUES(?,?)',$key,time());
    else queryDb('DELETE FROM answered WHERE story=?',$key);
    if($mode==='wall')$self='community.php?social=wall&view='.(isset($_POST['answered'])?'answered':'open').'#prayer-'.$key;
    back('Prayer status updated.');
   }
   back('Request unavailable.');
 }
 if($uid&&!$queue&&$action==='presence'){
   if(isset($_POST['visible']))queryDb('INSERT OR REPLACE INTO availability VALUES(?,?)',$uid,time());
   else queryDb('DELETE FROM availability WHERE uid=?',$uid);
   back('Activity preference saved.');
 }
 if($uid&&!$queue&&in_array($action,['likeStory','respond'],true)){
   $target=visibleStory($key);
   if(!$target)back('Post unavailable.');
   if($action==='likeStory'){
    if(!queryDb('DELETE FROM praise WHERE story=? AND uid=?',$key,$uid)->rowCount())queryDb('INSERT OR IGNORE INTO praise VALUES(?,?)',$key,$uid);
    back();
   }
   if(!person($uid))back('An approved public profile is required to comment.');
   if(one('SELECT count(*) AS n FROM responses WHERE uid=? AND stamp>?',$uid,time()-3600)['n']>=20)back('Please try again later.');
   queryDb('INSERT INTO responses(story,uid,body,stamp) VALUES(?,?,?,?)',$key,$uid,socialText($_POST['body']??'',600),time());
   back('Comment sent for review.');
 }

 if($queue){
  if(!in_array($action,['approve','hide'],true))back();
  $db->exec('BEGIN IMMEDIATE');
  $s=one('SELECT uid,kind,status FROM stories WHERE id=?',$key);
  if(!$s||$s['status']<0||($action==='approve'&&($s['status']!=0||guard($s['uid'])['blocked']||($s['kind']!=='Profile'&&!person($s['uid']))))){
   $db->exec('ROLLBACK');back('This submission is no longer available for approval.');
  }
  $ok=$action==='approve';
  if($ok&&$s['kind']==='Profile')queryDb("UPDATE stories SET status=-1,photo=NULL,body='' WHERE uid=? AND kind='Profile' AND status=1",$s['uid']);
  if(!$ok&&$s['kind']==='Profile'&&$s['status']==1){
   queryDb('DELETE FROM follows WHERE src=? OR dst=?',$s['uid'],$s['uid']);
   queryDb("UPDATE stories SET status=0 WHERE uid=? AND kind<>'Profile' AND status=1",$s['uid']);
  }
  if($ok)queryDb('UPDATE stories SET status=1 WHERE id=?',$key);
  else queryDb("UPDATE stories SET status=-1,photo=NULL,body='' WHERE id=?",$key);
  notifyMember($s['uid'],$s['kind'].($ok?' approved.':' hidden by a moderator.'));
  $db->exec('COMMIT');teamLog($ok?'Approved submission':'Hid submission',(string)$key);back('Review saved.');
 }
 if(!$uid)back('Sign in to participate.');
 if($action==='submit'){
  $kind=$_POST['kind']??'';
  if($mode==='wall'){
   if(!in_array($kind,['Prayer request','Testimony'],true))back('Choose a prayer request or testimony.');
   $self='community.php?social=wall&view=mine';
  }
  if(!in_array($kind,[...$kinds,'Profile'],true)||empty($_POST['public']))back('Confirm that this can appear publicly.');
  if($kind!=='Profile'&&!person($uid))back('Publish a profile first.');
  if(one('SELECT count(*) AS n FROM stories WHERE uid=? AND stamp>?',$uid,time()-3600)['n']>=10)back('Please try again later.');
  if($kind==='Profile'&&one("SELECT id FROM stories WHERE kind='Profile' AND uid=? AND status=0",$uid))back('A profile is already waiting for review.');
  $body=socialText($_POST['body']??'', $kind==='Profile'?300:1500);
  $photo=photoUpload();
  $sql=$db->prepare('INSERT INTO stories(uid,kind,body,stamp,photo) VALUES(?,?,?,?,?)');
  foreach([$uid,$kind,$body,time()] as $n=>$value)$sql->bindValue($n+1,$value);
  $sql->bindValue(5,$photo,$photo===null?PDO::PARAM_NULL:PDO::PARAM_LOB);$sql->execute();
  back('Sent for review. Only you and the administrator can see this submission until approval.');
 }
 if($action==='withdraw'){
  if(one("SELECT id FROM stories WHERE id=? AND kind='Profile' AND status=1", $key))back('Use Make profile private to withdraw a published profile.');
  queryDb("UPDATE stories SET status=-1,photo=NULL,body='' WHERE id=? AND uid=?",$key,$uid);
  back('Withdrawn.');
 }
 if($action==='private'){
  $db->beginTransaction();
  queryDb("UPDATE stories SET status=-1,photo=NULL,body='' WHERE uid=? AND status>=0",$uid);
  queryDb('DELETE FROM follows WHERE src=? OR dst=?',$uid,$uid);
  $db->commit();$self='community.php?social=profile';back('Profile and social posts withdrawn. Follows cleared.');
 }
 if($action==='unfollow'){
  queryDb('DELETE FROM follows WHERE src=? AND dst=?',$uid,$who);back('Unfollowed.');
 }
 if($action==='follow'&&$who!==$uid&&person($uid)&&person($who)){
  if(queryDb('INSERT OR IGNORE INTO follows VALUES(?,?,?)',$uid,$who,time())->rowCount()){
   $msg='@'.$me['handle'].' followed you.';
   if(!one('SELECT id FROM notices WHERE uid=? AND body=? AND stamp>?',$who,$msg,time()-86400))notifyMember($who,$msg);
  }
  back('Following.');
 }
 if($action==='send'&&connected($uid,$who)){
  if(one('SELECT count(*) AS n FROM letters WHERE src=? AND stamp>?',$uid,time()-60)['n']>=10)back('Please wait a minute.');
  $file=$_FILES['voice']??[];$has=($file['error']??4)!==4;
  $body=trim($_POST['body']??'');
  if(!$has||$body!=='')$body=socialText($body,1000);
  if($has){
   if($file['error']!==0||!$file['size']||$file['size']>2097152)back('Choose an audio file up to 2 MB.');
   $type=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
   $mime=['audio/x-m4a'=>'audio/mp4','audio/mp4'=>'audio/mp4','video/mp4'=>'audio/mp4','audio/webm'=>'audio/webm','video/webm'=>'audio/webm','application/ogg'=>'audio/ogg','audio/ogg'=>'audio/ogg','audio/mpeg'=>'audio/mpeg'][$type]??null;
   if(!$mime)back('Use WebM, M4A, Ogg or MP3 audio.');
   if(one('SELECT count(*) AS n FROM recordings r JOIN letters l ON l.id=r.letter WHERE l.src=? AND l.stamp>?',$uid,time()-86400)['n']>=20)back('Daily voice limit reached.');
  }
  $db->beginTransaction();
  queryDb('INSERT INTO letters(src,dst,body,stamp) VALUES(?,?,?,?)',$uid,$who,$body,time());
  if($has){
   $st=$db->prepare('INSERT INTO recordings VALUES(?,?,?)');
   $st->bindValue(1,$db->lastInsertId());$st->bindValue(2,$mime);$st->bindValue(3,file_get_contents($file['tmp_name']),PDO::PARAM_LOB);$st->execute();
  }
  $db->commit();back('Message sent.');

 }
 if($action==='read')queryDb('UPDATE notices SET opened=1 WHERE uid=?',$uid);
 if($action==='readchat'&&connected($uid,$who))queryDb('UPDATE letters SET opened=1 WHERE dst=? AND src=?',$uid,$who);
 back();
}
function socialMenu(){
 global $uid,$mod,$mode,$csrf;
 if($mod){echo '<p><a href="?review=1&amp;social=review">Review profiles and community posts ('.(int)one("SELECT (SELECT count(*) FROM stories WHERE status=0)+(SELECT count(*) FROM responses WHERE status=0) AS n")['n'].')</a> · <a href="?review=1">Dashboard</a></p>';return;}
 echo '<nav class="socialNav"><a href="?social=feed">Feed</a><a href="?social=people">People</a>';
 if($uid){
  $n=one('SELECT count(*) AS n FROM notices WHERE uid=? AND opened=0',$uid)['n'];
  $unread=one("SELECT count(*) AS n FROM letters l JOIN follows a ON a.src=l.src AND a.dst=l.dst JOIN follows b ON b.dst=l.src AND b.src=l.dst WHERE l.dst=? AND l.opened=0",$uid)['n'];
  echo '<a href="?social=profile">Profile</a><a id="inbox" href="?social=messages">Messages'.($unread?' ('.$unread.')':'').'</a><a id="alerts" href="?social=alerts">🔔 Alerts'.($n?' ('.$n.')':'').'</a>';
 }else echo '<a href="community.php">Member access</a>';
 echo '</nav>';
 if($uid)echo '<small id="sync" role="status" data-check="'.h($csrf).'"></small>';
}
function composeStory($profile=false,$wallType=''){
 global $hidden,$kinds;?>
<section><h2><?=$profile?'Public profile':($wallType?:'Share with the community')?></h2>
<form method="post" enctype="multipart/form-data"><?=$hidden?>
<?php if($profile):?><input type="hidden" name="kind" value="Profile"><small>Submitting an update replaces the previous bio and photo after approval. Include a picture again to keep it.</small>
<?php elseif($wallType):?><input type="hidden" name="kind" value="<?=h($wallType)?>">
<?php else:?><label style="display:block;margin-bottom:12px">Type <select name="kind"><?php foreach($kinds as $kind):?><option <?=($_GET['kind']??'')===$kind?'selected':''?>><?=h($kind)?></option><?php endforeach?></select></label><?php endif?>
<label><?=$profile?'Short biography':'Your message'?><textarea name="body" rows="4" maxlength="<?=$profile?300:1500?>" required></textarea></label>
<label>Optional picture<input type="file" name="picture" accept="image/jpeg,image/png,image/webp"></label>
<small>JPG, PNG or WebP · up to 4 MB and 12 megapixels. Leave out personal details and other people’s private information.</small>
<p><label><input type="checkbox" name="public" value="1" required> I agree to share my username, text and any picture publicly after review.</label></p>
<button name="action" value="submit">Submit for review</button></form></section>
<?php }
function drawSocial(){
 global $mode,$uid,$hidden,$who,$queue,$kinds,$wallTabs,$wallTab;
 $mine=$uid?person($uid):false;
 if($mode==='alerts'){?>
<section><h2>Alerts</h2><small>Updates while this page is open. See publication replies in <a href="community.php#notifications">Notifications</a>.</small>
<div id="noticeList"><?php $notes=queryDb('SELECT body,opened FROM notices WHERE uid=? ORDER BY id DESC LIMIT 50',$uid)->fetchAll();
 if(!$notes)echo '<p>No alerts yet.</p>';
 foreach($notes as $n)echo '<p>'.($n['opened']?'':'● ').h($n['body']).'</p>';?>
</div><form method="post"><?=$hidden?><button name="action" value="read">Mark alerts read</button></form></section>
<?php return;}
 if($mode==='messages'){?>
<section><h2>Messages</h2><small>Messaging is available to mutual followers. Messages are stored on the server and included in private backups. They are not end-to-end encrypted.</small>
<?php $friends=queryDb("SELECT a.dst FROM follows a JOIN follows b ON a.src=b.dst AND a.dst=b.src WHERE a.src=?",$uid);
 $found=false;
 foreach($friends as $f){$friend=person($f['dst']);if(!$friend||!$mine)continue;$found=true;
 $count=one("SELECT count(*) AS n FROM letters WHERE src=? AND dst=? AND opened=0",$friend['uid'],$uid)['n'];?>
<p><a href="?social=messages&amp;person=<?=$friend['uid']?>">@<?=h($friend['handle'])?></a> <span data-count="<?=$friend['uid']?>"><?=$count?$count.' new':''?></span></p>
<?php }if(!$found)echo '<p>No mutual follows yet. <a href="?social=people">Find people</a></p>';?></section>
<?php if(connected($uid,$who)):?>
<section id="room" data-peer="<?=$who?>"><h2>@<?=h(person($who)['handle'])?></h2>
<small id="presence"><?=h(lastVisit($who))?></small>
<div id="stream" aria-live="polite">
<?php $friend=person($who)['handle'];foreach(conversation($uid,$who) as $letter)chatBubble($letter,$uid,$friend);?>
</div>
<form method="post"><?=$hidden?><button class="muted" name="action" value="readchat">Mark conversation read</button></form>
<form id="sendForm" method="post" enctype="multipart/form-data"><?=$hidden?><label>Private message<textarea name="body" rows="2" maxlength="1000"></textarea></label>
<button type="button" id="record" hidden>Record voice</button>
<audio id="listen" controls hidden></audio>
<label>Voice clip · up to 2 MB<input id="clip" type="file" name="voice" accept="audio/webm,audio/mp4,audio/ogg,audio/mpeg,.m4a"></label>
<small id="micStatus" role="status">Write a message or attach a voice clip.</small>
<button name="action" value="send">Send message</button></form>
<a href="?social=profile&amp;person=<?=$who?>">View profile or unfollow</a></section>
<?php endif;return;}
 if($mode==='people'){?>
<section><h2>People</h2><form method="get"><input type="hidden" name="social" value="people"><label>Find a public profile<input type="search" name="q" value="<?=h($_GET['q']??'')?>" maxlength="24"></label><button>Search</button></form>
<?php $seen=false;
 foreach(queryDb("SELECT s.uid FROM stories s JOIN members m ON m.id=s.uid WHERE kind='Profile' AND status=1 AND instr(m.handle,lower(?))>0 ORDER BY s.id DESC LIMIT 100",trim($_GET['q']??'')) as $f){
 $p=person($f['uid']);if(!$p)continue;$seen=true;?>
<article><?php picture($p,true)?><a href="?social=profile&amp;person=<?=$p['uid']?>">@<?=h($p['handle'])?></a><p><?=h($p['body'])?></p></article>
<?php }if(!$seen)echo '<p>No matching public profiles yet.</p>';?></section>
<?php return;}
 if($mode==='profile'){
  $person=$who?:$uid;$p=person($person);
  if($p){?>
<section><?php picture($p,true)?><h2>@<?=h($p['handle'])?></h2><p><?=h($p['body'])?></p>
<small><?=one('SELECT count(*) AS n FROM follows WHERE dst=?',$person)['n']?> followers · <?=one('SELECT count(*) AS n FROM follows WHERE src=?',$person)['n']?> following</small>
<?php if($mine&&$uid!=$person):
 $following=one('SELECT src FROM follows WHERE src=? AND dst=?',$uid,$person);?>
<form method="post"><?=$hidden?><button name="action" value="<?=$following?'unfollow':'follow'?>"><?=$following?'Unfollow':'Follow'?></button></form>
<?php if(connected($uid,$person)):?><a href="?social=messages&amp;person=<?=$person?>">Message</a><?php endif;endif?></section>
<?php }elseif(!$uid||$person!=$uid){echo '<section>Profile unavailable.</section>';return;}
  if($uid&&$person==$uid){?>
<details><summary>Activity privacy</summary><form method="post"><?=$hidden?><label><input name="visible" type="checkbox" value="1" <?=one('SELECT uid FROM availability WHERE uid=?',$uid)?'checked':''?>> Show my online status and last seen time to mutual followers in chat</label><button name="action" value="presence">Save preference</button></form></details>
<?php
   if(!$mine)echo '<p>Your profile is private until you submit it and an administrator approves it.</p>';
   echo '<details><summary>'.($mine?'Update profile':'Create public profile').'</summary>';composeStory(true);echo '</details>';
   if($mine){?>
<details><summary>Make profile private</summary><form method="post"><?=$hidden?><p>This withdraws all your social posts, removes your profile and clears follows. Publication comments and stored messages remain.</p><button name="action" value="private">Withdraw profile and posts</button></form></details>
<?php }
  }
 }
 if($mode==='wall'){?>
<section style="background:#112340;color:#fff9ec">
<small style="color:#f1c57f">GALATIANS 6:2 · KJV</small>
<h2>Prayer wall</h2>
<p>Bear ye one another’s burdens, and so fulfil the law of Christ.</p>
<nav style="justify-content:flex-start" aria-label="Prayer wall">
<?php foreach($wallTabs as $value=>$label):?>
<a href="?social=wall&amp;view=<?=$value?>" <?=$wallTab===$value?'aria-current="page"':''?> style="padding:9px 14px;border-radius:24px;text-decoration:none;border:1px solid #d5aa67;<?=$wallTab===$value?'background:#f1c57f;color:#112340':'color:#fff9ec'?>"><?=$label?></a>
<?php endforeach?></nav></section>
<?php if($mine):?>
<details><summary>Request prayer</summary><?php composeStory(false,'Prayer request')?></details>
<details><summary>Share a testimony</summary><?php composeStory(false,'Testimony')?></details>
<?php elseif($uid):?><p><a href="?social=profile">Set up a public profile</a> to submit a request or testimony after profile approval.</p>
<?php else:?><p><a href="community.php">Sign in</a> to pray with others or share a request or testimony.</p><?php endif?>
<small>Only the total number of people who prayed is public. Requests and testimonies appear after review.</small>
<?php }
 if($mode==='feed'){?>
<section><h2><?=['Prayer request'=>'Prayer requests','Testimony'=>'Testimony gallery'][$_GET['kind']??'']??'Community feed'?></h2>
<nav><a href="?social=feed">All posts</a><a href="?social=feed&amp;kind=Prayer%20request">Prayer requests</a><a href="?social=wall">Prayer wall</a><a href="?social=feed&amp;kind=Testimony">Testimonies</a></nav>
<?php if($mine):?><details><summary>Write a post, prayer request or testimony</summary><?php composeStory();?></details>
<?php elseif($uid):?><a href="?social=profile">Create a public profile to post</a><?php else:?><a href="community.php">Sign in to participate</a><?php endif?>
<form method="get"><input type="hidden" name="social" value="feed"><label>Show <select name="kind"><option value="">All posts</option><?php foreach($kinds as $kind):?><option <?=($_GET['kind']??'')===$kind?'selected':''?>><?=h($kind)?></option><?php endforeach?></select></label> <button>Filter</button></form></section>
<?php }
 $select="SELECT s.id,s.uid,s.status,s.kind,s.body,s.stamp,length(s.photo) AS pic,m.handle FROM stories s JOIN members m ON s.uid=m.id ";
 if($queue){
  echo '<h2>Community comments</h2>';
  foreach(queryDb('SELECT r.*,m.handle FROM responses r JOIN members m ON r.uid=m.id ORDER BY r.status,r.id DESC') as $r){
   if(!visibleStory($r['story']))continue;?>
<section><small><?=$r['status']?'Published':'Pending'?> · @<?=h($r['handle'])?></small><a href="?social=feed&amp;story=<?=$r['story']?>">View post</a><p><?=h($r['body'])?></p>
<form method="post"><?=$hidden?><input type="hidden" name="reply" value="<?=$r['id']?>"><?php if(!$r['status']):?><button name="action" value="allowReply">Approve</button><?php endif?><button class="muted" name="action" value="removeReply">Remove comment</button></form></section>
<?php }
  echo '<h2>Profile and post review</h2>';
  $results=queryDb($select." WHERE status>=0 ORDER BY status,s.id DESC");
 }elseif($mode==='wall'){
  $where=match($wallTab){
   'mine'=>"s.uid=? AND s.status>=0 AND s.kind IN ('Prayer request','Testimony')",
   'testimonies'=>"s.kind='Testimony'",
   'answered'=>"s.kind='Prayer request' AND a.story IS NOT NULL",
   default=>"s.kind='Prayer request' AND a.story IS NULL"
  };
  $sql=$select." LEFT JOIN answered a ON s.id=a.story WHERE ".$where;
  if($wallTab!=='mine')$sql.=" AND s.status=1 AND EXISTS(SELECT 1 FROM stories p WHERE p.uid=s.uid AND p.kind='Profile' AND p.status=1) AND NOT EXISTS(SELECT 1 FROM safeguards g WHERE g.uid=s.uid AND g.blocked=1)";
  $sql.=$wallTab==='answered'?' ORDER BY a.stamp DESC,s.id DESC':' ORDER BY s.id DESC';
  $results=$wallTab==='mine'?queryDb($sql,$uid):queryDb($sql);
 }elseif($mode==='profile'&&$uid==$person){
  echo '<h2>My submissions</h2>';
  $results=queryDb($select." WHERE uid=? AND status>=0 ORDER BY s.id DESC",$uid);
 }else{
  $filter=$mode==='feed'?($_GET['kind']??''):'';
  $results=queryDb($select." WHERE status=1 AND kind<>'Profile' AND (?='' OR kind=?) AND (?='' OR uid=?) ORDER BY s.id DESC",$filter,$filter,$mode==='profile'?'yes':'',$person??0);
 }
 $gallery=($filter??'')==='Testimony';
 if($gallery)echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:16px;align-items:start">';
 $n=0;
 foreach($results as $story){
  if(!$queue&&$mode==='feed'&&(!person($story['uid'])||(isset($_GET['story'])&&(int)$_GET['story']!=$story['id'])))continue;
  $n++;?>
<section class="story" id="prayer-<?=$story['id']?>" style="scroll-margin-top:140px"><small><?=h($story['kind'])?> · <?=$story['status']?'Published':'Pending review'?> · <?=gmdate('j M Y',$story['stamp'])?></small>
<h3><a href="?social=profile&amp;person=<?=$story['uid']?>">@<?=h($story['handle'])?></a></h3>
<?php if($story['kind']==='Prayer request'&&$story['status']):
$answered=one('SELECT stamp FROM answered WHERE story=?',$story['id']);?>
<b><?=$answered?'Answered prayer':'Prayer requested'?></b>
<?php if($story['uid']==$uid&&!$queue):?><form method="post"><?=$hidden?><input type="hidden" name="story" value="<?=$story['id']?>"><input type="hidden" name="action" value="prayer"><?php if(!$answered):?><input type="hidden" name="answered" value="1"><?php endif?><button class="muted"><?=$answered?'Reopen request':'Mark as answered'?></button></form><?php endif;endif?>
<?php picture($story,$story['kind']==='Profile',$queue)?><p><?=h($story['body'])?></p>
<?php if(!$queue&&$story['status']&&$story['kind']!=='Profile'):
 if($mode==='wall'&&$story['kind']==='Prayer request'){
  $support=one('SELECT count(*) AS total, max(uid=?) AS joined FROM prayer_support WHERE story=?',$uid,$story['id']);?>
<form method="post" class="actions"><?=$hidden?><input type="hidden" name="story" value="<?=$story['id']?>">
<?php if($uid&&(!$answered||$support['joined'])):?>
<?php if($support['joined']):?><input type="hidden" name="undo" value="1"><?php endif?>
<button name="action" value="prayed" aria-pressed="<?=$support['joined']?'true':'false'?>"><?=$support['joined']?'Prayed ✓ · Undo':'I prayed'?></button>
<?php endif?><small><?=$support['total']?> <?=$support['total']==1?'person':'people'?> prayed</small></form>
<?php }
 $sid=(int)$story['id'];$likes=one('SELECT count(*) AS n FROM praise WHERE story=?',$sid)['n'];
 $liked=$uid&&one('SELECT uid FROM praise WHERE uid=? AND story=?',$uid,$sid);
 $replies=queryDb("SELECT r.body,m.handle FROM responses r JOIN members m ON m.id=r.uid JOIN stories p ON p.uid=r.uid AND p.kind='Profile' AND p.status=1 LEFT JOIN safeguards g ON g.uid=r.uid WHERE r.story=? AND r.status=1 AND coalesce(g.blocked,0)=0 ORDER BY r.id",$sid)->fetchAll();?>
<form method="post" class="actions"><?=$hidden?><input type="hidden" name="story" value="<?=$sid?>">
<?php if($uid):?><button name="action" value="likeStory" aria-pressed="<?=$liked?'true':'false'?>"><?=$liked?'♥ Unlike':'♡ Like'?> · <?=$likes?></button><?php else:?><a href="community.php"><?=$likes?> likes</a><?php endif?>
<button type="button" class="share" data-id="<?=$sid?>">Share ↗</button></form>
<details><summary>Comments (<?=count($replies)?>)</summary>
<?php foreach($replies as $r):?><article><b>@<?=h($r['handle'])?></b><p><?=h($r['body'])?></p></article><?php endforeach?>
<?php if($mine):?><form method="post"><?=$hidden?><input type="hidden" name="story" value="<?=$sid?>"><label>Public comment<textarea rows="3" name="body" required maxlength="600"></textarea></label><button name="action" value="respond">Submit for review</button></form>
<?php else:?><small>Join with an approved public profile to comment.</small><?php endif?></details>
<?php endif?>
<?php if($queue||($story['uid']==$uid&&($story['kind']!=='Profile'||!$story['status']))):?>
<form method="post"><?=$hidden?><input type="hidden" name="story" value="<?=$story['id']?>">
<?php if($queue):?><?php if(!$story['status']):?><button name="action" value="approve">Approve</button><?php endif?>
<details><summary>Remove submission</summary><p>This clears the text and image. Removing a profile also hides its posts.</p><button name="action" value="hide" class="muted">Confirm removal</button></details>
<?php else:?><details><summary>Withdraw</summary><p>This removes your submission and its picture.</p><button name="action" value="withdraw" class="muted">Confirm withdrawal</button></details><?php endif?></form>
<?php endif?></section>
<?php }
 if(!$n&&$mode==='wall'){
  $empty=['open'=>'No open requests yet.','answered'=>'Answered prayers will appear here when authors mark their requests as answered.','testimonies'=>'No approved testimonies yet.','mine'=>'Your prayer requests and testimonies will appear here, including ones awaiting review.'];
  echo '<section>'.$empty[$wallTab].'</section>';
 }elseif(!$n)echo '<section>No submissions here yet.</section>';
 if($gallery)echo '</div>';
}
