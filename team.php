<?php
if(!defined('APG_TEAM')){http_response_code(404);exit;}
function teamDb(){
 static $db;
 if(!$db){
  $db=new PDO('sqlite:'.dirname(__DIR__).'/.apg-content/team.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $db->exec("PRAGMA busy_timeout=4000;
  CREATE TABLE IF NOT EXISTS staff(name TEXT PRIMARY KEY,role TEXT,hash TEXT,enabled INTEGER DEFAULT 1,version INTEGER DEFAULT 1);
  CREATE TABLE IF NOT EXISTS history(id INTEGER PRIMARY KEY,stamp INTEGER,actor TEXT,role TEXT,event TEXT,subject TEXT);
  CREATE TABLE IF NOT EXISTS failures(tag TEXT,stamp INTEGER);");
 }
 return $db;
}
function teamQuery($sql,...$params){
 $q=teamDb()->prepare($sql);$q->execute($params);return $q;
}
function teamCurrent(){
 if(!is_file(dirname(__DIR__).'/.apg-content/admin.hash'))return null;
 if(($_SESSION['until']??0)>time())return ['name'=>'owner','role'=>'Owner'];
 if(($_SESSION['staffUntil']??0)<=time())return null;
 return teamQuery('SELECT name,role FROM staff WHERE name=? AND version=? AND enabled=1',$_SESSION['staffName']??'',$_SESSION['staffVersion']??0)->fetch()?:null;
}
function teamLog($event,$subject=''){
 $actor=teamCurrent();
 if($actor)teamQuery('INSERT INTO history(stamp,actor,role,event,subject) VALUES(?,?,?,?,?)',time(),$actor['name'],$actor['role'],$event,$subject);
}
function staffLogin($name,$pw){
 $tag=hash('sha256',$_SERVER['REMOTE_ADDR']??'local');
 teamQuery('DELETE FROM failures WHERE stamp<?',time()-600);
 if(teamQuery('SELECT count(*) FROM failures WHERE tag=?',$tag)->fetchColumn()>=10)finish('Please wait ten minutes before trying again.');
 $user=teamQuery('SELECT * FROM staff WHERE name=? AND enabled=1',strtolower($name))->fetch();
 if(!$user||!password_verify($pw,$user['hash'])){
  teamQuery('INSERT INTO failures VALUES(?,?)',$tag,time());sleep(1);finish('Check your staff username and password.');
 }
 session_regenerate_id(true);unset($_SESSION['until'],$_SESSION['csrf'],$_SESSION['viewPost']);
 $_SESSION['staffName']=$user['name'];$_SESSION['staffVersion']=$user['version'];$_SESSION['staffUntil']=time()+3600;
 teamLog('Signed in');finish('Signed in.');
}
function teamManage($action){
 $name=strtolower(trim($_POST['name']??''));
 $role=$_POST['role']??'';
 $password=$_POST['newPassword']??'';
 if(!preg_match('/^[a-z][a-z0-9_]{2,23}$/D',$name)||in_array($name,['owner','admin','administrator'],true))finish('Use a unique staff username of 3–24 letters, numbers or underscores, starting with a letter.');
 if(!in_array($role,['Editor','Media manager','Moderator'],true))finish('Choose a staff role.');
 if(($action==='addStaff'||$password!=='')&&(strlen($password)<14||strlen($password)>72))finish('Use a password of 14–72 bytes.');
 if($action==='addStaff'){
  if(!teamQuery('INSERT OR IGNORE INTO staff(name,role,hash) VALUES(?,?,?)',$name,$role,password_hash($password,PASSWORD_DEFAULT))->rowCount())finish('That username is already in use.');
  teamLog('Created staff account',$name.' · '.$role);
 }else{
  $enabled=(int)isset($_POST['enabled']);
  if(!teamQuery('UPDATE staff SET role=?,enabled=?,hash=coalesce(?,hash),version=version+1 WHERE name=?',$role,$enabled,$password===''?null:password_hash($password,PASSWORD_DEFAULT),$name)->rowCount())finish('Account not found.');
  teamLog($enabled?'Updated staff account':'Disabled staff account',$name.' · '.$role.($password!==''?' · password reset':''));
 }
 finish('Staff settings saved.');
}
function teamPanel($hidden){
 $roles=['Editor','Media manager','Moderator'];?>
<details class="insights" id="team"><summary>Staff accounts &amp; permissions</summary>
<p><b>Editor</b> · Manage publications, media and events.<br><b>Media manager</b> · View and reuse library files and create drafts.<br><b>Moderator</b> · Review comments, profiles and community posts.</p>
<p>Staff sign in on this panel with individual usernames. Community accounts are separate.</p>
<form method="post"><?=$hidden?>
<label>New staff username<input name="name" autocomplete="off" pattern="[a-zA-Z][a-zA-Z0-9_]{2,23}" required></label>
<label>Role<select name="role"><?php foreach($roles as $role):?><option><?=$role?></option><?php endforeach?></select></label>
<label>Password (14–72 bytes)<input type="password" name="newPassword" minlength="14" maxlength="72" autocomplete="new-password" required></label>
<button name="action" value="addStaff">Create staff account</button></form>
<?php foreach(teamQuery('SELECT name,role,enabled FROM staff ORDER BY name') as $person):?>
<details><summary>@<?=esc($person['name'])?> · <?=esc($person['role'])?> · <?=$person['enabled']?'Active':'Disabled'?></summary>
<form method="post"><?=$hidden?><input type="hidden" name="name" value="<?=esc($person['name'])?>">
<label>Role<select name="role"><?php foreach($roles as $role):?><option <?=$role===$person['role']?'selected':''?>><?=$role?></option><?php endforeach?></select></label>
<label><input type="checkbox" name="enabled" <?=$person['enabled']?'checked':''?>> Active account</label>
<label>Reset password (optional)<input type="password" name="newPassword" minlength="14" maxlength="72" autocomplete="new-password"></label>
<small>Saving signs this person out. Uncheck Active account to disable access.</small>
<button name="action" value="updateStaff">Save staff settings</button></form></details>
<?php endforeach?></details>
<details class="insights" id="history"><summary>Activity history · Latest 100 actions</summary>
<small>Lagos time · Recorded from the team upgrade onwards</small>
<?php foreach(teamQuery('SELECT * FROM history ORDER BY id DESC LIMIT 100') as $event):?>
<p style="overflow-wrap:anywhere"><small><?=date('j M Y H:i',$event['stamp'])?> · <?=esc($event['role'])?></small>
<b><?=esc($event['actor'])?></b> · <?=esc($event['event'])?><br><?=esc($event['subject'])?></p>
<?php endforeach?></details>
<?php }
