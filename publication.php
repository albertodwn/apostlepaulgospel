<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src 'self'; style-src 'unsafe-inline'; img-src 'self' https://i.ytimg.com; frame-src https://www.youtube-nocookie.com; media-src 'self'; frame-ancestors 'none'; base-uri 'none'");
const SITE='https://apostlepaulgospel.online/';
function out($text){return htmlspecialchars((string)$text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function publication($id){
 if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return null;
 $file=dirname(__DIR__).'/.apg-content/'.$id.'.json';
 $row=json_decode((string)@file_get_contents($file),true);
 if(($row['id']??null)!==$id||empty($row['live'])||!is_numeric($row['date']??null)||$row['date']>time()||empty($row['title']))return null;
 if(!in_array($row['type']??null,['Teachings','Videos','Music','Podcasts','Books','Scripture'],true))return null;
 return $row;
}
function videoInfo($row){
 if(($row['type']??'')!=='Videos')return null;
 $id=$row['id'];
 $yt=preg_match('/^[a-zA-Z0-9_-]{11}$/D',$row['youtube']??'')?$row['youtube']:'';
 $thumbnail=!empty($row['cover'])?SITE.'panel.php?cover='.$id:($yt?'https://i.ytimg.com/vi/'.$yt.'/hqdefault.jpg':'');
 if(!$thumbnail)return null;
 $description=preg_replace('/\s+/u',' ',trim($row['body']??''))?:'Watch '.$row['title'].' on Apostle Paul Gospel.';
 if(preg_match('/^(.{1,1000}).+$/u',$description,$m))$description=$m[1].'…';
 return ['@context'=>'https://schema.org','@type'=>'VideoObject','name'=>$row['title'],
  'thumbnailUrl'=>$thumbnail,'description'=>$description,'uploadDate'=>gmdate('c',(int)$row['date']),
  'url'=>SITE.'publication.php?id='.$id]+($yt?['embedUrl'=>'https://www.youtube-nocookie.com/embed/'.$yt]:['contentUrl'=>SITE.'panel.php?media='.$id]);
}
function catalog(){
 $list=[];
 foreach(glob(dirname(__DIR__).'/.apg-content/*.json')?:[] as $file){
  $r=publication(basename($file,'.json'));
  if($r)$list[]=['video'=>videoInfo($r),'title'=>$r['title'],'type'=>$r['type'],'date'=>$r['date'],'id'=>$r['id']];
 }
 usort($list,fn($a,$b)=>$b['date']<=>$a['date']);
 return $list;
}
if(defined('APG_SITEMAP')){
 header('Content-Type: application/xml; charset=utf-8');
 echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">';
 foreach(['','publication.php','bible.html','journey.html','profile.html','radio.html','ministry.php','podcasts.html','series.html','albums.html','privacy.html','terms.html'] as $page)
  echo '<url><loc>'.SITE.$page.'</loc></url>';
 foreach(catalog() as $item){
  echo '<url><loc>'.SITE.'publication.php?id='.$item['id'].'</loc>';
  if($v=$item['video']){
   echo '<video:video>';
   $fields=['thumbnail_loc'=>'thumbnailUrl','title'=>'name','description'=>'description','player_loc'=>'embedUrl','content_loc'=>'contentUrl','publication_date'=>'uploadDate'];
   foreach($fields as $tag=>$key)if(isset($v[$key])){
    $text=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',$v[$key]);
    echo "<video:$tag>".htmlspecialchars($text,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</video:$tag>";
   }
   echo '</video:video>';
  }
  echo '</url>';
 }
 exit('</urlset>');
}
$id=$_GET['id']??null;
$p=$id===null?null:publication($id);
if($id!==null&&!$p){
 http_response_code(404);header('X-Robots-Tag: noindex');
 exit('<title>Publication unavailable</title><p>This publication is unavailable. <a href="publication.php">Browse the library</a></p>');
}
$url=SITE.'publication.php'.($p?'?id='.$id:'');
$title=$p['title']??'Publication library';
$type=$p['type']??'Library';
$body=trim($p['body']??'');
$desc=$body?:($p?$title.' · '.$type.' from Apostle Paul Gospel':'Browse Scripture, teachings, music, books, podcasts and videos from Apostle Paul Gospel.');
$desc=preg_replace('/\s+/u',' ',$desc);
if(preg_match('/^(.{1,155}).{2,}$/u',$desc,$m))$desc=rtrim($m[1]).'…';
$image=SITE.'icon.php?size=512';
if(!empty($p['cover']))$image=SITE.'panel.php?cover='.$id;
elseif(preg_match('/^[a-zA-Z0-9_-]{11}$/D',$p['youtube']??''))$image='https://i.ytimg.com/vi/'.$p['youtube'].'/hqdefault.jpg';
$video=videoInfo($p);
if($video)$image=$video['thumbnailUrl'];
$target=match($type){
 'Videos'=>'./#video-'.$id,'Podcasts'=>'podcasts.html#'.$id,
 default=>!empty($p['series'])?'series.html#episode-'.$id:'./#post-'.$id
};
$label=match($type){'Videos'=>'Open Videos in app','Music'=>'Play music','Podcasts'=>'Listen to episode','Books'=>'Open book',default=>'Open in app'};
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=out($title)?> · Apostle Paul Gospel</title>
<link rel="canonical" href="<?=$url?>">
<meta name="description" content="<?=out($desc)?>">
<meta property="og:site_name" content="Apostle Paul Gospel">
<?php if($video):?>
<script type="application/ld+json"><?=json_encode($video,JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)?></script>
<?php endif?>
<meta property="og:type" content="<?=$type==='Videos'?'video.other':($p?'article':'website')?>">
<meta property="og:title" content="<?=out($title)?>">
<meta property="og:description" content="<?=out($desc)?>">
<meta property="og:url" content="<?=$url?>">
<meta property="og:image" content="<?=out($image)?>">
<meta name="twitter:card" content="<?=$image===SITE.'icon.php?size=512'?'summary':'summary_large_image'?>">
<style>
body{margin:0;background:#0c1629;color:#fff9ec;font:17px/1.65 system-ui}main{width:min(90%,680px);margin:2rem auto 5rem;overflow-wrap:anywhere}
a,small{color:#efc27c}small{display:block;margin-top:2rem;letter-spacing:.12em;text-transform:uppercase}
h1,h2{font:normal clamp(2rem,6vw,3rem)/1.16 Georgia,serif;margin:.6rem 0 1.6rem}
.watch{width:100%;display:block;aspect-ratio:16/9;background:#000;border:0;border-radius:14px;margin:0 0 1.25rem}
.watchTitle{font-size:clamp(1.5rem,4vw,2.2rem);line-height:1.2}
img{display:block;max-width:100%;max-height:42vh;border-radius:16px;margin:1rem auto}
.action{display:inline-block;background:#efc27c;color:#112340;padding:.75rem 1.4rem;border-radius:2rem;font-weight:bold;text-decoration:none}
p{white-space:pre-line}article,footer{margin-top:2rem;border-top:1px solid #40506a}article a{font:1.6rem Georgia;color:inherit}footer{padding-top:1rem}
</style></head><body><main>
<a href="./">← Apostle Paul Gospel</a>
<small><?=out($type)?><?=$p?' · '.gmdate('j M Y',(int)$p['date']+3600):''?></small>
<h1<?=$type==='Videos'?' class="watchTitle"':''?>><?=out($title)?></h1>
<?php if($p):?>
<?php if(isset($video['embedUrl'])):?>
<iframe class="watch" src="<?=out($video['embedUrl'])?>" title="<?=out($title)?>" referrerpolicy="strict-origin-when-cross-origin" allow="encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe>
<p><a href="https://youtu.be/<?=out($p['youtube'])?>">Watch on YouTube ↗</a></p>
<?php elseif($type==='Videos'):?>
<video class="watch" controls playsinline preload="none" src="panel.php?media=<?=$id?>"<?php if($video):?> poster="<?=out($image)?>"<?php endif?>></video>
<?php elseif($image!==SITE.'icon.php?size=512'):?><img src="<?=out($image)?>" alt=""><?php endif?>
<a class="action" href="<?=out($target)?>"><?=$label?> →</a>
<?php if(!empty($p['devotional'])):?><blockquote><?=out($p['devotional']['verse'])?> — <?=out($p['devotional']['ref'])?></blockquote><?php endif?>
<p><?=out($body)?></p>
<footer><a href="publication.php">Browse all publications</a></footer>
<?php else:?>
<p><?=out($desc)?></p>
<?php foreach(catalog() as $item):?>
<article><small><?=out($item['type'])?> · <?=gmdate('j M Y',(int)$item['date']+3600)?></small><a href="publication.php?id=<?=$item['id']?>"><?=out($item['title'])?></a></article>
<?php endforeach;endif?>
</main><script src="/audience.js" <?php if($p):?>data-item="<?=out($id)?>" data-kind="<?=out($type)?>"<?php endif?>></script></body></html>
