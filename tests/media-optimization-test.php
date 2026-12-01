<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/image-upload.php';
$directory = sys_get_temp_dir() . '/gnci-media-' . bin2hex(random_bytes(8)); mkdir($directory);
$checks = 0;
function mediaCheck(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function mediaReject(callable $call, string $message): void { try { $call(); } catch (InvalidArgumentException $e) { mediaCheck(true, $message); return; } throw new RuntimeException($message); }
try {
    foreach (['png','jpeg','webp'] as $format) foreach ([false,true] as $alpha) {
        $path = "$directory/$format-" . (int)$alpha . '.' . $format;
        $image = imagecreatetruecolor(1600,900); imagealphablending($image,false);imagesavealpha($image,true);
        for($x=0;$x<1600;$x++) imagefilledrectangle($image,$x,0,$x,899,imagecolorallocatealpha($image,$x%256,80,($x*3)%256,$alpha?80:0));
        if(function_exists('image'.$format))('image'.$format)($image,$path);
        else { $fixture=new Imagick();$fixture->newImage(1600,900,'green','webp');$fixture->writeImage($path);$fixture->clear(); }
        unset($image);
        $hash = hash_file('sha256',$path); $before=filesize($path);$target=$path.'.webp';
        $converted=mediaImageWebp($path,$target,80);
        mediaCheck(hash_file('sha256',$path)===$hash,'Original bytes changed.');
        if($format==='webp'){mediaCheck(!$converted&&!is_file($target),'Existing WebP was reencoded.');continue;}
        mediaCheck($converted,'Conversion failed.');$info=getimagesize($target);
        mediaCheck($info[0]===1600&&$info[1]===900&&$info[2]===IMAGETYPE_WEBP,'Dimensions or format wrong.');
        if($alpha&&$format==='png'){$image=imagecreatefromwebp($target);mediaCheck(abs((imagecolorat($image,0,0)>>24)-80)<=1,'Transparency changed.');unset($image);}
        echo "$format alpha=".(int)$alpha." $before -> ".filesize($target)." bytes\n";
    }
    // Tiny, large-but-compressible, indexed PNG, EXIF and malformed pixel streams.
    foreach([[1,1],[2400,1400]] as [$width,$height]){
        $path="$directory/dim.png";$image=imagecreatetruecolor($width,$height);imagepng($image,$path);unset($image);
        mediaCheck(mediaImageWebp($path,"$directory/dim.webp"),'Dimension fixture failed.');
        $info=getimagesize("$directory/dim.webp");mediaCheck($info[0]===$width&&$info[1]===$height,'Unnecessary resizing.');
    }
    $path="$directory/indexed.png";$image=imagecreate(16,16);imagecolorallocate($image,255,0,0);imagepng($image,$path);unset($image);
    mediaCheck(mediaImageWebp($path,"$directory/indexed.webp"),'Indexed PNG conversion failed.');
    $path="$directory/oriented.jpg";$bytes=file_get_contents("$directory/jpeg-0.jpeg");
    $exif="Exif\0\0II".pack('vVv',42,8,1).pack('vvVV',0x0112,3,1,6).pack('V',0);
    file_put_contents($path,substr($bytes,0,2)."\xff\xe1".pack('n',strlen($exif)+2).$exif.substr($bytes,2));
    mediaCheck(mediaImageWebp($path,"$directory/oriented.webp"),'EXIF conversion failed.');
    $info=getimagesize("$directory/oriented.webp");mediaCheck($info[0]===900&&$info[1]===1600,'EXIF display orientation lost.');
    $path="$directory/corrupt.png";file_put_contents($path,substr(file_get_contents("$directory/png-0.png"),0,60));
    mediaReject(fn()=>mediaImageValidate($path),'Truncated PNG accepted.');
    file_put_contents($path,'<?php echo "not a photo";');mediaReject(fn()=>mediaImageValidate($path),'Renamed script accepted.');
    $path="$directory/corrupt.jpg";file_put_contents($path,substr(file_get_contents("$directory/jpeg-0.jpeg"),0,800));
    mediaReject(fn()=>mediaImageValidate($path),'Truncated JPEG accepted.');
    putenv('MEDIA_IMAGE_MAX_PIXELS=100');mediaReject(fn()=>mediaImageValidate("$directory/png-0.png"),'Pixel limit ignored.');putenv('MEDIA_IMAGE_MAX_PIXELS');
    $path="$directory/bad.mp4";file_put_contents($path,pack('N',24).'ftypisom'.str_repeat("\0",12));
    mediaReject(fn()=>videoUploadValidate($path,'bad.mp4'),'Header-only MP4 accepted.');
    file_put_contents($path,'not video');mediaReject(fn()=>videoUploadValidate($path,'bad.mp4'),'Fake MP4 accepted.');
    $real=glob(__DIR__.'/../uploads/hero-slides/*.mp4');
    if($real){
        $source=$real[0];$hash=hash_file('sha256',$source);$result=videoUploadValidate($source,'published.mp4');
        mediaCheck($result['duration']>0,'Real MP4 duration missing.');echo 'Existing MP4: '.json_encode($result)."\n";
        // Disable the audio track in a disposable copy without changing offsets or video samples.
        $bytes=file_get_contents($source);$position=0;
        while($position+8<=strlen($bytes)){
            $length=unpack('N',substr($bytes,$position,4))[1];if($length<8)break;
            if(substr($bytes,$position+4,4)==='moov'){
                $child=$position+8;
                while($child+8<=$position+$length){$childSize=unpack('N',substr($bytes,$child,4))[1];if($childSize<8)break;
                    if(substr($bytes,$child+4,4)==='trak'){
                        $track=videoUploadBoxes(substr($bytes,$child+8,$childSize-8));$mdia=videoUploadBoxes(videoUploadChild($track,'mdia'));
                        if(substr(videoUploadChild($mdia,'hdlr'),8,4)==='soun')$bytes=substr_replace($bytes,'free',$child+4,4);
                    }$child+=$childSize;
                }
            }$position+=$length;
        }
        file_put_contents($path,$bytes);unset($bytes);$silent=videoUploadValidate($path,'silent.mp4');mediaCheck(!$silent['audio'],'Audio-free video refused.');
        mediaReject(fn()=>videoUploadValidate($source,'misleading.jpg'),'Misleading extension accepted.');
        putenv('MEDIA_VIDEO_MAX_BYTES=1024');mediaReject(fn()=>videoUploadValidate($source,'large.mp4'),'Size cap ignored.');putenv('MEDIA_VIDEO_MAX_BYTES');
        putenv('MEDIA_VIDEO_MAX_SECONDS=1');mediaReject(fn()=>videoUploadValidate($source,'long.mp4'),'Duration cap ignored.');putenv('MEDIA_VIDEO_MAX_SECONDS');
        file_put_contents($path,substr(file_get_contents($source),0,filesize($source)-100));
        mediaReject(fn()=>videoUploadValidate($path,'truncated.mp4'),'Truncated MP4 accepted.');
        mediaCheck(hash_file('sha256',$source)===$hash,'Existing MP4 changed.');
    } else echo "SKIP: no existing MP4 fixture.\n";
    echo "Passed $checks media checks.\n";
} finally { foreach(glob($directory.'/*') as $file)unlink($file);rmdir($directory); }
