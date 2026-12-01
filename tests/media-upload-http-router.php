<?php
// Only started by the CLI test, on loopback with a per-run secret. Never a public route.
if (PHP_SAPI !== 'cli-server' || !getenv('GNCI_MEDIA_TEST_TOKEN') || !hash_equals(getenv('GNCI_MEDIA_TEST_TOKEN'), $_SERVER['HTTP_X_MEDIA_TEST'] ?? '')) { http_response_code(404); exit; }
define('MEDIA_ORIGINALS_DIRECTORY', getenv('GNCI_MEDIA_TEST_ARCHIVE'));
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../admin/admin-functions.php';
require_once __DIR__.'/../includes/community-activities.php';
require_once __DIR__.'/../includes/profile-picture.php';
if (!in_array(DB_HOST,['db','localhost','127.0.0.1'],true)) { http_response_code(404); exit; }
$db=getDB();
$db->exec('CREATE TEMPORARY TABLE media_library(media_id INT AUTO_INCREMENT PRIMARY KEY,file_name VARCHAR(255),file_type VARCHAR(20),file_size INT,file_path VARCHAR(255),created_by INT,created_at DATETIME)');
$db->exec('CREATE TEMPORARY TABLE image_display_settings(image_path VARCHAR(255) PRIMARY KEY,position_x FLOAT,position_y FLOAT,zoom FLOAT,updated_by INT)');
$db->exec('CREATE TEMPORARY TABLE admin_settings(setting_key VARCHAR(100) PRIMARY KEY,setting_value TEXT)');
$db->exec("INSERT INTO admin_settings VALUES('ai_image_checker_enabled','0')");
$_SESSION=['user_id'=>1,'user_role'=>'Super Admin'];
$path=null;$testSchema=null;$sourceSchema=null; header('Content-Type: application/json');
try {
    $file=$_FILES['file'];$originalHash=hash_file('sha256',$file['tmp_name']);$module=$_POST['module'];
    switch($module){
        case 'announcement':$id=uploadAnnouncementImage($file);break;
        case 'news':$id=uploadNewsImage($file);break;
        case 'hero':$result=uploadHeroMedia($file);$path=$result['path'];break;
        case 'program-banner':$result=programPageStoreBannerMedia($file);$path=$result['path'];break;
        case 'program-card':$result=storeProgramImageUpload($file);$path=$result['path'];break;
        case 'program-poster':
            // MySQL cannot join the same temporary media table four times; use an empty disposable schema.
            $sourceSchema=(string)$db->query('SELECT DATABASE()')->fetchColumn();$quotedSource='`'.str_replace('`','``',$sourceSchema).'`';
            $ddl=[];foreach(['programs','departments','program_items','media_library','activity_logs','admin_settings','image_display_settings'] as $table)$ddl[]=$db->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
            $testSchema='gnci_media_test_'.bin2hex(random_bytes(6));$db->exec("CREATE DATABASE `$testSchema`");$db->exec("USE `$testSchema`");$db->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach($ddl as $sql)$db->exec(str_replace('CREATE TEMPORARY TABLE','CREATE TABLE',$sql));
            $db->exec("INSERT INTO programs SELECT * FROM $quotedSource.programs LIMIT 1");
            $programId=(int)$db->query('SELECT program_id FROM programs LIMIT 1')->fetchColumn();
            $db->exec("INSERT INTO departments SELECT * FROM $quotedSource.departments WHERE dept_id=(SELECT dept_id FROM programs LIMIT 1)");
            $video=glob(dirname(__DIR__).'/uploads/hero-slides/*.mp4')[0];$videoPath='/uploads/hero-slides/'.basename($video);
            $db->prepare("INSERT INTO program_items(program_id,item_type,title,image_path,display_order) VALUES(?,'hero_slide','Media test',?,1)")->execute([$programId,$videoPath]);
            $itemId=(int)$db->lastInsertId();
            $items=saveProgramPageItems($programId,'hero_slide',[['item_id'=>$itemId,'title'=>'Media test','poster_file'=>$file]]);
            $path=$items[0]['poster_url'];
            if($items[0]['image_url']!==$videoPath||$items[0]['media_type']!=='video'||!$path)throw new RuntimeException('Poster displaced the existing video.');
            break;
        case 'community':$path=communityActivityUpload($file);break;
        case 'achievement':$path=uploadStudentAchievementImage($file);break;
        case 'avatar':$encoded=profilePictureEncode($file['tmp_name']);echo json_encode(['type'=>getimagesizefromstring(base64_decode($encoded))['mime']]);return;
        case 'payment':
            $file=imageUploadPrepare($file);$path='/uploads/payment-guide/'.bin2hex(random_bytes(16)).'.png';$absolute=dirname(__DIR__).$path;
            if(!is_dir(dirname($absolute)))mkdir(dirname($absolute),0755,true);
            mediaUploadStore($file,$absolute);$path='/uploads/payment-guide/'.basename($absolute);imageFramingSaveUpload($path,$absolute);break;
        default:$result=storeDepartmentUpload($file,$module);$path=$result['path'];
    }
    $row=$db->query('SELECT * FROM media_library LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $path??=$row['file_path'];$absolute=dirname(__DIR__).$path;
    $info=@getimagesize($absolute);$storedHash=hash_file('sha256',$absolute);
    $archives=glob(MEDIA_ORIGINALS_DIRECTORY.'/'.$originalHash.'.*');
    echo json_encode(['path'=>$path,'type'=>$info['mime']??'video/mp4','width'=>$info[0]??null,'height'=>$info[1]??null,
        'size'=>filesize($absolute),'row'=>$row,'hash'=>$storedHash,'original_kept'=>!empty($archives)&&hash_file('sha256',$archives[0])===$originalHash,
        'framing'=>$db->query('SELECT * FROM image_display_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC)]);
} catch(Throwable $e){http_response_code(422);echo json_encode(['error'=>$e->getMessage()]);}
finally {
    if($path&&preg_match('#^/uploads/[a-z-]+/[a-f0-9]{32}\.(png|jpg|webp|gif|mp4)$#D',$path)&&is_file(dirname(__DIR__).$path))unlink(dirname(__DIR__).$path);
    if($testSchema&&$testSchema!==$sourceSchema&&preg_match('/^gnci_media_test_[a-f0-9]{12}$/D',$testSchema)){$db->exec('USE `'.str_replace('`','``',$sourceSchema).'`');$db->exec("DROP DATABASE `$testSchema`");}
}
