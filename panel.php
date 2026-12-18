<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$nonce=bin2hex(random_bytes(16));
header("Content-Security-Policy: script-src 'nonce-$nonce'; connect-src 'self'; media-src 'self' blob:; img-src 'self' blob:; default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
umask(0077);
if(is_file(__DIR__.'/push.php')){
 define('APG_PUSH',true);require_once __DIR__.'/push.php';
 if($_SERVER['REQUEST_METHOD']==='POST'||isset($_GET['centre']))pushLater();
}

$dir=dirname(__DIR__).'/.apg-content';
if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) {
    http_response_code(503); exit('Private storage unavailable.');
}
function esc($s){return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function validId($s){return is_string($s)&&preg_match('/^[a-f0-9]{32}$/D',$s);}
function youtubeId(string $url): string {
    $parts=parse_url(trim($url));
    if(!$parts||strtolower($parts['scheme']??'')!=='https')return '';
    $host=strtolower($parts['host']??'');
    $path=trim($parts['path']??'','/');
    $key='';
    if($host==='youtu.be')$key=$path;
    elseif(in_array($host,['youtube.com','www.youtube.com','m.youtube.com','music.youtube.com','www.youtube-nocookie.com'],true)){
        if($path==='watch'){parse_str($parts['query']??'',$params);$key=$params['v']??'';}
        elseif(preg_match('~^(?:shorts|live|embed)/([^/]+)$~D',$path,$m))$key=$m[1];
    }
    return is_string($key)&&preg_match('/^[a-zA-Z0-9_-]{11}$/D',$key)?$key:'';
}
date_default_timezone_set('Africa/Lagos');
function stage($row){
    return empty($row['live'])?'Draft':($row['date']>time()?'Scheduled':'Published');
}
function releaseAt(){
    $value=$_POST['release']??'';
    $at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value);
    if(!$at||$at->format('Y-m-d\TH:i')!==$value||$at->getTimestamp()<=time())finish('Choose a future date and time in Lagos.');
    return $at->getTimestamp();
}
function identity(){
    global $dir;
    return is_file("$dir/ministry.profile")?(json_decode(file_get_contents("$dir/ministry.profile"),true)?:[]):[];
}
$identityImages=['logo','banner','portrait','photo1','photo2','photo3'];
$channels=['youtubeChannel'=>'YouTube','facebook'=>'Facebook','instagram'=>'Instagram','tiktok'=>'TikTok','xLink'=>'X','whatsapp'=>'WhatsApp'];
// Only generate bounded display variants after the caller checks publication access.
function displayImage(string $source,string $mime,array $widths):void{
    $width=(int)($_GET['display']??0);
    if(!in_array($width,$widths,true)||!function_exists('imagewebp'))return;
    $target=$source.'.w'.$width.'.webp';
    $lock=null;$tmp=null;
    try{
        if(!is_file($target)){
            $lock=@fopen($source,'rb');
            if(!$lock||!flock($lock,LOCK_EX))return;
            clearstatcache(true,$target);
            if(!is_file($target)){
                $size=@getimagesize($source);
                if(!$size||$size[0]<1||$size[1]<1||$size[0]*$size[1]>5000000||filesize($source)<24576)return;
                if($mime==='image/jpeg'&&function_exists('exif_read_data')){
                    $orientation=@exif_read_data($source,'IFD0')['Orientation']??1;
                    if($orientation!=1)return;
                }
                $scale=min(1,$width/$size[0],1600/$size[1]);
                $w=max(1,(int)round($size[0]*$scale));$h=max(1,(int)round($size[1]*$scale));
                $input=@imagecreatefromstring(file_get_contents($source));
                if(!$input)return;
                $output=imagecreatetruecolor($w,$h);
                imagealphablending($output,false);imagesavealpha($output,true);
                if(!imagecopyresampled($output,$input,0,0,0,0,$w,$h,$size[0],$size[1]))return;
                $tmp=$target.'.'.bin2hex(random_bytes(6)).'.tmp';
                if(!@imagewebp($output,$tmp,84)||!is_file($tmp)||filesize($tmp)<1||!is_file($source)||!@rename($tmp,$target))return;
                $tmp=null;
            }
        }
    }catch(Throwable $e){return;}
    finally{if($tmp!==null)@unlink($tmp);if($lock)fclose($lock);}
    if(!is_file($target)||filesize($target)>=filesize($source))return;
    $etag='"'.hash('sha256',basename($target)).'"';
    header('Cache-Control: private, no-cache');
    header('ETag: '.$etag);
    if(($_SERVER['HTTP_IF_NONE_MATCH']??'')===$etag){http_response_code(304);exit;}
    header('Content-Type: image/webp');
    readfile($target);exit;
}
function publicProfile(){
    global $identityImages;
    $profile=identity();
    if(isset($profile['banner']['id'])&&validId($profile['banner']['id'])){
        $size=@getimagesize($GLOBALS['dir'].'/'.$profile['banner']['id'].'.brand');
        if($size)$profile['bannerSize']=[$size[0],$size[1]];
    }
    foreach($identityImages as $key)$profile[$key]=isset($profile[$key]);
    return $profile;
}
if(isset($_GET['identity'])){
    $part=$_GET['identity'];
    if(in_array($part,$identityImages,true)){
        $asset=identity()[$part]??null;
        if(!$asset||!validId($asset['id'])||!is_file("$dir/".$asset['id'].'.brand')){http_response_code(404);exit;}
        if($part==='banner'||$part==='logo')displayImage("$dir/".$asset['id'].'.brand',$asset['mime'],$part==='banner'?[960,1600]:[192]);
        header('Content-Type: '.$asset['mime']);
        readfile("$dir/".$asset['id'].'.brand');exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(publicProfile()));
}
function items(){
    global $dir;
    $rows=[];
    foreach(glob("$dir/*.json") as $path){
        if(!validId(basename($path,".json")))continue;
        $row=json_decode(file_get_contents($path),true);
        if(is_array($row)&&($row['type']??'')!=='Books'&&validId($row['id']??'')&&isset($row['date']))$rows[]=$row;
    }
    usort($rows,fn($a,$b)=>$b['date']<=>$a['date']);
    return $rows;
}
function passage21($input){
 global $dir;
 $input=trim(preg_replace('/\s+/',' ',$input));
 if(!preg_match('/^([1-3]?[a-zA-Z ]+) ([1-9]\d{0,2}):([1-9]\d{0,2})(?:\s*[-–]\s*([1-9]\d{0,2}))?$/uD',$input,$m))return null;
 $chapter=(int)$m[2];$first=(int)$m[3];$last=(int)($m[4]??$first);
 if($last<$first||$last-$first>=10)return null;
 $books=json_decode(file_get_contents("$dir/kjv-v1.json"),true);
 foreach($books?:[] as $book){
  if(strcasecmp($book['name'],$m[1])!==0&&!(strtolower($m[1])==='psalm'&&$book['name']==='Psalms'))continue;
  $lines=$book['chapters'][$chapter-1]??[];
  if(!isset($lines[$last-1]))return null;
  return ['ref'=>$book['name']." $chapter:$first".($last>$first?"–$last":''),'verse'=>implode(' ',array_slice($lines,$first-1,$last-$first+1)),'slug'=>str_replace(' ','_',$book['name'])."-$chapter-$first"];
 }
 return null;
}
function lyricText(){
 $text=trim(str_replace(["\r\n","\r"],"\n",(string)($_POST['lyrics']??'')));
 if(strlen($text)>48000||!preg_match('//u',$text)||substr_count($text,"\n")>=600)finish('Use up to 600 lines of lyrics.');
 $timed=false;$plain=false;$last=-1;
 foreach(explode("\n",$text) as $line){
  $line=trim($line);
  if($line==='')continue;
  if(preg_match('/^\[(\d{1,3}):([0-5]\d)(\.\d{1,3})?\]\s*\S/u',$line,$m)){
   $at=60000*(int)$m[1]+1000*(int)$m[2]+(int)round(1000*(float)($m[3]??0));
   if($at<=$last)finish('Put lyric times in increasing order, one line per timestamp.');
   $last=$at;$timed=true;
  }else{
   if(preg_match('/^\[\d+:/',$line))finish('Use [00:12.50] followed by a lyric line. Seconds must be below 60.');
   $plain=true;
  }
 }
 if($timed&&$plain)finish('Add a timestamp to each nonblank line or remove all timestamps for plain lyrics.');
 return $text;
}
function lyricFields($text=''){?>
<details><summary>Lyrics · Optional</summary>
<label>Song lyrics<textarea rows="8" name="lyrics" maxlength="12000" placeholder="[00:03.00] First line&#10;[00:08.50] Next line"><?=esc($text)?></textarea></label>
<small>Paste plain lyrics or start every line with [minutes:seconds] or [minutes:seconds.fraction]. Use increasing times for automatic scrolling. Only publish lyrics you have permission to share. Clear this field to remove lyrics.</small>
</details>
<?php }
function albumData($id){
 $title=preg_replace('/\s+/u',' ',trim($_POST['albumName']??''));
 if($title==='')return null;
 $number=filter_var($_POST['trackNumber']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>999]]);
 if(!$title||strlen($title)>320||!$number)finish('Enter an album title and a track number from 1 to 999.');
 $date=trim($_POST['albumDate']??'');
 if($date!==''){
  $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
  if(!$d||$d->format('Y-m-d')!==$date)finish('Choose a valid album date.');
 }
 $key=bin2hex(random_bytes(16));
 foreach(items() as $track){
  $a=$track['album']??null;
  if(!$a||strcasecmp($a['title'],$title)!==0)continue;
  $key=$a['key'];$title=$a['title'];
  if($track['id']===$id)continue;
  if($a['number']===$number)finish('That track number is taken. Check drafts and scheduled tracks too.');
  if($a['date']!==''){
   if($date!==''&&$date!==$a['date'])finish('This album uses '.$a['date'].'. Leave the date blank to match it.');
   // Public tracks inherit the date only from other published tracks at display time.
  }
 }
 return compact('key','title','number','date');
}
function albumFields($a=[]){?>
<details <?=$a?'open':''?>><summary>Album · Optional</summary>
<label>Album title<input name="albumName" maxlength="80" list="albumNames" value="<?=esc($a['title']??'')?>"></label>
<label>Track number<input type="number" min="1" max="999" name="trackNumber" value="<?=esc((string)($a['number']??''))?>"></label>
<label>Album release date<input type="date" name="albumDate" value="<?=esc($a['date']??'')?>"></label>
<small>Use the same title for every track. Leave the date blank to use the album date or first publication. Schedule each track separately to delay publication. The first numbered public track with artwork supplies the cover. Clear the title to remove a track from the album.</small>
</details>
<?php }
function sermonData($id){
 $name=preg_replace('/\s+/u',' ',trim($_POST['seriesName']??''));
 if($name==='')return null;
 $number=filter_var($_POST['episode']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>9999]]);
 if(!$name||strlen($name)>320||!$number)finish('Enter a series name and an episode number from 1 to 9999.');
 $url=trim($_POST['seriesVideo']??'');$video=youtubeId($url);
 if($url!==''&&!$video)finish('Check the episode’s YouTube link.');
 $series=compact('name','number','video');
 $available=[];
 foreach(items() as $other){
  $prior=$other['series']??null;
  if($prior&&strcasecmp($prior['name'],$name)===0){
   $series['name']=$prior['name'];
   if($other['id']!==$id&&$prior['number']===$number)finish('That episode number is already used. Check drafts and scheduled teachings too.');
  }
  if(stage($other)==='Published')$available[$other['id']]=$other['type'];
 }
 foreach(['audio'=>'Music'] as $key=>$kind){
  $ref=$_POST['series_'.$key]??'';
  if($ref==='')continue;
  if(($available[$ref]??null)!==$kind)finish('Select a published file from '.$kind.'.');
  $series[$key]=$ref;
 }
 return $series;
}
function sermonFields($all,$v=[]){?>
<details class="sermon" <?=$v?'open':''?>><summary>Sermon series · Optional</summary>
<label>Series name<input name="seriesName" list="seriesNames" maxlength="80" value="<?=esc($v['name']??'')?>" placeholder="Walking by faith"></label>
<label>Episode number<input name="episode" type="number" min="1" max="9999" value="<?=esc((string)($v['number']??''))?>"></label>
<label>YouTube link<input type="url" name="seriesVideo" placeholder="https://youtu.be/…" value="<?=empty($v['video'])?'':'https://youtu.be/'.esc($v['video'])?>"></label>
<small>Publish an MP3 in Music first. Each file is also public in its own section.</small>
<?php foreach(['audio'=>'Music'] as $key=>$kind):?>
<label><?=$key==='audio'?'Audio · MP3':'Study guide · PDF'?><select name="series_<?=$key?>"><option value="">None</option>
<?php foreach($all as $f):if($f['type']!==$kind||stage($f)!=='Published')continue;?>
<option value="<?=esc($f['id'])?>" <?=($v[$key]??'')===$f['id']?'selected':''?>><?=esc($f['title'])?></option>
<?php endforeach?></select></label>
<?php endforeach?>
<small>Leave the series name blank for a standalone teaching. Clearing it removes the episode and its links from the series.</small>
</details>
<?php }
function devotionalFields(){
 $passage=passage21($_POST['reference']??'');
 if(!$passage)finish('Enter a valid KJV reference with up to ten verses in one chapter, e.g. Romans 8:1-3.');
 $points=trim($_POST['prayers']??'');
 if($points===''||strlen($points)>12000||!preg_match('//u',$points))finish('Add at least one prayer point, up to 3,000 characters in total.');
 return $passage+['prayers'=>$points];
}
if(isset($_GET['daily'])){
 header('Content-Type: application/json; charset=utf-8');
 $day=date('Y-m-d');
 foreach(items() as $item){
  if(!empty($item['devotional'])&&stage($item)==='Published'&&date('Y-m-d',$item['date'])===$day){
   exit(json_encode(['id'=>$item['id'],'day'=>$day,'title'=>$item['title'],'body'=>$item['body'],'category'=>$item['category'],'reading'=>$item['devotional']]));
  }
 }
 exit('null');
}
if(isset($_GET['lyrics'])){
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $key=(string)$_GET['lyrics'];
    $entry=validId($key)&&is_file("$dir/$key.json")?json_decode(file_get_contents("$dir/$key.json"),true):null;
    if(!$entry||$entry['type']!=='Music'||stage($entry)!=='Published'||empty(trim($entry['lyrics']??''))){http_response_code(404);exit('null');}
    exit(json_encode($entry['lyrics']));
}
if(isset($_GET['feed'])){
    header('Content-Type: application/json; charset=utf-8');
    $feed=array_values(array_filter(items(),fn($x)=>stage($x)==='Published'));
    $weekly=[];
    if($feed&&is_file("$dir/community.sqlite")){
        try{
            $db=new PDO('sqlite:'.$dir.'/community.sqlite');
            $db->exec('PRAGMA query_only=ON');
            $q=$db->prepare("SELECT post,count(*) FROM marks WHERE kind='like' AND created>=? GROUP BY post");
            $q->execute([time()-604800]);
            $weekly=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        }catch(Throwable $e){$weekly=[];}
    }
    foreach($feed as &$entry){if(!empty($entry['lyrics']))$entry['hasLyrics']=true;unset($entry['lyrics'],$entry['series']['audio'],$entry['series']['pdf'],$entry['series']['video'],$entry['dataRef'],$entry['coverRef']);$entry['weekLikes']=(int)($weekly[$entry['id']]??0);}
    unset($entry);
    if(isset($_GET['home'])){
        $day=date('Y-m-d');$dailyId=null;
        foreach($feed as $public){
            if(!empty($public['devotional'])&&date('Y-m-d',$public['date'])===$day){
                $dailyId=$public['id'];break;
            }
        }
        exit(json_encode(['items'=>$feed,'profile'=>publicProfile(),'dailyId'=>$dailyId,'day'=>$day]));
    }
    exit(json_encode($feed));
}
define('APG_TEAM',true);require_once __DIR__.'/team.php';
function librarySource($id,$ext,$type=''){
    global $dir;
    if(!validId($id)||!is_file("$dir/$id.json")||!is_file("$dir/$id.$ext"))finish('This library file is unavailable.');
    $src=json_decode(file_get_contents("$dir/$id.json"),true);
    if($ext==='cover'){
        if(!in_array($src['cover']??'',['image/png','image/jpeg','image/webp'],true))finish('Choose a valid cover.');
    }elseif(!in_array($type,['Books','Music','Podcasts','Videos'],true)||($src['type']??'')!==$type||!empty($src['youtube']))finish('Choose a library file for this section.');
    return $src;
}
function storageLabel($n){
    if($n<1024)return $n.' B';
    return $n<1048576?round($n/1024,1).' KB':round($n/1048576,2).' MB';
}
$preview=false;
if(isset($_GET['library'])&&(isset($_GET['cover'])||isset($_GET['media']))){
    ini_set('session.use_strict_mode','1');
    session_name('APGEditor');
    session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','read_and_close'=>true]);
    $preview=in_array(teamCurrent()['role']??'',['Owner','Editor','Media manager'],true);
    if(!$preview){http_response_code(404);exit;}
}
if(isset($_GET['cover'])){
    $id=$_GET['cover'];
    if(!validId($id)||!is_file("$dir/$id.json")){http_response_code(404);exit;}
    $row=json_decode(file_get_contents("$dir/$id.json"),true);
    $source=$row['coverRef']??$id;
    if(($row['type']??'')==='Books'||(!$preview&&stage($row)!=='Published')||!validId($source)||!is_file("$dir/$source.cover")||!in_array($row['cover']??'',['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}
    if(!$preview)displayImage("$dir/$source.cover",$row['cover'],[640]);
    header('Content-Type: '.$row['cover']);
    readfile("$dir/$source.cover");exit;
}
if(isset($_GET['media'])){
    $id=$_GET['media'];
    if(!validId($id)||!is_file("$dir/$id.json")){http_response_code(404);exit;}
    $row=json_decode(file_get_contents("$dir/$id.json"),true);
    $source=$row['dataRef']??$id;
    if(!validId($source)){http_response_code(404);exit;}
    $file="$dir/$source.data";
    if(($row['type']??'')==='Books'||(!$preview&&stage($row)!=='Published')||!is_file($file)){http_response_code(404);exit;}
    $audio=in_array($row['type'],['Music','Podcasts'],true);
    $video=$row['type']==='Videos';
    header('Content-Type: '.($video?'video/mp4':($audio?'audio/mpeg':'application/pdf')));
    if(!$audio&&!$video)header('Content-Disposition: attachment; filename="apostle-paul-gospel-'.$id.'.pdf"');
    $size=filesize($file);$start=0;$end=$size-1;
    header('Accept-Ranges: bytes');
    if(preg_match('/^bytes=(\d+)-(\d*)$/',$_SERVER['HTTP_RANGE']??'',$m)){
        $start=(int)$m[1];if($m[2]!=='')$end=min($end,(int)$m[2]);
        if($start>$end){http_response_code(416);header("Content-Range: bytes */$size");exit;}
        http_response_code(206);header("Content-Range: bytes $start-$end/$size");
    }
    $left=$end-$start+1;header("Content-Length: $left");
    $f=fopen($file,'rb');fseek($f,$start);
    while($left>0&&!feof($f)){$buf=fread($f,min(65536,$left));if(!$buf && $buf!=='0')break;echo $buf;$left-=strlen($buf);}
    exit;
}
ini_set('session.use_strict_mode','1');
session_name('APGEditor');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict']);
$token=$_SESSION['csrf']??=bin2hex(random_bytes(24));
$hidden='<input type="hidden" name="csrf" value="'.$token.'">';
$account="$dir/admin.hash";
$first=!is_file($account);
$actor=teamCurrent();$admin=(bool)$actor;$role=$actor['role']??'';
$isOwner=$role==='Owner';$mediaOnly=$role==='Media manager';
if($admin)$_SESSION[$isOwner?'until':'staffUntil']=time()+3600;
function finish($msg,$saved=false){
    if(($_SERVER['HTTP_X_PANEL']??'')==='upload'){
        header('Content-Type: application/json');
        if($saved)$_SESSION['message']=$msg;
        exit(json_encode(['ok'=>$saved,'message'=>$msg]));
    }
    $_SESSION['message']=$msg;
    header('Location: panel.php',true,303);exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!is_string($_POST['csrf']??null)||!hash_equals($token,$_POST['csrf'])){http_response_code(403);if(($_SERVER['HTTP_X_PANEL']??'')==='upload')finish('Security token could not be verified. Copy your text, reload the panel and try again. If uploading, check the file size.');exit('Refresh the panel and try again. Check the file size if uploading.');}
    $action=$_POST['action']??'';
    if($action==='logout'){teamLog('Signed out');session_destroy();header('Location: panel.php');exit;}
    if(!$admin){
        if(($_SERVER['HTTP_X_PANEL']??'')==='upload')finish('Sign in again in another tab and refresh this page before publishing.');
        $pw=$_POST['password']??'';
        if(!$first&&trim($_POST['staff']??'')!=='')staffLogin(trim($_POST['staff']),$pw);
        if($first){
            if(!hash_equals('2c83d81f4acc611235d94897a4d68cdc774fb070b5f30aea8b9d37c1fa4f3247',hash('sha256',strtolower(trim($_POST['code']??''))))||strlen($pw)<14||strlen($pw)>72)
                finish('Copy only the current setup code, then enter a password of 14 to 72 bytes.');
            $hash=password_hash($pw,PASSWORD_DEFAULT);
            $f=@fopen($account,'x');
            if(!$f||fwrite($f,$hash)!==strlen($hash))finish('Could not create the administrator account.');
            fclose($f);
        }elseif(!password_verify($pw,file_get_contents($account))){
            sleep(2);finish('Incorrect password.');
        }
        session_regenerate_id(true);unset($_SESSION['csrf'],$_SESSION['staffUntil'],$_SESSION['staffName'],$_SESSION['staffVersion']);$_SESSION['until']=time()+3600;teamLog('Signed in');finish('Signed in.');
    }
    if($isOwner&&in_array($action,['addStaff','updateStaff'],true))teamManage($action);
    if(!$isOwner&&!(($role==='Editor'&&in_array($action,['draft','publish','edit','schedule','toggle','reschedule'],true))||($mediaOnly&&$action==='draft'))){
        http_response_code(403);if(($_SERVER['HTTP_X_PANEL']??'')==='upload')finish('Your account role does not permit this action.');exit('This action requires a different role.');
    }
    if($action==='previewVerse'){
        header('Content-Type: application/json');
        exit(json_encode(passage21($_POST['reference']??'')));
    }
    if($action==='identity'){
        $previous=identity();$profile=$previous;$incoming=[];
        foreach(['headline'=>400,'intro'=>1000,'bio'=>10000,'location'=>1000,'email'=>254,'phone'=>32,'bannerAlt'=>600,'artist'=>320,'photo1Alt'=>600,'photo2Alt'=>600,'photo3Alt'=>600]+array_fill_keys(array_keys($channels),600) as $k=>$max){
            $v=trim($_POST[$k]??'');
            if(strlen($v)>$max||!preg_match('//u',$v))finish('Check your text and link lengths.');
            if($v!==''&&isset($channels[$k])&&(!filter_var($v,FILTER_VALIDATE_URL)||parse_url($v,PHP_URL_SCHEME)!=='https'||parse_url($v,PHP_URL_USER)!==null))finish('Enter a full https:// link for '.$channels[$k].'.');
            if($v!==''&&$k==='email'&&!filter_var($v,FILTER_VALIDATE_EMAIL))finish('Check the public email address.');
            if($v!==''&&$k==='phone'&&!preg_match('/^\+?[0-9 ()-]{6,31}$/D',$v))finish('Check the public phone number.');
            $profile[$k]=$v;
        }
        foreach($identityImages as $k){
            if(isset($_POST['remove_'.$k]))unset($profile[$k]);
            $upload=$_FILES[$k]??[];
            if(($upload['error']??4)===4)continue;
            if($upload['error']!==0||$upload['size']>4194304)finish('Choose an image up to 4 MB.');
            $info=@getimagesize($upload['tmp_name']);
            if(!$info||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)||$info[0]*$info[1]>24000000)finish('Use JPG, PNG or WebP images up to 24 megapixels.');
            $profile[$k]=['id'=>bin2hex(random_bytes(16)),'mime'=>$info['mime']];
            $incoming[$k]=$upload['tmp_name'];
        }
        $created=[];
        foreach($incoming as $k=>$source){
            $path="$dir/".$profile[$k]['id'].'.brand';
            if(!move_uploaded_file($source,$path)){
                foreach($created as $old)@unlink($old);
                finish('Image upload failed. Your previous settings are unchanged.');
            }
            $created[]=$path;
        }
        $tmp=tempnam($dir,'profile-');$data=json_encode($profile,JSON_THROW_ON_ERROR);
        if(!$tmp||file_put_contents($tmp,$data)!==strlen($data)||!rename($tmp,"$dir/ministry.profile")){
            foreach($created as $old)@unlink($old);
            if($tmp)@unlink($tmp);
            finish('Could not save ministry settings.');
        }
        foreach($identityImages as $k)if(isset($previous[$k])&&($profile[$k]??null)!==$previous[$k]){
            $oldFile="$dir/".$previous[$k]['id'].'.brand';
            @unlink($oldFile);
            foreach([192,960,1600] as $width)@unlink($oldFile.'.w'.$width.'.webp');
        }
        teamLog('Updated ministry identity');finish('Ministry details saved. Open the homepage to see your changes.',true);
    }
    if(in_array($action,['publish','draft','schedule'],true)){
        $release=$action==='schedule'?releaseAt():time();
        $type=$_POST['type']??'';$title=trim($_POST['title']??'');$body=trim($_POST['body']??'');
        $daily=$type==='Devotional';
        if($daily){
            if($mediaOnly){http_response_code(403);exit;}
            $type='Teachings';$reading=devotionalFields();
        }
        if(!in_array($type,['Scripture','Teachings','Music','Podcasts','Videos'],true)||!$title||strlen($title)>400||strlen($body)>60000||!preg_match('//u',$title.$body))finish('Check the section, title and text length.');
        $id=bin2hex(random_bytes(16));
        $lyrics=$type==='Music'?lyricText():'';
        $album=$type==='Music'?albumData($id):null;
        $series=(!$mediaOnly&&!$daily&&$type==='Teachings')?sermonData($id):null;
        $category=trim($_POST['category']??'');
        $excerpt=($type==='Books')?trim($_POST['excerpt']??''):'';
        if(strlen($category)>160||strlen($excerpt)>20000||!preg_match('//u',$category.$excerpt))finish('Check the category and excerpt length.');
        $cover='';
        $dataRef=$_POST['dataRef']??'';$coverRef=$_POST['coverRef']??'';
        $image=$_FILES['cover']??[];
        if($coverRef!==''){
            if(($image['error']??4)!==4)finish('Choose one cover source.');
            $cover=librarySource($coverRef,'cover')['cover'];
        }
        if(($image['error']??4)!==4){
            if($image['error']!==0||$image['size']>4*1024*1024)finish('Choose a cover smaller than 4 MB.');
            $info=@getimagesize($image['tmp_name']);
            $cover=$info['mime']??'';
            if(!in_array($cover,['image/jpeg','image/png','image/webp'],true)||$info[0]*$info[1]>24000000)finish('Use a JPG, PNG or WebP up to 24 megapixels.');
        }
        $youtube='';
        if($dataRef!==''){
            if(($_FILES['asset']['error']??4)!==4||trim($_POST['youtube']??'')!=='')finish('Choose one media source.');
            librarySource($dataRef,'data',$type);
        }elseif($type==='Videos'&&trim($_POST['youtube']??'')!==''){
            if(($_FILES['asset']['error']??4)!==4)finish('Choose either a YouTube link or an MP4, then try again.');
            $youtube=youtubeId($_POST['youtube']);
            if(!$youtube)finish('Paste a full HTTPS YouTube video or Shorts link, including the video ID.');
        }elseif(in_array($type,['Music','Podcasts','Books','Videos'],true)){
            $u=$_FILES['asset']??[];
            if(($u['error']??1)!==0||!$u['size']||$u['size']>32*1024*1024)finish('Choose a file within the upload limit.');
            $expected=['Music'=>'audio/mpeg','Podcasts'=>'audio/mpeg','Books'=>'application/pdf','Videos'=>'video/mp4'][$type];
            if((new finfo(FILEINFO_MIME_TYPE))->file($u['tmp_name'])!==$expected)finish('Choose an MP3 for Music or Podcasts, a PDF for Books or an MP4 for Videos.');
            if(!move_uploaded_file($u['tmp_name'],"$dir/$id.data"))finish('Could not store the file.');
        }elseif(!$body)finish('Enter the passage or teaching.');
        if($cover&&$coverRef===''&&!move_uploaded_file($image['tmp_name'],"$dir/$id.cover")){
            if(is_file("$dir/$id.data"))unlink("$dir/$id.data");
            finish('Cover upload failed.');
        }
        $row=compact('id','type','title','body','youtube','cover','category','excerpt')+['featured'=>isset($_POST['featured']),'date'=>$release,'live'=>$action!=='draft'];
        if($daily)$row['devotional']=$reading;
        if($lyrics!=='')$row['lyrics']=$lyrics;
        if($album)$row['album']=$album;
        if($series)$row['series']=$series;
        if($dataRef!=='')$row['dataRef']=$dataRef;
        if($coverRef!=='')$row['coverRef']=$coverRef;
    }elseif($action==='edit'&&validId($_POST['id']??'')){
        $id=$_POST['id'];
        if(!is_file("$dir/$id.json"))finish('Item unavailable.');
        $row=json_decode(file_get_contents("$dir/$id.json"),true);
        if($row['type']==='Music'&&isset($_POST['lyrics'])){
            $text=lyricText();
            if($text==='')unset($row['lyrics']);else $row['lyrics']=$text;
        }
        if($row['type']==='Music'&&isset($_POST['albumName'])){
            $album=albumData($id);
            if($album)$row['album']=$album;else unset($row['album']);
        }
        if(!empty($row['devotional']))$row['devotional']=devotionalFields();
        if($row['type']==='Teachings'&&empty($row['devotional'])&&isset($_POST['seriesName'])){
            $series=sermonData($id);
            if($series)$row['series']=$series;else unset($row['series']);
        }
        $row['featured']=isset($_POST['featured']);
        foreach(['title'=>400,'body'=>60000,'category'=>160,'excerpt'=>20000] as $key=>$max){
            $value=trim($_POST[$key]??$row[$key]??'');
            if(strlen($value)>$max||!preg_match('//u',$value))finish('Check the length of your text.');
            $row[$key]=$value;
        }
        if(!$row['title']||(!$row['body']&&in_array($row['type'],['Teachings','Scripture'],true)))finish('Title and text are required for readings.');

    }elseif(in_array($action,['toggle','reschedule'],true)&&validId($_POST['id']??'')){
        $id=$_POST['id'];if(!is_file("$dir/$id.json"))finish('Item unavailable.');
        $row=json_decode(file_get_contents("$dir/$id.json"),true);
        if($action==='reschedule'){
            if(stage($row)==='Published')finish('Unpublish before scheduling this post again.');
            $row['date']=releaseAt();$row['live']=true;
        }else{
            $row['live']=!$row['live'];
            if($row['live'])$row['date']=time();
        }
    }else finish('Choose a publishing action.');
    $temp=tempnam($dir,'pending');$data=json_encode($row,JSON_THROW_ON_ERROR);
    if(!$temp||file_put_contents($temp,$data)!==strlen($data)||!rename($temp,"$dir/$id.json"))finish('Could not save. Check storage.');
    teamLog(['draft'=>'Saved draft','publish'=>'Published','edit'=>'Edited','toggle'=>'Changed visibility','reschedule'=>'Scheduled','schedule'=>'Scheduled'][$action],$row['title'].' · '.stage($row));
    if(stage($row)==='Published')$_SESSION['viewPost']=$id;
    if(stage($row)==='Scheduled')finish('Scheduled for '.date('j M Y, H:i',$row['date']).' Lagos time.',true);
    if($action==='draft')finish('Draft saved privately.',true);
    if($action==='edit')finish('Changes saved.',true);
    finish($row['live']?'Published to the website.':'Saved as a private draft.',true);
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Publisher · Apostle Paul Gospel</title>
<style>
*{box-sizing:border-box}body{background:#faf7ef;color:#112340;margin:5vh auto;padding:0 5%;max-width:810px;font:16px/1.55 system-ui}
h1,h2{font:normal 34px Georgia;margin:16px 0}h2{font-size:24px}section{padding:clamp(16px,4vw,36px);border:1px solid #ded5c2;border-radius:20px;background:white;margin:20px 0;overflow-wrap:anywhere}
input,select,textarea,button{display:block;width:100%;font:inherit;border:1px solid #bcb5a7;padding:12px;border-radius:10px;margin:6px 0 18px;background:#fff;color:inherit}
button{background:#112340;color:#fff;border:0;cursor:pointer}a{color:#80521c}aside{background:#112340;color:#f1c57f;padding:26px;border-radius:16px}small{color:#735326}
body{margin:24px auto;padding:0 16px 52px}h1{font-size:clamp(30px,5vw,40px)}aside{padding:12px 18px}label,small{display:block}label{font-weight:600;font-size:14px}input,textarea,select{font:16px system-ui;min-width:0}button{font-weight:600}button:hover{cursor:pointer;filter:brightness(1.2)}
.stats,.pair{display:grid;gap:10px;grid-template-columns:repeat(3,1fr);margin:16px 0}.pair{grid-template-columns:1fr 1fr;margin:0}.stats div{background:#112340;color:white;border-radius:14px;padding:16px 10px;text-align:center;font-size:13px}.stats b{display:block;color:#f1c57f;font:32px Georgia;margin-bottom:4px}
[hidden]{display:none!important}.alt{background:#faf7ef;color:#112340;border:1px solid #c5b397}
summary{cursor:pointer;color:#815924;margin:14px 0}section button:last-child{margin-bottom:0}img{max-width:100%;max-height:160px;border-radius:10px}
input[type=checkbox]{width:20px;height:20px;display:inline;vertical-align:middle;margin:6px 6px 8px 0}table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:right;padding:10px 3px;border-bottom:1px solid #eee4d3}th:first-child,td:first-child{text-align:left}
.insights{border:1px solid #ded5c2;background:white;padding:0 16px 10px;border-radius:16px}
.pair{grid-template-columns:repeat(2,minmax(0,1fr))}input[type=datetime-local]{appearance:none;min-width:0;width:100%;max-width:100%}
.cardhead{display:flex;gap:14px;align-items:center}.cardhead>div{min-width:0}.cardhead h2{margin:6px 0}
.thumb{background:#112340;color:#f1c57f;border-radius:12px;flex:0 0 66px;width:66px;height:80px;display:grid;place-items:center;font:32px Georgia;object-fit:cover}
.entry{padding:18px}.entry summary,.insights summary{font-weight:600}
dialog{border:0;border-radius:18px;width:min(94%,620px);color:#112340;padding:22px;overflow-wrap:anywhere}
dialog::backdrop{background:#0b1629ab}#sample p{white-space:pre-wrap}audio,video,progress{width:100%;max-height:280px;accent-color:#80521c}
#feedback{color:#80521c;margin:10px 0}button:disabled{opacity:.55}
#identity{margin-bottom:12px}#brandPreview{padding:20px;border-radius:16px;background:#112340;color:#faf7ef;overflow-wrap:anywhere;margin-bottom:18px}
#brandPreview p{white-space:pre-line}#logoSample{width:60px;height:60px;object-fit:cover;border-radius:50%}#bannerSample{width:100%;max-height:280px;object-fit:contain}#brandStatus{color:#80521c}
.files{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,285px),1fr));gap:12px;margin-top:12px}
#library{margin-bottom:12px;overflow-wrap:anywhere}.mediaCard{min-width:0;border-radius:14px;border:1px solid #ded5c2;background:#faf7ef;padding:14px}
.mediaCard h3{font:22px Georgia;margin:8px 0 12px}.mediaCard img{width:100%;object-fit:contain}
.mediaCard button{margin-bottom:0}.mediaCard video{background:#112340;border-radius:10px}.entry:target{outline:2px solid #b08032}
#audience{margin-bottom:16px}
#audience .audienceCards{grid-template-columns:repeat(2,minmax(0,1fr));grid-auto-rows:1fr}
#audience .audienceCards div{display:grid;place-content:center;overflow-wrap:anywhere}
#audience table{font-variant-numeric:tabular-nums}
@media(min-width:740px){#audience .audienceCards{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media(max-width:380px){#audience{padding-inline:10px}#audience table{font-size:12px}}
</style>
<a href="./">← Apostle Paul Gospel</a><h1>Publishing panel</h1>
<?php if(isset($_SESSION['message'])){echo '<aside role="status">'.esc($_SESSION['message']).'</aside>';unset($_SESSION['message']);}?>
<?php if($admin&&isset($_SESSION['viewPost'])):?>
<p><a href="./#post-<?=esc($_SESSION['viewPost'])?>">View on site ↗</a></p>
<?php unset($_SESSION['viewPost']);endif?>
<?php if(!$admin):?>
<section><h2><?=$first?'Set up your administrator account':'Administrator sign in'?></h2>
<form method="post"><?=$hidden?>
<?php if($first):?><label>Private setup code<input type="password" name="code" autocomplete="off" required></label><?php endif?>
<?php if(!$first):?><label>Staff username (leave blank for owner)<input name="staff" autocomplete="username" autocapitalize="none" spellcheck="false"></label><?php endif?>
<label><?=$first?'Create a password (14–72 bytes)':'Password'?><input type="password" name="password" autocomplete="<?=$first?'new':'current'?>-password" required></label>
<button><?=$first?'Create account':'Sign in'?></button></form></section>
<?php else:?>
<p>Signed in as <b><?=esc($actor['name'])?></b> · <?=esc($role)?></p>
<?php if($isOwner)teamPanel($hidden);if($role==='Moderator'):?>
<section><h2>Community moderation</h2><p><a href="community.php?review=1">Publication comments →</a></p><p><a href="community.php?review=1&amp;social=review">Profiles, posts and replies →</a></p></section>
<form method="post"><?=$hidden?><button name="action" value="logout">Sign out</button></form>
<?php else:
$all=items();$counts=['Published'=>0,'Scheduled'=>0,'Draft'=>0];
foreach($all as $item)$counts[stage($item)]++;
?>
<div class="stats"><?php foreach($counts as $name=>$n):?><div><b><?=$n?></b><?=$name?></div><?php endforeach?></div>
<?php
function audienceDashboard($dir,$all){
 $metrics=['home'=>'App loads','teaching'=>'Teaching views','music'=>'Music plays','video'=>'Video starts or clicks','share'=>'Share actions','schedule'=>'Ministry page views','broadcast'=>'Broadcast opens','chapter'=>'Bible chapter opens (opt-in)'];
 $today=date('Y-m-d');$month=date('Y-m-01');
 $week=date('Y-m-d',strtotime('-6 days'));
 $prior=date('Y-m-d',strtotime('-13 days'));
 $days=[];$totals=[];$previous=[];$members=null;
 try{
  if(!is_file("$dir/community.sqlite"))throw new RuntimeException();
  $db=new PDO('sqlite:'.$dir.'/community.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $db->exec('PRAGMA query_only=ON');
  if($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='members'")->fetchColumn())
   $members=(int)$db->query('SELECT COUNT(*) FROM members')->fetchColumn();
  $s=$db->prepare('SELECT day,metric,n FROM activity WHERE day BETWEEN ? AND ?');
  $s->execute([min($prior,$month),$today]);
  foreach($s as $row){
   $k=$row['metric'];$d=$row['day'];$v=(int)$row['n'];
   if($d>=$week)$days[$d][$k]=$v;
   elseif($d>=$prior)$previous[$k]=($previous[$k]??0)+$v;
   if($d>=$month)$totals[$k]=($totals[$k]??0)+$v;
  }
 }catch(Throwable $e){echo '<p>Activity is unavailable. Try again later.</p>';return;}
 $recent=[];
 foreach($days as $day)foreach($day as $metric=>$v)$recent[$metric]=($recent[$metric]??0)+$v;
 $books=explode('|','Genesis|Exodus|Leviticus|Numbers|Deuteronomy|Joshua|Judges|Ruth|1 Samuel|2 Samuel|1 Kings|2 Kings|1 Chronicles|2 Chronicles|Ezra|Nehemiah|Esther|Job|Psalms|Proverbs|Ecclesiastes|Song of Solomon|Isaiah|Jeremiah|Lamentations|Ezekiel|Daniel|Hosea|Joel|Amos|Obadiah|Jonah|Micah|Nahum|Habakkuk|Zephaniah|Haggai|Zechariah|Malachi|Matthew|Mark|Luke|John|Acts|Romans|1 Corinthians|2 Corinthians|Galatians|Ephesians|Philippians|Colossians|1 Thessalonians|2 Thessalonians|1 Timothy|2 Timothy|Titus|Philemon|Hebrews|James|1 Peter|2 Peter|1 John|2 John|3 John|Jude|Revelation');
 $titles=[];
 foreach($all as $item)if(stage($item)==='Published')$titles[$item['id']]=$item['title'];
 ?>
 <div class="stats audienceCards">
 <?php foreach(['Members'=>$members,'Today'=>$days[$today]['daily']??0,'Returning today'=>$days[$today]['returning']??0,date('F').' so far'=>$totals['monthly']??0] as $label=>$value):?>
 <div><b><?=$value===null?'—':number_format($value)?></b><?=$label?></div>
 <?php endforeach?></div>
 <small>Members shows the number of registered accounts. Visitor estimates count opted-in browsers on the home, Bible and publication pages once per day and calendar month (Lagos time). Returning means a visit on an earlier day. Multiple devices and cleared storage affect counts.</small>
 <h3>Last seven days</h3>
 <table><thead><tr><th>Day</th><th>Visitors</th><th>Returning</th><th>Loads</th></tr></thead><tbody>
 <?php for($i=6;$i>=0;$i--):$stamp=strtotime("-$i days");$day=$days[date('Y-m-d',$stamp)]??[];?>
 <tr><td><?=date('j M',$stamp)?></td><td><?=$day['daily']??0?></td><td><?=$day['returning']??0?></td><td><?=$day['home']??0?></td></tr>
 <?php endfor?></tbody></table>
 <h3>Engagement</h3>
 <small>Change compares the last seven days including today with the previous seven. Month starts on <?=date('1 M')?>. Actions can repeat.</small>
 <table><thead><tr><th>Action</th><th>7 days</th><th>Change</th><th>Month</th></tr></thead><tbody>
 <?php foreach($metrics as $k=>$label):$n=$recent[$k]??0;$diff=$n-($previous[$k]??0);?>
 <tr><td><?=$label?></td><td><?=$n?></td><td><?=$diff>0?'+':''?><?=$diff?></td><td><?=$totals[$k]??0?></td></tr>
 <?php endforeach?></tbody></table>
 <h3>Top content · <?=date('F Y')?></h3>
 <small>Up to five per category since tracking began. Teaching views count displays for five seconds. Videos count YouTube poster clicks, outbound watch clicks and uploaded video plays. Plays and views do not measure completion. Chapter rankings require five opt-in opens.</small>
 <?php arsort($totals,SORT_NUMERIC);
 foreach(['teaching'=>'Teachings','music'=>'Music','video'=>'Videos','chapter'=>'Bible chapters'] as $kind=>$label):?>
 <h4><?=$label?></h4>
 <?php $found=0;foreach($totals as $key=>$n){
  if(!str_starts_with($key,$kind.':'))continue;
  $id=substr($key,strlen($kind)+1);
  if($kind==='chapter'){
   if($n<5)continue;
   [$b,$c]=explode('-',$id);$title=$books[$b].' '.$c;
  }else $title=$titles[$id]??null;
  if(!$title)continue;
  echo '<div style="display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid #eee4d3;padding:9px 0"><span style="overflow-wrap:anywhere">'.esc($title).'</span><b>'.$n.'</b></div>';
  if(++$found===5)break;
 }
 if(!$found)echo '<small>No qualifying activity yet.</small>';
 endforeach;
}
?>
<?php if(!$mediaOnly):?><details class="insights" id="audience"><summary>Audience dashboard · <?=date('F Y')?></summary>
<?php audienceDashboard($dir,$all)?></details><?php endif?>
<?php $profile=identity();function fieldValue($key){global $profile;return esc($profile[$key]??'');}?>
<?php
$library=[];$usage=[];$bytes=0;
foreach($all as $post){
 foreach(['cover','data'] as $ext){
    $owner=$post[$ext.'Ref']??$post['id'];
    if(!validId($owner)||!is_file("$dir/$owner.$ext"))continue;
    $usage[$owner.'.'.$ext][]=$post;
    if($owner!==$post['id'])continue;
    $size=filesize("$dir/$owner.$ext");$bytes+=$size;
    $kind=$ext==='cover'?'Cover':(['Books'=>'PDF','Music'=>'MP3','Podcasts'=>'MP3','Videos'=>'MP4'][$post['type']]??'File');
    $library[]=compact('owner','ext','kind','size','post');
 }
}
?>
<details class="insights" id="library"><summary>Media library · <?=count($library)?> files · <?=storageLabel($bytes)?></summary>
<p>Publication uploads only. Reused files count once. YouTube links, branding and community files are excluded.</p>
<a href="#new">Add files with a new publication ↓</a>
<small>Save a draft to keep a new upload private. Publishing a reused file makes that file public wherever it is published.</small>
<?php if($library):?>
<label>Find a file<input type="search" id="fileSearch" placeholder="Search by post title"></label>
<select id="format" aria-label="File format"><option value="">All formats</option><option>Cover</option><option>MP3</option><option>MP4</option><option>PDF</option></select>
<small id="fileCount" role="status"></small>
<div class="files">
<?php foreach($library as $file):
 $id=$file['owner'];$ext=$file['ext'];$kind=$file['kind'];$item=$file['post'];
 $url='panel.php?library=1&amp;'.($ext==='cover'?'cover':'media').'='.$id;
 $uses=$usage[$id.'.'.$ext];$public=count(array_filter($uses,fn($p)=>stage($p)==='Published'));?>
<article class="mediaCard" data-format="<?=$kind?>">
<small><?=$kind?> · <?=storageLabel($file['size'])?> · <?=$public?'In public use':'Private'?></small>
<h3><?=esc($item['title'])?></h3>
<?php if($kind==='Cover'):?><img loading="lazy" src="<?=$url?>" alt="Cover for <?=esc($item['title'])?>">
<?php elseif($kind==='MP3'):?><audio controls preload="none" src="<?=$url?>"></audio>
<?php elseif($kind==='MP4'):?><video controls playsinline preload="none" src="<?=$url?>"></video>
<?php else:?><a href="<?=$url?>">Download PDF</a><?php endif?>
<details><summary>Used in <?=count($uses)?> <?=count($uses)===1?'post':'posts'?></summary>
<?php foreach($uses as $use):?><p><a href="#entry-<?=$use['id']?>"><?=esc($use['title'])?></a> · <?=stage($use)?></p><?php endforeach?></details>
<button type="button" data-pick="<?=$id?>" data-section="<?=$ext==='cover'?'Cover':esc($item['type'])?>"><?=$ext==='cover'?'Use cover':'Use file'?></button>
</article>
<?php endforeach?></div>
<?php else:?><p>Uploaded covers, songs and videos will appear here.</p><?php endif?>
</details>
<?php if($isOwner):?><details class="insights" id="identity"><summary>Ministry identity &amp; contact details</summary>
<form method="post" enctype="multipart/form-data" id="branding"><?=$hidden?>
<p>Everything you save here is public. Use ministry contact details and images you have permission to share. Leave a field blank to use the default or hide it.</p>
<label>Welcome heading<input name="headline" maxlength="100" placeholder="Welcome to Apostle Paul Gospel" value="<?=fieldValue('headline')?>"></label>
<label>Short welcome message<textarea name="intro" maxlength="250" rows="3"><?=fieldValue('intro')?></textarea></label>
<?php foreach(['logo'=>'Logo · Square','banner'=>'Homepage banner · Wide landscape'] as $part=>$label):?>
<label><?=$label?><small>JPG, PNG or WebP · Up to 4 MB</small><input type="file" name="<?=$part?>" accept="image/jpeg,image/png,image/webp"></label>
<?php if(isset($profile[$part])):?><label><input type="checkbox" name="remove_<?=$part?>"> Remove current <?=$part?></label><?php endif?>
<?php endforeach?>
<label>Banner description for screen readers<input name="bannerAlt" maxlength="150" value="<?=fieldValue('bannerAlt')?>"></label>
<div id="brandPreview"><img id="logoSample" alt="Logo" src="<?=isset($profile['logo'])?'panel.php?identity=logo':'icon.php?size=192'?>"><h2></h2><p></p><img id="bannerSample" alt="Banner" <?=isset($profile['banner'])?'src="panel.php?identity=banner"':'hidden'?>></div>
<h3>Artist &amp; ministry profile</h3>
<a href="profile.html" target="_blank" rel="noopener">View public profile ↗</a>
<label>Artist or ministry name<input name="artist" maxlength="80" value="<?=fieldValue('artist')?>" placeholder="Apostle Paul Gospel"></label>
<small>The profile uses your banner, biography and contact details. Upload JPG, PNG or WebP images up to 4 MB each.</small>
<?php foreach(['portrait'=>'Portrait · Square','photo1'=>'Gallery 1','photo2'=>'Gallery 2','photo3'=>'Gallery 3'] as $part=>$label):?>
<label><?=$label?><input type="file" name="<?=$part?>" accept="image/jpeg,image/png,image/webp"></label>
<img id="<?=$part?>Sample" alt="<?=$label?>" style="max-width:100%;max-height:160px;border-radius:12px" <?=isset($profile[$part])?'src="panel.php?identity='.$part.'"':'hidden'?>>
<?php if(isset($profile[$part])):?><label><input type="checkbox" name="remove_<?=$part?>"> Remove <?=$label?></label><?php endif?>
<?php if($part!=='portrait'):?><label>Caption and image description<input name="<?=$part?>Alt" maxlength="150" value="<?=fieldValue($part.'Alt')?>"></label><?php endif?>
<?php endforeach?>
<label>About the ministry or biography<textarea name="bio" rows="5" maxlength="2500"><?=fieldValue('bio')?></textarea></label>
<label>Meeting location and times<textarea name="location" maxlength="250"><?=fieldValue('location')?></textarea></label>
<label>Public email<input type="email" name="email" maxlength="254" value="<?=fieldValue('email')?>"></label>
<label>Public phone<input type="tel" name="phone" maxlength="32" value="<?=fieldValue('phone')?>"></label>
<details><summary>Social media links</summary>
<?php foreach($channels as $k=>$label):?><label><?=$label?><input name="<?=$k?>" type="url" maxlength="600" placeholder="https://…" value="<?=fieldValue($k)?>"></label><?php endforeach?>
</details>
<div id="brandStatus" role="status"></div>
<button name="action" value="identity">Save ministry details</button></form></details>
<?php endif;if(!$mediaOnly):?><p><a href="ministry.php?manage=1">Events, broadcasts, announcements and analytics →</a></p><?php endif;if($isOwner):?><p><a href="community.php?review=1">Members, backups and comments →</a></p><?php endif?><div class="pair"><a href="#new">New publication</a><a href="#manage">Manage posts ↓</a></div>
<section id="new"><h2>New publication</h2>
<?php if(!$mediaOnly):?><button type="button" class="alt" id="writeDaily">Write a daily devotional</button><?php endif?>
<form id="editor" method="post" enctype="multipart/form-data"><?=$hidden?>
<label>Section<select name="type"><option>Teachings</option><?php if(!$mediaOnly):?><option>Devotional</option><?php endif?><option>Scripture</option><option>Videos</option><option>Music</option><option>Podcasts</option></select></label>
<label><span id="titleLabel">Title</span><input name="title" maxlength="100" required></label>
<label><input type="checkbox" name="featured" value="1"> Feature on homepage</label>
<small>For a featured sermon, choose Teachings or Videos and set the category to Sermon. The newest three appear first.</small>
<small hidden id="podcastHelp">Use Category for the show name. Upload one MP3 per episode. Episodes appear newest first in Podcasts.</small>
<label>Category (optional)<input name="category" list="publicationCategories" maxlength="40" placeholder="Faith, worship, Bible study…"></label>
<datalist id="publicationCategories"><option value="Exposing False Teachings &amp; Doctrines"><option value="Faith"><option value="Worship"><option value="Bible study"><option value="Sermon"></datalist>
<div id="videoFields"><label>Video source<select name="source"><option>YouTube</option><option>MP4</option></select></label>
<label>YouTube video or Shorts link<input type="url" name="youtube" placeholder="https://youtu.be/…"></label></div>
<label>Media library<select name="dataRef"><option value="">Upload a new file</option>
<?php foreach($library as $file):if($file['ext']!=='data')continue;?>
<option data-section="<?=esc($file['post']['type'])?>" value="<?=$file['owner']?>"><?=esc($file['post']['title'])?> · <?=$file['kind']?> · <?=storageLabel($file['size'])?></option>
<?php endforeach?></select></label>
<label><span id="fileLabel">Media file</span><input type="file" name="asset"></label>
<?php if(!$mediaOnly):?><datalist id="seriesNames"><?php foreach(array_unique(array_column(array_column($all,'series'),'name')) as $name):?><option value="<?=esc($name)?>"></option><?php endforeach?></datalist>
<div id="seriesFields"><?php sermonFields($all)?></div><?php endif?>
<datalist id="albumNames"><?php foreach(array_unique(array_column(array_column($all,'album'),'title')) as $name):?><option value="<?=esc($name)?>"></option><?php endforeach?></datalist>
<div id="albumFields" hidden><?php albumFields();lyricFields()?></div>
<div id="devFields" hidden>
<small>Today’s latest devotional appears on the homepage and Daily Walk until midnight in Lagos. Published entries remain in Teachings.</small>
<label>Scripture reference · KJV<input name="reference" maxlength="60" placeholder="Romans 8:1-3"></label>
<small>Use a full book name and up to 10 verses in one chapter. Preview to check the passage.</small>
</div>
<label><span id="textLabel">Text</span><textarea name="body" rows="4" maxlength="15000"></textarea></label>
<label>Prayer points · One per line<textarea name="prayers" maxlength="3000" rows="4"></textarea></label>

<label>Cover library<select name="coverRef"><option value="">No cover or upload a new one</option>
<?php foreach($library as $file):if($file['ext']!=='cover')continue;?>
<option value="<?=$file['owner']?>"><?=esc($file['post']['title'])?> · <?=storageLabel($file['size'])?></option>
<?php endforeach?></select></label>
<label>Cover or thumbnail (optional)<small>JPG, PNG or WebP · Up to 4 MB</small><input type="file" name="cover" accept="image/jpeg,image/png,image/webp"></label>
<img id="preview" hidden alt="Selected cover">
<p><small>Only publish material you can share publicly. Drafts remain private until published.</small></p>
<button type="button" id="previewPost" class="alt">Preview publication ↗</button>
<dialog id="sample"><button type="button" id="closeSample">Close preview</button><div></div></dialog>
<?php if(!$mediaOnly):?><details><summary>Schedule a release</summary><label>Release time in Lagos (WAT)<input type="datetime-local" name="release"></label><button name="action" value="schedule">Schedule publication</button></details><?php endif?>
<progress hidden id="meter" max="100" aria-label="Upload progress"></progress><div id="feedback" role="status"></div>
<div class="pair"><button name="action" value="draft"  class="alt">Save draft</button><?php if(!$mediaOnly):?><button name="action" value="publish">Publish now</button><?php else:?><small>Editors or the owner can publish your draft.</small><?php endif?></div></form></section>
<h2 id="manage">Manage posts</h2>
<?php if(!$all):?><p>Your first publication will appear here.</p><?php else:?>
<input type="search" id="filter" placeholder="Search title, category or section" aria-label="Search posts">
<div class="pair"><select id="state" aria-label="Status"><option value="">All statuses</option><option>Published</option><option>Scheduled</option><option>Draft</option></select>
<select id="kind" aria-label="Section filter"><option value="">All sections</option><option>Devotional</option><option>Scripture</option><option>Teachings</option><option>Music</option><option>Podcasts</option><option>Videos</option></select></div><small id="found" role="status"></small>
<?php endif?>
<?php foreach($all as $item):$state=stage($item);?>
<section id="entry-<?=$item['id']?>" class="entry" data-state="<?=$state?>" data-kind="<?=!empty($item['devotional'])?'Devotional':esc($item['type'])?>">
<div class="cardhead">
<?php if(!empty($item['cover'])&&$state==='Published'):?><img class="thumb" loading="lazy" alt="" src="?cover=<?=$item['id']?>">
<?php else:?><span class="thumb" aria-hidden="true"><?=['Books'=>'✦','Teachings'=>'“ ”','Scripture'=>'✝','Music'=>'♫','Podcasts'=>'◉','Videos'=>'▷'][$item['type']]??'✦'?></span><?php endif?>
<div><small><?=!empty($item['devotional'])?'Devotional':esc($item['type'])?> · <?=esc($item['category']??'')?> <?=!empty($item['featured'])?'★ Featured':''?></small>
<h2><?=esc($item['title'])?></h2>
<?php if(isset($item['album'])):?><small><?=esc($item['album']['title'])?> · Track <?=$item['album']['number']?></small><?php endif?>
<small><?=$state?><?=$state==='Draft'?'':' · '.date('j M Y, H:i',$item['date']).' WAT'?></small></div></div>
<?php if($state==='Published'):?><a href="<?=$item['type']==='Podcasts'?'podcasts.html#':'./#post-'?><?=esc($item['id'])?>">View on site ↗</a><?php endif?>
<?php if(!$mediaOnly):?><form method="post"><?=$hidden?><input type="hidden" name="id" value="<?=esc($item['id'])?>">
<details><summary><?=$item['type']==='Music'?'Edit track &amp; album':'Edit text'?></summary>
<?php if($item['type']==='Music'){albumFields($item['album']??[]);lyricFields($item['lyrics']??'');}?>
<label>Title<input name="title" value="<?=esc($item['title'])?>" maxlength="100"></label>
<label><input type="checkbox" name="featured" value="1" <?=!empty($item['featured'])?'checked':''?>> Feature on homepage</label>
<label>Category<input name="category" list="publicationCategories" value="<?=esc($item['category']??'')?>" maxlength="40"></label>
<?php if(!empty($item['devotional'])):?><label>Scripture reference<input name="reference" maxlength="60" value="<?=esc($item['devotional']['ref'])?>"></label>
<label>Prayer points<textarea name="prayers" rows="4" maxlength="3000"><?=esc($item['devotional']['prayers'])?></textarea></label><?php endif?>
<?php if($item['type']==='Teachings'&&empty($item['devotional']))sermonFields($all,$item['series']??[]);?>
<label>Text<textarea name="body" rows="6" maxlength="15000"><?=esc($item['body'])?></textarea></label>
<?php if($item['type']==='Books'):?><label>Preview<textarea name="excerpt" maxlength="5000"><?=esc($item['excerpt']??'')?></textarea></label><?php endif?>
<button name="action" value="edit">Save changes</button></details>
<?php if($state!=='Published'):?><details><summary><?=$state==='Scheduled'?'Change release time':'Schedule draft'?></summary>
<label>Release time in Lagos (WAT)<input type="datetime-local" name="release" value="<?=$state==='Scheduled'?date('Y-m-d\TH:i',$item['date']):''?>"></label>
<button name="action" value="reschedule">Save schedule</button></details><?php endif?>
<button class="alt" name="action" value="toggle"><?=['Scheduled'=>'Cancel schedule and keep draft','Published'=>'Unpublish','Draft'=>'Publish now'][$state]?></button></form><?php endif?></section>
<?php endforeach?>
<form method="post"><?=$hidden?><button name="action" value="logout">Sign out</button></form>
<script nonce="<?=$nonce?>">
const fields=document.querySelector('#editor').elements;
function display(field,show,required=false){
 field.closest('label').hidden=!show;field.disabled=!show;field.required=show&&required;
}
function adapt(){
 const type=fields.type.value,video=type==='Videos',youtube=video&&fields.source.value==='YouTube';
 const ext={Books:'pdf',Music:'mp3',Podcasts:'mp3',Videos:'mp4'}[type];
 display(fields.source,video);display(fields.youtube,youtube,true);
 for(const opt of fields.dataRef.options){
  opt.disabled=opt.hidden=!!opt.value&&opt.dataset.section!==type;
 }
 if(fields.dataRef.selectedOptions[0]?.disabled||youtube||!ext)fields.dataRef.value='';
 display(fields.dataRef,!!ext&&!youtube);
 display(fields.asset,!!ext&&!youtube&&!fields.dataRef.value,true);
 display(fields.cover,!fields.coverRef.value);
 fields.body.required=!ext;
 const daily=type==='Devotional';
 const album=document.querySelector('#albumFields');
 album.hidden=type!=='Music';
 album.querySelectorAll('input,textarea').forEach(el=>el.disabled=album.hidden);
 const series=document.querySelector('#seriesFields');
 if(series){series.hidden=type!=='Teachings';series.querySelectorAll('input,select').forEach(el=>el.disabled=series.hidden)}
 document.querySelector('#devFields').hidden=!daily;
 display(fields.reference,daily,true);display(fields.prayers,daily,true);
 document.querySelector('#podcastHelp').hidden=type!=='Podcasts';
 document.querySelector('#titleLabel').textContent=type==='Podcasts'?'Episode title':type==='Scripture'?'Scripture reference':'Title';
 document.querySelector('#textLabel').textContent=daily?'Reflection':ext?'Description (optional)':type==='Scripture'?'Passage':'Teaching';
 if(ext){
  if(fields.asset.accept!=='.'+ext)fields.asset.value='';
  fields.asset.accept='.'+ext;
  document.querySelector('#fileLabel').textContent=ext.toUpperCase()+' file · Up to 32 MB';
 }
}
fields.type.onchange=fields.source.onchange=fields.dataRef.onchange=adapt;adapt();
document.querySelector('#writeDaily')?.addEventListener('click',()=>{fields.type.value='Devotional';adapt();fields.title.focus()});
const image=document.querySelector('#preview');
fields.cover.onchange=()=>{
 if(image.src)URL.revokeObjectURL(image.src);
 image.hidden=!fields.cover.files.length;
 if(!image.hidden)image.src=URL.createObjectURL(fields.cover.files[0]);
};
fields.coverRef.onchange=()=>{
 adapt();
 if(fields.coverRef.value){image.src='panel.php?library=1&cover='+fields.coverRef.value;image.hidden=false}
 else fields.cover.onchange();
};
for(const field of [fields.asset,fields.cover])field.addEventListener('change',()=>{
 field.setCustomValidity(field.files[0]?.size>(field===fields.cover?4:32)*1048576?'This file exceeds the size limit.':'');
 field.reportValidity();
});
const $=s=>document.querySelector(s),form=$('#editor'),sample=$('#sample'),feedback=$('#feedback'),meter=$('#meter');
function filterPosts(){
 let count=0;
 for(const card of document.querySelectorAll('.entry')){
  card.hidden=!!(($('#state').value&&card.dataset.state!==$('#state').value)||($('#kind').value&&card.dataset.kind!==$('#kind').value)||!card.querySelector('.cardhead').textContent.toLowerCase().includes($('#filter').value.trim().toLowerCase()));
  if(!card.hidden)count++;
 }
 $('#found').textContent=count+' matching posts';
}
for(const input of document.querySelectorAll('#filter,#state,#kind'))input.oninput=filterPosts;
if($('#filter'))filterPosts();
let urls=[];
$('#previewPost').onclick=()=>{
 const box=sample.querySelector('div');box.replaceChildren();
 function add(tag,text=''){const node=document.createElement(tag);node.textContent=text;box.append(node);return node}
 function file(tag,asset){const el=add(tag);const src=URL.createObjectURL(asset);urls.push(src);el.src=src;return el}
 add('small',fields.type.value+' · '+(fields.category.value||'Preview'));
 add('h2',fields.title.value||'Untitled');
 if(fields.coverRef.value)add('img').src=image.src;
 else if(fields.cover.files[0])file('img',fields.cover.files[0]).alt='Cover';
 if(fields.type.value==='Devotional'){
  const quote=add('p','Checking the KJV passage…');
  fetch('panel.php',{method:'POST',body:new URLSearchParams({action:'previewVerse',csrf:fields.csrf.value,reference:fields.reference.value})})
   .then(r=>r.json()).then(d=>{quote.textContent=d?.verse?d.ref+' · KJV — '+d.verse:'Check your Scripture reference. Use up to ten verses in one chapter.'})
   .catch(()=>{quote.textContent='Could not load the passage. Check your connection.'});
 }
 if(fields.body.value)add('p',fields.body.value);
 if(fields.type.value==='Devotional'){add('h3','Prayer points');add('p',fields.prayers.value)}
 
 if(!fields.youtube.disabled&&fields.youtube.value){
  try{
   const u=new URL(fields.youtube.value);
   if(u.protocol!=='https:'||!['youtube.com','www.youtube.com','m.youtube.com','youtu.be'].includes(u.hostname))throw Error();
   const link=add('a','Preview on YouTube ↗');link.href=u.href;link.target='_blank';link.rel='noopener noreferrer';
  }catch{add('p','Check the YouTube link.')}
 }
 const asset=fields.asset.files[0];
 if(fields.dataRef.value){
  const src='panel.php?library=1&media='+fields.dataRef.value;
  if(fields.type.value==='Books')add('a','Download selected PDF').href=src;
  else {const player=add(fields.type.value==='Videos'?'video':'audio');player.src=src;player.controls=true}
 }else if(!fields.asset.disabled&&asset){
  if(fields.type.value==='Books')add('p','PDF · '+asset.name+' · '+(asset.size/1048576).toFixed(2)+' MB');
  else file(fields.type.value==='Videos'?'video':'audio',asset).controls=true;
 }
 sample.showModal();
};
$('#closeSample').onclick=()=>sample.close();
sample.onclose=()=>{sample.querySelector('div').replaceChildren();urls.forEach(url=>URL.revokeObjectURL(url));urls=[]};
let sending=false;
form.onsubmit=e=>{
 e.preventDefault();if(sending)return;
 const action=e.submitter?.value;
 if(!['draft','publish','schedule'].includes(action))return;
 if(action==='schedule'&&!fields.release.value){feedback.textContent='Choose a release time in Lagos.';fields.release.focus();return}
 const data=new FormData(form);data.set('action',action);
 const req=new XMLHttpRequest();
 req.open('POST','panel.php');req.setRequestHeader('X-Panel','upload');req.responseType='json';
 function lock(state){
  sending=state;meter.hidden=!state;
  for(const input of form.elements)if(input.matches('button,input,textarea,select'))input.disabled=state;
  if(!state)adapt();
 }
 lock(true);meter.removeAttribute('value');feedback.textContent='Sending…';
 req.upload.onprogress=event=>{
  if(event.lengthComputable){
   meter.value=Math.floor(100*event.loaded/event.total);
   feedback.textContent=meter.value===100?'Upload complete. Saving…':'Uploading · '+meter.value+'%';
  }
 };
 req.onload=()=>{
  if(req.response?.ok){location.assign('panel.php');return}
  lock(false);feedback.textContent=req.response?.message||(req.status===403?'Publication blocked (403). This may be a hosting security rule or an authentication problem. Your text is still here; copy it before refreshing.':'Could not save. Check the file size and connection.');
 };
 req.onerror=req.onabort=()=>{lock(false);feedback.textContent='Connection interrupted. Check Manage posts before retrying.'};
 const hasFiles=[...data.values()].some(value=>value instanceof File&&value.size>0);
 if(hasFiles)req.send(data);
 else {const body=new URLSearchParams();for(const [key,value] of data)if(typeof value==='string')body.append(key,value);req.send(body);}
};
if($('#branding')){
const branding=$('#branding'),brandFields=branding.elements;
function brandText(){
 $('#brandPreview h2').textContent=brandFields.headline.value.trim()||'Welcome to Apostle Paul Gospel';
 $('#brandPreview p').textContent=brandFields.intro.value;
}
brandText();branding.addEventListener('input',brandText);
for(const name of <?=json_encode($identityImages)?>){
 const input=brandFields[name],remove=brandFields['remove_'+name],image=$('#'+name+'Sample'),old=image.getAttribute('src');
 let url;
 function change(){
  if(url)URL.revokeObjectURL(url);
  const file=input.files[0];
  input.setCustomValidity(file?.size>4194304?'Choose an image up to 4 MB.':'');
  if(!input.reportValidity())return;
  if(file&&remove)remove.checked=false;
  const src=file?(url=URL.createObjectURL(file)):remove?.checked?(name==='logo'?'icon.php?size=192':null):old;
  image.hidden=!src;if(src)image.src=src;
 }
 input.onchange=change;
 if(remove)remove.onchange=()=>{if(remove.checked)input.value='';change()};
}
branding.addEventListener('invalid',e=>{const details=e.target.closest('details');if(details)details.open=true},true);
branding.onsubmit=async e=>{
 e.preventDefault();
 const btn=branding.querySelector('button'),status=$('#brandStatus'),data=new FormData(branding);
 data.set('action','identity');btn.disabled=true;status.textContent='Saving…';
 try{
  const r=await fetch('panel.php',{method:'POST',headers:{'X-Panel':'upload'},body:data});
  const result=await r.json();
  if(result.ok){location.assign('panel.php');return}
  status.textContent=result.message;
 }catch{status.textContent='Could not confirm the save. Check your connection and sign-in.'}
 btn.disabled=false;
};
}
function filterFiles(){
 let n=0;
 for(const card of document.querySelectorAll('.mediaCard')){
  card.hidden=!!(($('#format').value&&card.dataset.format!==$('#format').value)||!card.textContent.toLowerCase().includes($('#fileSearch').value.trim().toLowerCase()));
  if(!card.hidden)n++;
 }
 $('#fileCount').textContent=n+' matching files';
}
if($('#fileSearch')){
 $('#fileSearch').oninput=$('#format').onchange=filterFiles;filterFiles();
}
for(const link of document.querySelectorAll('.mediaCard a[href^="#entry-"]'))link.onclick=()=>{
 $('#filter').value=$('#state').value=$('#kind').value='';filterPosts();
};
for(const button of document.querySelectorAll('[data-pick]'))button.onclick=()=>{
 if(sending)return;
 const type=button.dataset.section;
 if(type==='Cover'){
  fields.coverRef.value=button.dataset.pick;
  fields.coverRef.onchange();
 }else{
  fields.type.value=type;
  if(type==='Videos')fields.source.value='MP4';
  fields.dataRef.value=button.dataset.pick;adapt();
 }
 $('#new').scrollIntoView();
};
if(location.hash==='#library')$('#library').open=true;
if(location.hash==='#audience'&&$('#audience'))$('#audience').open=true;
</script>
<?php endif;endif?></html>
