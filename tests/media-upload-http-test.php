<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/image-upload.php';
$directory=sys_get_temp_dir().'/gnci-media-http-'.bin2hex(random_bytes(8));mkdir($directory);mkdir($directory.'/archive');
$server=null;$checks=0;
function uploadCheck(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
try{
    $png=$directory.'/source.png';$image=imagecreatetruecolor(320,200);imagealphablending($image,false);imagesavealpha($image,true);
    imagefill($image,0,0,imagecolorallocatealpha($image,40,90,180,60));imagepng($image,$png);$webp=$directory.'/source.webp';imagewebp($image,$webp,80);unset($image);
    $token=bin2hex(random_bytes(24));$port=random_int(18000,28000);$log=$directory.'/server.log';
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,__DIR__.'/media-upload-http-router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__),array_merge(getenv(),['GNCI_MEDIA_TEST_TOKEN'=>$token,'GNCI_MEDIA_TEST_ARCHIVE'=>$directory.'/archive']));
    fclose($pipes[0]);for($end=microtime(true)+5;microtime(true)<$end;){$ready=@fsockopen('127.0.0.1',$port,$errno,$error,.1);if($ready){fclose($ready);break;}usleep(50000);}
    $request=static function(string $module,string $file,string $name)use($port,$token):array{
        $curl=curl_init('http://127.0.0.1:'.$port.'/');curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Media-Test: '.$token],CURLOPT_POSTFIELDS=>['module'=>$module,'file'=>new CURLFile($file,'application/octet-stream',$name),'image_framing'=>json_encode([hash_file('sha256',$file)=>['x'=>25,'y'=>65,'zoom'=>1.3]])]]);
        $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);return [$status,json_decode($body,true),$body];
    };
    $modules=['announcement','news','hero','program-banner','program-card','community','achievement','payment','department_banner','logo','program_image','enrollment_illustration','history_image','facility_image','dean_photo','president_photo','homepage_image','admin_photo'];
    foreach($modules as $module){
        [$status,$result,$body]=$request($module,$png,'source.png');uploadCheck($status===200,"$module upload failed: $body");
        uploadCheck($result['type']==='image/webp'&&str_ends_with($result['path'],'.webp'),"$module wrong stored format");
        uploadCheck($result['width']===320&&$result['height']===200&&$result['original_kept'],"$module lost dimensions/original");
        uploadCheck((float)$result['framing']['position_x']===25.0&&(float)$result['framing']['zoom']===1.3,"$module lost crop settings");
        if($result['row'])uploadCheck($result['row']['file_type']==='webp'&&(int)$result['row']['file_size']===$result['size']&&$result['row']['file_path']===$result['path'],"$module DB metadata mismatch");
        [$status,$result,$body]=$request($module,$webp,'source.webp');uploadCheck($status===200&&$result['hash']===hash_file('sha256',$webp),"$module reencoded WebP: $body");
        echo "$module: multipart PNG -> WebP, retained original, framing, existing WebP OK\n";
    }
    [$status,$result,$body]=$request('avatar',$png,'source.png');uploadCheck($status===200&&$result['type']==='image/webp','Avatar failed: '.$body);
    [$status,$result,$body]=$request('program-poster',$png,'source.png');uploadCheck($status===200&&$result['type']==='image/webp','Program video poster failed: '.$body);
    $bad=$directory.'/fake.png';file_put_contents($bad,'<?php echo 1;');
    foreach($modules as $module){[$status]=$request($module,$bad,'fake.png');uploadCheck($status===422,"$module accepted a renamed script");}
    $videos=glob(__DIR__.'/../uploads/hero-slides/*.mp4');
    if($videos)foreach(['hero','program-banner'] as $module){[$status,$result,$body]=$request($module,$videos[0],'video.mp4');uploadCheck($status===200&&$result['hash']===hash_file('sha256',$videos[0]),"$module changed or refused existing MP4: $body");}
    echo "Passed $checks multipart checks; temporary tables and a disposable poster schema only.\n";
}finally{
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    foreach(glob($directory.'/archive/*') as $file)unlink($file);rmdir($directory.'/archive');
    foreach(glob($directory.'/*') as $file)unlink($file);rmdir($directory);
}
