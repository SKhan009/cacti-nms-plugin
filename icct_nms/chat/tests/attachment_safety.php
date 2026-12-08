<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../services/AttachmentSafety.php';
use IcctChat\AttachmentSafety;
function fileData($name,$bytes){return ['filename'=>$name,'content'=>$bytes,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];}
function blocked($call,$label){try{$call();}catch(RuntimeException $e){echo "PASS: $label (".$e->getMessage().")\n";return;}throw new RuntimeException('Expected block: '.$label);}
$text=fileData('notes.txt',"Operations notes\nCheck router availability and ticket status.\n");
$checked=AttachmentSafety::inspect($text);$preview=AttachmentSafety::preview($text,$checked);
if($preview['text']!==$text['content']||$preview['kind']!=='text')throw new RuntimeException('Text preview mismatch');
echo "PASS: file checks and plain text preview\n";
$image=imagecreatetruecolor(8,8);ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
$file=fileData('picture.png',$png);$result=AttachmentSafety::preview($file,AttachmentSafety::inspect($file));
if(!str_starts_with($result['image'],'data:image/png;base64,'))throw new RuntimeException('Image preview missing');
echo "PASS: image checked and re-encoded\n";
blocked(fn()=>AttachmentSafety::inspect(fileData('picture.png','not an image')),'file type mismatch');
blocked(fn()=>AttachmentSafety::inspect(fileData('payload.html','<html><script>alert(1)</script></html>')),'active HTML blocked');
blocked(fn()=>AttachmentSafety::inspect(fileData('payload.svg','<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')),'SVG blocked');
$bad=$text;$bad['content'].='changed';blocked(fn()=>AttachmentSafety::inspect($bad),'integrity mismatch');
