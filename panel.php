<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
umask(0077);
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
function items(){
    global $dir;
    $rows=[];
    foreach(glob("$dir/*.json") as $path){
        $row=json_decode(file_get_contents($path),true);
        if($row)$rows[]=$row;
    }
    usort($rows,fn($a,$b)=>$b['date']<=>$a['date']);
    return $rows;
}
if(isset($_GET['feed'])){
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(array_values(array_filter(items(),fn($x)=>$x['live']))));
}
if(isset($_GET['media'])){
    $id=$_GET['media'];
    if(!validId($id)||!is_file("$dir/$id.json")){http_response_code(404);exit;}
    $row=json_decode(file_get_contents("$dir/$id.json"),true);
    $file="$dir/$id.data";
    if(!$row['live']||!is_file($file)){http_response_code(404);exit;}
    $audio=$row['type']==='Music';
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
$admin=!$first&&($_SESSION['until']??0)>time();
if($admin)$_SESSION['until']=time()+3600;
function finish($msg){
    $_SESSION['message']=$msg;
    header('Location: panel.php',true,303);exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals($token,$_POST['csrf']??'')){http_response_code(403);exit('Refresh the panel and try again. Check the file size if uploading.');}
    $action=$_POST['action']??'';
    if($action==='logout'){session_destroy();header('Location: panel.php');exit;}
    if(!$admin){
        $pw=$_POST['password']??'';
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
        session_regenerate_id(true);unset($_SESSION['csrf']);$_SESSION['until']=time()+3600;finish('Signed in.');
    }
    if($action==='publish'){
        $type=$_POST['type']??'';$title=trim($_POST['title']??'');$body=trim($_POST['body']??'');
        if(!in_array($type,['Scripture','Teachings','Music','Books','Videos'],true)||!$title||strlen($title)>400||strlen($body)>60000||!preg_match('//u',$title.$body))finish('Check the section, title and text length.');
        $id=bin2hex(random_bytes(16));
        $youtube='';
        if($type==='Videos'&&trim($_POST['youtube']??'')!==''){
            if(($_FILES['asset']['error']??4)!==4)finish('Choose either a YouTube link or an MP4, then try again.');
            $youtube=youtubeId($_POST['youtube']);
            if(!$youtube)finish('Paste a full HTTPS YouTube video or Shorts link, including the video ID.');
        }elseif(in_array($type,['Music','Books','Videos'],true)){
            $u=$_FILES['asset']??[];
            if(($u['error']??1)!==0||!$u['size']||$u['size']>32*1024*1024)finish('Choose a file within the upload limit.');
            $expected=['Music'=>'audio/mpeg','Books'=>'application/pdf','Videos'=>'video/mp4'][$type];
            if((new finfo(FILEINFO_MIME_TYPE))->file($u['tmp_name'])!==$expected)finish('Choose an MP3 for Music, a PDF for Books or an MP4 for Videos.');
            if(!move_uploaded_file($u['tmp_name'],"$dir/$id.data"))finish('Could not store the file.');
        }elseif(!$body)finish('Enter the passage or teaching.');
        $row=compact('id','type','title','body','youtube')+['date'=>time(),'live'=>true];
    }elseif($action==='toggle'&&validId($_POST['id']??'')){
        $id=$_POST['id'];if(!is_file("$dir/$id.json"))finish('Item unavailable.');
        $row=json_decode(file_get_contents("$dir/$id.json"),true);$row['live']=!$row['live'];
    }else finish('Choose a publishing action.');
    $temp=tempnam($dir,'pending');$data=json_encode($row,JSON_THROW_ON_ERROR);
    if(!$temp||file_put_contents($temp,$data)!==strlen($data)||!rename($temp,"$dir/$id.json"))finish('Could not save. Check storage.');
    finish($row['live']?'Published to the website.':'Hidden from the website.');
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Publisher · Apostle Paul Gospel</title>
<style>
*{box-sizing:border-box}body{background:#faf7ef;color:#112340;margin:5vh auto;padding:0 5%;max-width:810px;font:16px/1.55 system-ui}
h1,h2{font:normal 34px Georgia;margin:16px 0}h2{font-size:24px}section{padding:clamp(16px,4vw,36px);border:1px solid #ded5c2;border-radius:20px;background:white;margin:20px 0;overflow-wrap:anywhere}
input,select,textarea,button{display:block;width:100%;font:inherit;border:1px solid #bcb5a7;padding:12px;border-radius:10px;margin:6px 0 18px;background:#fff;color:inherit}
button{background:#112340;color:#fff;border:0;cursor:pointer}a{color:#80521c}aside{background:#112340;color:#f1c57f;padding:26px;border-radius:16px}small{color:#735326}
</style>
<a href="./">← Apostle Paul Gospel</a><h1>Publishing panel</h1>
<?php if(isset($_SESSION['message'])){echo '<aside role="status">'.esc($_SESSION['message']).'</aside>';unset($_SESSION['message']);}?>
<?php if(!$admin):?>
<section><h2><?=$first?'Set up your administrator account':'Administrator sign in'?></h2>
<form method="post"><?=$hidden?>
<?php if($first):?><label>Private setup code<input type="password" name="code" autocomplete="off" required></label><?php endif?>
<label><?=$first?'Create a password (14–72 bytes)':'Password'?><input type="password" name="password" autocomplete="<?=$first?'new':'current'?>-password" required></label>
<button><?=$first?'Create account':'Sign in'?></button></form></section>
<?php else:?>
<section><h2>New publication</h2>
<form method="post" enctype="multipart/form-data"><?=$hidden?>
<label>Section<select name="type"><option>Teachings</option><option>Scripture</option><option>Music</option><option>Books</option><option>Videos</option></select></label>
<label>Title or scripture reference<input name="title" maxlength="100" required></label>
<label>Teaching, passage or description<textarea name="body" rows="7" maxlength="15000"></textarea></label>
<label>Videos · YouTube link (preferred)<input type="url" name="youtube" placeholder="https://youtu.be/…"></label>
<small>For a direct video upload, leave the link blank and select one MP4. Use H.264 video with AAC audio for broad playback support.</small>
<label>Upload MP4, MP3 or PDF<input name="asset" type="file" accept=".pdf,.mp3,.mp4,video/mp4"></label>
<small>Up to 32 MB. Server upload limit <?=esc(ini_get('upload_max_filesize'))?>, request limit <?=esc(ini_get('post_max_size'))?>. Text sections ignore files.</small>
<p>Published items are public. Only upload material you have permission to distribute.</p>
<button name="action" value="publish">Publish now</button></form></section>
<h2>Manage publications</h2>
<?php foreach(items() as $item):?>
<section><small><?=esc($item['type'])?> · <?=$item['live']?'Published':'Hidden'?></small><h2><?=esc($item['title'])?></h2>
<form method="post"><?=$hidden?><input type="hidden" name="id" value="<?=esc($item['id'])?>"><button name="action" value="toggle"><?=$item['live']?'Unpublish':'Republish'?></button></form></section>
<?php endforeach?>
<form method="post"><?=$hidden?><button name="action" value="logout">Sign out</button></form>
<?php endif?></html>
