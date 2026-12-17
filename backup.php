<?php
declare(strict_types=1);
// CLI only. Run php backup.php restore YYYY-MM-DD to stage an independent
// copy in .apg-content/recovered-YYYY-MM-DD. Never replace active data here.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);

function apgCheck($ok):void{
 if(!$ok)throw new RuntimeException('Snapshot check failed');
}
function apgName(string $name):bool{
 return (bool)preg_match('/^(community\.sqlite|team\.sqlite|ministry\.profile|[a-f0-9]{32}\.(json|data|brand|cover))$/D',$name);
}
function apgInventory(string $dir):array{
 clearstatcache();
 $list=[];
 foreach(scandir($dir) as $name){
  if(!apgName($name))continue;
  $path="$dir/$name";
  apgCheck(!is_link($path)&&is_file($path)&&is_readable($path));
  $list[$name]=str_ends_with($name,'.sqlite')?'db':[fileinode($path),filesize($path),filemtime($path)];
 }
 apgCheck(isset($list['community.sqlite']));
 return $list;
}
function apgClean(string $folder):void{
 if(!is_dir($folder)||is_link($folder))return;
 foreach(scandir($folder) as $name){
  if(!apgName($name)&&$name!=='manifest.sha256.json')continue;
  apgCheck(unlink("$folder/$name"));
 }
 apgCheck(rmdir($folder));
}
function apgDigest(string $path):string{
 $sum=hash_file('sha256',$path);
 apgCheck($sum!==false);
 return $sum;
}
function apgValidate(string $file):void{
 if(str_ends_with($file,'.sqlite')){
  $db=new PDO('sqlite:'.$file);
  apgCheck($db->query('PRAGMA integrity_check')->fetchColumn()==='ok');
  if(basename($file)==='community.sqlite')apgCheck($db->query("SELECT count(*) FROM sqlite_master WHERE type='table' AND name='members'")->fetchColumn());
 }elseif(str_ends_with($file,'.json')||str_ends_with($file,'.profile')){
  $row=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
  apgCheck(is_array($row));
  if(str_ends_with($file,'.json'))apgCheck(($row['id']??'')===basename($file,'.json'));
 }
}
function apgSnapshots(string $root):array{
 $days=array_values(array_filter(scandir($root),fn($n)=>preg_match('/^site-\d{4}-\d{2}-\d{2}$/D',$n)&&!is_link("$root/$n")&&is_file("$root/$n/manifest.sha256.json")));
 rsort($days);
 return $days;
}
// Reopen the completed snapshot. Only the scheduler writes this private receipt.
function apgVerifyDay(string $root,string $day):void{
 $snapshot="$root/site-$day";
 $manifest="$snapshot/manifest.sha256.json";
 $receipt="$root/verified-day";
 apgCheck(!is_link($snapshot)&&!is_link($manifest)&&is_file($manifest));
 $digest=apgDigest($manifest);
 $value="$day $digest";
 if(@file_get_contents($receipt)===$value)return;
 $lock=fopen("$root/verify.lock",'c');
 apgCheck($lock&&flock($lock,LOCK_EX|LOCK_NB));
 try{
  if(@file_get_contents($receipt)===$value)return;
  if(is_file("$root/verify.retry")&&time()-filemtime("$root/verify.retry")<1800)return;
  apgCheck(touch("$root/verify.retry"));
  $expected=json_decode(file_get_contents($manifest),true,512,JSON_THROW_ON_ERROR);
  $inventory=apgInventory($snapshot);
  apgCheck(array_keys($inventory)===array_keys($expected));
  foreach($inventory as $name=>$stat){
   $path="$snapshot/$name";
   apgCheck(apgDigest($path)===$expected[$name]);
   apgValidate($path);
  }
  apgCheck(apgDigest($manifest)===$digest);
  apgCheck(file_put_contents("$receipt.tmp",$value,LOCK_EX)===strlen($value));
  apgCheck(rename("$receipt.tmp",$receipt));
  unlink("$root/verify.retry");
 }finally{fclose($lock);}
}
function apgBackup(?string $restore=null,bool $scheduled=false):void{
 $dir=dirname(__DIR__).'/.apg-content';
 $root="$dir/backups";
 $day=$restore??gmdate('Y-m-d');
 apgCheck(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day));
 $snapshot="$root/site-$day";
 $target=$restore?"$dir/recovered-$day":$snapshot;
 if(!$restore&&!is_link($root)&&is_file("$snapshot/manifest.sha256.json")){
  apgVerifyDay($root,$day);
  return;
 }
 apgCheck(is_dir($dir)&&!is_link($root)&&(is_dir($root)||mkdir($root,0700)));
 $lock=fopen("$root/site.lock",'c');
 apgCheck($lock&&flock($lock,LOCK_EX|LOCK_NB));
 $tmp="$root/.building";
 try{
  apgCheck(!file_exists($target));
  if($scheduled&&is_file("$root/retry")&&time()-filemtime("$root/retry")<3600)return;
  if(!$restore)apgCheck(touch("$root/retry"));
  apgClean($tmp);
  $source=$restore?$snapshot:$dir;
  apgCheck(!is_link($source));
  $list=apgInventory($source);
  $expected=$restore?json_decode(file_get_contents("$source/manifest.sha256.json"),true,512,JSON_THROW_ON_ERROR):[];
  if($restore)apgCheck(array_keys($list)===array_keys($expected));
  $days=apgSnapshots($root);
  $prev=$days?"$root/".$days[0]:null;
  $space=function_exists('disk_free_space')?disk_free_space($root):false;
  $need=67108864;
  foreach($list as $name=>$stat)$need+=filesize("$source/$name");
  apgCheck($space===false||$space>$need);
  apgCheck(mkdir($tmp,0700));
  $manifest=[];
  foreach($list as $name=>$stat){
   $from="$source/$name";$to="$tmp/$name";
   if(!$restore&&$stat==='db'){
    $db=new PDO('sqlite:'.$from,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=4000');
    $db->exec('VACUUM INTO '.$db->quote($to));
    unset($db);
    $hash=apgDigest($to);
   }else{
    $hash=apgDigest($from);
    if($restore)apgCheck($expected[$name]===$hash);
    // Reuse unchanged copies only between backups, never with live or restored files.
    $old="$prev/$name";
    if($restore||!str_ends_with($name,'.data')||!$prev||!function_exists('link')||is_link($old)||!is_file($old)||apgDigest($old)!==$hash||!@link($old,$to)){
     apgCheck(copy($from,$to));
    }
    apgCheck(apgDigest($to)===$hash);
   }
   apgValidate($to);
   $manifest[$name]=$hash;
  }
  apgCheck(apgInventory($source)===$list);
  if(!$restore){
   $json=json_encode($manifest,JSON_THROW_ON_ERROR);
   apgCheck(file_put_contents("$tmp/manifest.sha256.json",$json)===strlen($json));
  }
  apgCheck(rename($tmp,$target));
  if(!$restore){
   unlink("$root/retry");
   foreach(array_slice(apgSnapshots($root),3) as $stale)apgClean("$root/$stale");
  }
 }finally{
  apgClean($tmp);
  fclose($lock);
 }
 if(!$restore)apgVerifyDay($root,$day);
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
 try{
  if($argc===1)apgBackup();
  elseif($argc===3&&$argv[1]==='restore')apgBackup($argv[2]);
  else throw new InvalidArgumentException();
  echo $argc===1?"Today's snapshot is available.\n":"Verified copy staged in .apg-content/recovered-$argv[2]. Live data unchanged.\n";
 }catch(Throwable $e){fwrite(STDERR,"Backup or restore failed. Check storage, source, date and destination.\n");exit(1);}
}
