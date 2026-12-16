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
if($mode==='image'){
 $row=one('SELECT uid,status,photo FROM stories WHERE id=?',(int)($_GET['photo']??0));
 if(!$row||!$row['photo']||(!$mod&&$uid!=$row['uid']&&($row['status']!=1||!person($row['uid'])))){http_response_code(404);exit;}
 header('Content-Type: image/jpeg');exit($row['photo']);
}
if($mode!==''){
 if(!in_array($mode,['feed','profile','people','messages','alerts','review'],true)||($mode==='review'&&!$mod)||(!$uid&&!$queue&&in_array($mode,['messages','alerts'],true))){
   header('Location: community.php');exit;
 }
 $self='community.php?social='.$mode.($who?'&person='.$who:'').($queue?'&review=1':'');
}
if($mode!==''&&$_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($csrf,$_POST['csrf']??'')){http_response_code(403);exit('Refresh and try again.');}
 $action=$_POST['action']??'';
 $key=(int)($_POST['story']??0);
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
  $db->exec('COMMIT');back('Review saved.');
 }
 if(!$uid)back('Sign in to participate.');
 if($action==='submit'){
  $kind=$_POST['kind']??'';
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
  queryDb('INSERT INTO letters(src,dst,body,stamp) VALUES(?,?,?,?)',$uid,$who,socialText($_POST['body']??'',1000),time());back('Message sent.');
 }
 if($action==='read')queryDb('UPDATE notices SET opened=1 WHERE uid=?',$uid);
 if($action==='readchat'&&connected($uid,$who))queryDb('UPDATE letters SET opened=1 WHERE dst=? AND src=?',$uid,$who);
 back();
}
function socialMenu(){
 global $uid,$mod,$mode;
 if($mod){echo '<p><a href="?review=1&amp;social=review">Review profiles and community posts ('.(int)one("SELECT count(*) AS n FROM stories WHERE status=0")['n'].')</a> · <a href="?review=1">Dashboard</a></p>';return;}
 echo '<nav class="socialNav"><a href="?social=feed">Feed</a><a href="?social=people">People</a>';
 if($uid){
  $n=one('SELECT count(*) AS n FROM notices WHERE uid=? AND opened=0',$uid)['n'];
  $unread=one("SELECT count(*) AS n FROM letters l JOIN follows a ON a.src=l.src AND a.dst=l.dst JOIN follows b ON b.dst=l.src AND b.src=l.dst WHERE l.dst=? AND l.opened=0",$uid)['n'];
  echo '<a href="?social=profile">Profile</a><a href="?social=messages">Messages'.($unread?' ('.$unread.')':'').'</a><a href="?social=alerts">🔔 Alerts'.($n?' ('.$n.')':'').'</a>';
 }else echo '<a href="community.php">Member access</a>';
 echo '</nav>';
}
function composeStory($profile=false){
 global $hidden,$kinds;?>
<section><h2><?=$profile?'Public profile':'Share with the community'?></h2>
<form method="post" enctype="multipart/form-data"><?=$hidden?>
<?php if($profile):?><input type="hidden" name="kind" value="Profile"><small>Submitting an update replaces the previous bio and photo after approval. Include a picture again to keep it.</small>
<?php else:?><label style="display:block;margin-bottom:12px">Type <select name="kind"><?php foreach($kinds as $kind):?><option><?=h($kind)?></option><?php endforeach?></select></label><?php endif?>
<label><?=$profile?'Short biography':'Your message'?><textarea name="body" rows="4" maxlength="<?=$profile?300:1500?>" required></textarea></label>
<label>Optional picture<input type="file" name="picture" accept="image/jpeg,image/png,image/webp"></label>
<small>JPG, PNG or WebP · up to 4 MB and 12 megapixels. Leave out personal details and other people’s private information.</small>
<p><label><input type="checkbox" name="public" value="1" required> I agree to share my username, text and any picture publicly after review.</label></p>
<button name="action" value="submit">Submit for review</button></form></section>
<?php }
function drawSocial(){
 global $mode,$uid,$hidden,$who,$queue,$kinds;
 $mine=$uid?person($uid):false;
 if($mode==='alerts'){?>
<section><h2>Alerts</h2><small>Updates on each visit. See publication replies in <a href="community.php#notifications">Notifications</a>.</small>
<?php $notes=queryDb('SELECT body,opened FROM notices WHERE uid=? ORDER BY id DESC LIMIT 50',$uid)->fetchAll();
 if(!$notes)echo '<p>No alerts yet.</p>';
 foreach($notes as $n)echo '<p>'.($n['opened']?'':'● ').h($n['body']).'</p>';?>
<form method="post"><?=$hidden?><button name="action" value="read">Mark alerts read</button></form></section>
<?php return;}
 if($mode==='messages'){?>
<section><h2>Messages</h2><small>Messaging is available to mutual followers. Messages are stored on the server and included in private backups. They are not end-to-end encrypted.</small>
<?php $friends=queryDb("SELECT a.dst FROM follows a JOIN follows b ON a.src=b.dst AND a.dst=b.src WHERE a.src=?",$uid);
 $found=false;
 foreach($friends as $f){$friend=person($f['dst']);if(!$friend||!$mine)continue;$found=true;
 $count=one("SELECT count(*) AS n FROM letters WHERE src=? AND dst=? AND opened=0",$friend['uid'],$uid)['n'];?>
<p><a href="?social=messages&amp;person=<?=$friend['uid']?>">@<?=h($friend['handle'])?></a> <?=$count?$count.' new':''?></p>
<?php }if(!$found)echo '<p>No mutual follows yet. <a href="?social=people">Find people</a></p>';?></section>
<?php if(connected($uid,$who)):?>
<section><h2>@<?=h(person($who)['handle'])?></h2>
<?php $letters=queryDb('SELECT * FROM letters WHERE (src=? AND dst=?) OR (src=? AND dst=?) ORDER BY id DESC LIMIT 50',$who,$uid,$uid,$who)->fetchAll();
 foreach(array_reverse($letters) as $letter):?>
<article><small><?=$letter['src']==$uid?'You':'@'.h(person($who)['handle'])?> · <?=gmdate('j M Y H:i',$letter['stamp'])?> UTC</small><p><?=h($letter['body'])?></p></article>
<?php endforeach?>
<form method="post"><?=$hidden?><button class="muted" name="action" value="readchat">Mark conversation read</button></form>
<form method="post"><?=$hidden?><label>Private message<textarea name="body" required maxlength="1000"></textarea></label><button name="action" value="send">Send message</button></form>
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
  if($uid&&$person==$uid){
   if(!$mine)echo '<p>Your profile is private until you submit it and an administrator approves it.</p>';
   echo '<details><summary>'.($mine?'Update profile':'Create public profile').'</summary>';composeStory(true);echo '</details>';
   if($mine){?>
<details><summary>Make profile private</summary><form method="post"><?=$hidden?><p>This withdraws all your social posts, removes your profile and clears follows. Publication comments and stored messages remain.</p><button name="action" value="private">Withdraw profile and posts</button></form></details>
<?php }
  }
 }
 if($mode==='feed'){?>
<section><h2>Community feed</h2>
<?php if($mine):?><details><summary>Write a post, prayer request or testimony</summary><?php composeStory();?></details>
<?php elseif($uid):?><a href="?social=profile">Create a public profile to post</a><?php else:?><a href="community.php">Sign in to participate</a><?php endif?>
<form method="get"><input type="hidden" name="social" value="feed"><label>Show <select name="kind"><option value="">All posts</option><?php foreach($kinds as $kind):?><option <?=($_GET['kind']??'')===$kind?'selected':''?>><?=h($kind)?></option><?php endforeach?></select></label> <button>Filter</button></form></section>
<?php }
 $select="SELECT s.id,s.uid,s.status,s.kind,s.body,s.stamp,length(s.photo) AS pic,m.handle FROM stories s JOIN members m ON s.uid=m.id ";
 if($queue){
  echo '<h2>Profile and post review</h2>';
  $results=queryDb($select." WHERE status>=0 ORDER BY status,s.id DESC");
 }elseif($mode==='profile'&&$uid==$person){
  echo '<h2>My submissions</h2>';
  $results=queryDb($select." WHERE uid=? AND status>=0 ORDER BY s.id DESC",$uid);
 }else{
  $filter=$mode==='feed'?($_GET['kind']??''):'';
  $results=queryDb($select." WHERE status=1 AND kind<>'Profile' AND (?='' OR kind=?) AND (?='' OR uid=?) ORDER BY s.id DESC",$filter,$filter,$mode==='profile'?'yes':'',$person??0);
 }
 $n=0;
 foreach($results as $story){
  if(!$queue&&$mode==='feed'&&!person($story['uid']))continue;
  $n++;?>
<section><small><?=h($story['kind'])?> · <?=$story['status']?'Published':'Pending review'?> · <?=gmdate('j M Y',$story['stamp'])?></small>
<h3><a href="?social=profile&amp;person=<?=$story['uid']?>">@<?=h($story['handle'])?></a></h3>
<?php picture($story,$story['kind']==='Profile',$queue)?><p><?=h($story['body'])?></p>
<?php if($queue||($story['uid']==$uid&&($story['kind']!=='Profile'||!$story['status']))):?>
<form method="post"><?=$hidden?><input type="hidden" name="story" value="<?=$story['id']?>">
<?php if($queue):?><?php if(!$story['status']):?><button name="action" value="approve">Approve</button><?php endif?>
<details><summary>Remove submission</summary><p>This clears the text and image. Removing a profile also hides its posts.</p><button name="action" value="hide" class="muted">Confirm removal</button></details>
<?php else:?><details><summary>Withdraw</summary><p>This removes your submission and its picture.</p><button name="action" value="withdraw" class="muted">Confirm withdrawal</button></details><?php endif?></form>
<?php endif?></section>
<?php }
 if(!$n)echo '<section>No submissions here yet.</section>';
}
