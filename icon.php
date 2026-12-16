<?php
$size=(int)($_GET['size']??192);
if(!in_array($size,[180,192,512],true))$size=192;
header('Content-Type: image/png');
header('Cache-Control: public, max-age=604800');
function chunkPng($type,$bytes){
 return pack('N',strlen($bytes)).$type.$bytes.pack('N',crc32($type.$bytes));
}
$data='';
for($y=0;$y<$size;$y++){
 $data.="\0";
 $v=$y/$size;
 $t=min(1,$v*1.3);
 $gold=pack('CCC',255,235-56*$t,173-80*$t);
 for($x=0;$x<$size;$x++){
  $u=$x/$size-.5;$d=$u*$u+($v-.49)**2;
  $cross=(abs($u)<.037&&$v>.245&&$v<.76)||(abs($u)<.17&&abs($v-.40)<.034);
  $lit=($d<.105&&$v<.665+.09*sin(8*$u))||($d>.129&&$d<.134);
  $data.=$lit&&!$cross?$gold:"\x11\x23\x40";
 }
}
echo "\x89PNG\r\n\x1a\n".chunkPng('IHDR',pack('NNCCCCC',$size,$size,8,2,0,0,0)).chunkPng('IDAT',gzcompress($data)).chunkPng('IEND','');
