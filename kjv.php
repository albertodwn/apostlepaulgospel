<?php
ini_set('display_errors','0');
$dir=dirname(__DIR__).'/.apg-content';
$path=$dir.'/kjv-v1.json';
$hash='f627b3c24a617013a4514ab24b6dd1bb305b09af237994c018f74cb9c7e71f41';
if(!is_file($path)){
 $lock=fopen($path.'.lock','c');
 if(!$lock||!flock($lock,LOCK_EX)){http_response_code(503);exit;}
 clearstatcache();
 if(!is_file($path)&&function_exists('curl_init')){
  foreach(['https://cdn.jsdelivr.net/gh/thiagobodruk/bible@','https://raw.githubusercontent.com/thiagobodruk/bible/'] as $base){
   $curl=curl_init($base.'4df01c77a3d91e261db756e9230a77ad0f0bb582/json/en_kjv.json');
   curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_ENCODING=>'']);
   $data=curl_exec($curl);
   if(is_string($data)&&hash('sha256',$data)===$hash){
    if(file_put_contents($path.'.tmp',$data)===strlen($data))rename($path.'.tmp',$path);
    break;
   }
  }
 }
 fclose($lock);
}
if(!is_file($path)){http_response_code(503);exit;}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=2592000');
readfile($path);
