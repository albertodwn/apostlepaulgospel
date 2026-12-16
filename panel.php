<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$nonce=bin2hex(random_bytes(16));
header("Content-Security-Policy: script-src 'nonce-$nonce'; img-src 'self' blob:; default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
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
    $feed=array_values(array_filter(items(),fn($x)=>$x['live']));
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
    foreach($feed as &$entry)$entry['weekLikes']=(int)($weekly[$entry['id']]??0);
    unset($entry);
    exit(json_encode($feed));
}
if(isset($_GET['cover'])){
    $id=$_GET['cover'];
    if(!validId($id)||!is_file("$dir/$id.json")||!is_file("$dir/$id.cover")){http_response_code(404);exit;}
    $row=json_decode(file_get_contents("$dir/$id.json"),true);
    if(empty($row['live'])||!in_array($row['cover']??'',['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}
    header('Content-Type: '.$row['cover']);
    readfile("$dir/$id.cover");exit;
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
    if(in_array($action,['publish','draft'],true)){
        $type=$_POST['type']??'';$title=trim($_POST['title']??'');$body=trim($_POST['body']??'');
        if(!in_array($type,['Scripture','Teachings','Music','Books','Videos'],true)||!$title||strlen($title)>400||strlen($body)>60000||!preg_match('//u',$title.$body))finish('Check the section, title and text length.');
        $id=bin2hex(random_bytes(16));
        $category=trim($_POST['category']??'');
        $excerpt=($type==='Books')?trim($_POST['excerpt']??''):'';
        if(strlen($category)>160||strlen($excerpt)>20000||!preg_match('//u',$category.$excerpt))finish('Check the category and excerpt length.');
        $cover='';
        $image=$_FILES['cover']??[];
        if(($image['error']??4)!==4){
            if($image['error']!==0||$image['size']>4*1024*1024)finish('Choose a cover smaller than 4 MB.');
            $info=@getimagesize($image['tmp_name']);
            $cover=$info['mime']??'';
            if(!in_array($cover,['image/jpeg','image/png','image/webp'],true)||$info[0]*$info[1]>24000000)finish('Use a JPG, PNG or WebP up to 24 megapixels.');
        }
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
        if($cover&&!move_uploaded_file($image['tmp_name'],"$dir/$id.cover")){
            if(is_file("$dir/$id.data"))unlink("$dir/$id.data");
            finish('Cover upload failed.');
        }
        $row=compact('id','type','title','body','youtube','cover','category','excerpt')+['featured'=>isset($_POST['featured']),'date'=>time(),'live'=>$action==='publish'];
    }elseif($action==='edit'&&validId($_POST['id']??'')){
        $id=$_POST['id'];
        if(!is_file("$dir/$id.json"))finish('Item unavailable.');
        $row=json_decode(file_get_contents("$dir/$id.json"),true);
        $row['featured']=isset($_POST['featured']);
        foreach(['title'=>400,'body'=>60000,'category'=>160,'excerpt'=>20000] as $key=>$max){
            $value=trim($_POST[$key]??$row[$key]??'');
            if(strlen($value)>$max||!preg_match('//u',$value))finish('Check the length of your text.');
            $row[$key]=$value;
        }
        if(!$row['title']||(!$row['body']&&in_array($row['type'],['Teachings','Scripture'],true)))finish('Title and text are required for readings.');

    }elseif($action==='toggle'&&validId($_POST['id']??'')){
        $id=$_POST['id'];if(!is_file("$dir/$id.json"))finish('Item unavailable.');
        $row=json_decode(file_get_contents("$dir/$id.json"),true);$row['live']=!$row['live'];
    }else finish('Choose a publishing action.');
    $temp=tempnam($dir,'pending');$data=json_encode($row,JSON_THROW_ON_ERROR);
    if(!$temp||file_put_contents($temp,$data)!==strlen($data)||!rename($temp,"$dir/$id.json"))finish('Could not save. Check storage.');
    if($row['live'])$_SESSION['viewPost']=$id;
    if($action==='draft')finish('Draft saved privately.');
    if($action==='edit')finish('Changes saved.');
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
body{margin:24px auto;padding:0 16px 52px}h1{font-size:clamp(30px,5vw,40px)}aside{padding:12px 18px}label,small{display:block}label{font-weight:600;font-size:14px}input,textarea,select{font:16px system-ui;min-width:0}button{font-weight:600}button:hover{cursor:pointer;filter:brightness(1.2)}
.stats,.pair{display:grid;gap:10px;grid-template-columns:repeat(3,1fr);margin:16px 0}.pair{grid-template-columns:1fr 1fr;margin:0}.stats div{background:#112340;color:white;border-radius:14px;padding:16px 10px;text-align:center;font-size:13px}.stats b{display:block;color:#f1c57f;font:32px Georgia;margin-bottom:4px}
[hidden]{display:none!important}.alt{background:#faf7ef;color:#112340;border:1px solid #c5b397}
summary{cursor:pointer;color:#815924;margin:14px 0}section button:last-child{margin-bottom:0}img{max-width:100%;max-height:160px;border-radius:10px}
input[type=checkbox]{width:20px;height:20px;display:inline;vertical-align:middle;margin:6px 6px 8px 0}</style>
<a href="./">← Apostle Paul Gospel</a><h1>Publishing panel</h1>
<?php if(isset($_SESSION['message'])){echo '<aside role="status">'.esc($_SESSION['message']).'</aside>';unset($_SESSION['message']);}?>
<?php if($admin&&isset($_SESSION['viewPost'])):?>
<p><a href="./#post-<?=esc($_SESSION['viewPost'])?>">View on site ↗</a></p>
<?php unset($_SESSION['viewPost']);endif?>
<?php if(!$admin):?>
<section><h2><?=$first?'Set up your administrator account':'Administrator sign in'?></h2>
<form method="post"><?=$hidden?>
<?php if($first):?><label>Private setup code<input type="password" name="code" autocomplete="off" required></label><?php endif?>
<label><?=$first?'Create a password (14–72 bytes)':'Password'?><input type="password" name="password" autocomplete="<?=$first?'new':'current'?>-password" required></label>
<button><?=$first?'Create account':'Sign in'?></button></form></section>
<?php else:?>
<?php $all=items();$count=count(array_filter($all,fn($item)=>$item['live']));?>
<div class="stats"><div><b><?=count($all)?></b>Total posts</div><div><b><?=$count?></b>Published</div><div><b><?=count($all)-$count?></b>Private</div></div>
<p><a href="ministry.php?manage=1">Events, broadcasts, announcements and analytics →</a></p><p><a href="community.php?review=1">Members, backups and comments →</a></p><div class="pair"><a href="#new">New publication</a><a href="#manage">Manage posts ↓</a></div>
<section id="new"><h2>New publication</h2>
<form id="editor" method="post" enctype="multipart/form-data"><?=$hidden?>
<label>Section<select name="type"><option>Teachings</option><option>Scripture</option><option>Videos</option><option>Music</option><option>Books</option></select></label>
<label><span id="titleLabel">Title</span><input name="title" maxlength="100" required></label>
<label><input type="checkbox" name="featured" value="1"> Feature on homepage</label>
<small>For a featured sermon, choose Teachings or Videos and set the category to Sermon. The newest three appear first.</small>
<label>Category (optional)<input name="category" maxlength="40" placeholder="Faith, worship, Bible study…"></label>
<div id="videoFields"><label>Video source<select name="source"><option>YouTube</option><option>MP4</option></select></label>
<label>YouTube video or Shorts link<input type="url" name="youtube" placeholder="https://youtu.be/…"></label></div>
<label><span id="fileLabel">Media file</span><input type="file" name="asset"></label>
<label><span id="textLabel">Text</span><textarea name="body" rows="4" maxlength="15000"></textarea></label>
<label>Book preview (optional)<textarea name="excerpt" rows="4" maxlength="5000"></textarea></label>
<label>Cover or thumbnail (optional)<small>JPG, PNG or WebP · Up to 4 MB</small><input type="file" name="cover" accept="image/jpeg,image/png,image/webp"></label>
<img id="preview" hidden alt="Selected cover">
<p><small>Only publish material you can share publicly. Drafts remain private until published.</small></p>
<div class="pair"><button name="action" value="draft" class="alt">Save draft</button><button name="action" value="publish">Publish now</button></div></form></section>
<h2 id="manage">Manage posts</h2>
<?php if(!$all):?><p>Your first publication will appear here.</p><?php else:?>
<input type="search" id="filter" placeholder="Search title, category or section" aria-label="Search posts">
<?php endif?>
<?php foreach($all as $item):?>
<section class="entry"><small><?=esc($item['type'])?> · <?=esc($item['category']??'')?> · <?=$item['live']?'Published':'Private'?></small><h2><?=esc($item['title'])?></h2>
<?php if($item['live']):?><a href="./#post-<?=esc($item['id'])?>">View on site ↗</a><?php endif?>
<form method="post"><?=$hidden?><input type="hidden" name="id" value="<?=esc($item['id'])?>">
<details><summary>Edit text</summary>
<label>Title<input name="title" value="<?=esc($item['title'])?>" maxlength="100"></label>
<label><input type="checkbox" name="featured" value="1" <?=!empty($item['featured'])?'checked':''?>> Feature on homepage</label>
<label>Category<input name="category" value="<?=esc($item['category']??'')?>" maxlength="40"></label>
<label>Text<textarea name="body" rows="6" maxlength="15000"><?=esc($item['body'])?></textarea></label>
<?php if($item['type']==='Books'):?><label>Preview<textarea name="excerpt" maxlength="5000"><?=esc($item['excerpt']??'')?></textarea></label><?php endif?>
<button name="action" value="edit">Save changes</button></details>
<button class="alt" name="action" value="toggle"><?=$item['live']?'Unpublish':'Publish'?></button></form></section>
<?php endforeach?>
<form method="post"><?=$hidden?><button name="action" value="logout">Sign out</button></form>
<script nonce="<?=$nonce?>">
const fields=document.querySelector('#editor').elements;
function display(field,show,required=false){
 field.closest('label').hidden=!show;field.disabled=!show;field.required=show&&required;
}
function adapt(){
 const type=fields.type.value,video=type==='Videos',youtube=video&&fields.source.value==='YouTube';
 const ext={Books:'pdf',Music:'mp3',Videos:'mp4'}[type];
 display(fields.source,video);display(fields.youtube,youtube,true);
 display(fields.asset,!!ext&&!youtube,true);display(fields.excerpt,type==='Books');
 fields.body.required=!ext;
 document.querySelector('#titleLabel').textContent=type==='Scripture'?'Scripture reference':'Title';
 document.querySelector('#textLabel').textContent=ext?'Description (optional)':type==='Scripture'?'Passage':'Teaching';
 if(ext){
  if(fields.asset.accept!=='.'+ext)fields.asset.value='';
  fields.asset.accept='.'+ext;
  document.querySelector('#fileLabel').textContent=ext.toUpperCase()+' file · Up to 32 MB';
 }
}
fields.type.onchange=fields.source.onchange=adapt;adapt();
const image=document.querySelector('#preview');
fields.cover.onchange=()=>{
 if(image.src)URL.revokeObjectURL(image.src);
 image.hidden=!fields.cover.files.length;
 if(!image.hidden)image.src=URL.createObjectURL(fields.cover.files[0]);
};
for(const field of [fields.asset,fields.cover])field.addEventListener('change',()=>{
 field.setCustomValidity(field.files[0]?.size>(field===fields.cover?4:32)*1048576?'This file exceeds the size limit.':'');
 field.reportValidity();
});
document.querySelector('#filter')?.addEventListener('input',e=>{
 document.querySelectorAll('.entry').forEach(card=>card.hidden=!card.textContent.toLowerCase().includes(e.target.value.trim().toLowerCase()));
});
</script>
<?php endif?></html>
