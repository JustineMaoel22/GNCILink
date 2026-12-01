<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/image-upload.php';
$path=tempnam(sys_get_temp_dir(),'gnci-fallback-');$output=$path.'.webp';
try{
    if(function_exists('imagecreatetruecolor')){
        $image=imagecreatetruecolor(16,16);imagepng($image,$path);unset($image);$hash=hash_file('sha256',$path);
        if(mediaImageWebp($path,$output)||is_file($output)||hash_file('sha256',$path)!==$hash)throw new RuntimeException('Missing encoder fallback modified original.');
        echo "PASS: valid image retains original bytes without a WebP encoder.\n";
    }else{
        file_put_contents($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aN1sAAAAASUVORK5CYII='));
        try{mediaImageValidate($path);throw new LogicException('Missing decoder accepted unchecked pixels.');}
        catch(InvalidArgumentException $e){echo "PASS: missing image decoder reports an actionable error.\n";}
    }
}finally{unlink($path);if(is_file($output))unlink($output);}
