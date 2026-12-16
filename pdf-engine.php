<?php
declare(strict_types=1);
ini_set('display_errors','0');
$worker=isset($_GET['worker']);
$file=$worker?'pdf.worker.min.mjs':'pdf.min.mjs';
$digest=$worker?'bd88805178a26c729db8c0107a5b630cb900ec070f4d8c7529a3e45530afd41d':'44ec6f011027ee77791386b66c14876a5fc29e20bf0433c07c6726fff7212b72';
$dir=dirname(__DIR__).'/.apg-content';
$path=$dir.'/4.10.38-'.$file;
function unavailable(){http_response_code(503);exit;}
if(!is_file($path)){
 $lock=fopen($path.'.lock','c');
 if(!$lock||!flock($lock,LOCK_EX))unavailable();
 clearstatcache();
 if(!is_file($path)){
  foreach(['https://cdn.jsdelivr.net/npm/','https://unpkg.com/'] as $base){
   $ch=curl_init($base.'pdfjs-dist@4.10.38/legacy/build/'.$file);
   curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_ENCODING=>'',CURLOPT_TIMEOUT=>15]);
   $bytes=curl_exec($ch);
   if(is_string($bytes)&&hash('sha256',$bytes)===$digest){
    if(file_put_contents($path.'.tmp',$bytes)===strlen($bytes))rename($path.'.tmp',$path);
    break;
   }
  }
 }
 fclose($lock);
}
if(!is_file($path)||hash_file('sha256',$path)!==$digest)unavailable();
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/javascript; charset=utf-8');
header('Cache-Control: public, max-age=604800');
readfile($path);
