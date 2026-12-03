<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/checkin_config.php';
require_once __DIR__ . '/auth_lib.php';
$origin=(string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (in_array($origin,['http://10.0.3.57','https://10.0.3.57'],true)) { header('Access-Control-Allow-Origin: '.$origin); header('Vary: Origin'); header('Access-Control-Allow-Methods: POST, OPTIONS'); header('Access-Control-Allow-Headers: Content-Type'); }
if (($_SERVER['REQUEST_METHOD'] ?? '')==='OPTIONS') { http_response_code(204); exit; }
function result(array $d, int $status=200): never { http_response_code($status); echo json_encode($d, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') result(['ok'=>false,'error'=>'ใช้ POST เท่านั้น'],405);
$body=json_decode(file_get_contents('php://input') ?: '',true);
if (!is_array($body)) result(['ok'=>false,'error'=>'ข้อมูลไม่ถูกต้อง'],400);
$action=(string)($body['action'] ?? '');
if(!classroomTokenValid((string)($body['token']??'')))result(['ok'=>false,'error'=>'Session หมดอายุหรือไม่ถูกต้อง กรุณาเข้าสู่ระบบใหม่'],403);
if ($action==='save_profiles') {
    $payload=$body['data'] ?? null;
    if (!is_array($payload) || !isset($payload['students']) || !is_array($payload['students'])) result(['ok'=>false,'error'=>'ไฟล์ Student Tracker ต้องมีรายการ students'],400);
    $profiles=[];foreach($payload['students'] as $st){$sid=preg_replace('/\\D/','',(string)($st['sid']??''));if(strlen($sid)<4||strlen($sid)>20)continue;$photo=$payload['photos'][(string)($st['id']??'')]??null;$student=$st;unset($student['photo']);$profiles[$sid]=['student'=>$student,'nick'=>(string)($st['nick']??''),'behavior'=>$st['behavior']??null,'absences'=>$st['absences']??null,'note'=>(string)($st['note']??''),'semGrades'=>$st['semGrades']??[],'photo'=>$photo];}
    $profileData=['profiles'=>$profiles,'roomInfo'=>$payload['roomInfo']??[],'savedAt'=>date(DATE_ATOM)];$json=json_encode($profileData,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if($json===false||strlen($json)>25000000)result(['ok'=>false,'error'=>'ข้อมูล tracker รวมรูปเกิน 25 MB'],413);$dest=__DIR__.DIRECTORY_SEPARATOR.'private_checkin'.DIRECTORY_SEPARATOR.'student_profiles.json';if(file_put_contents($dest,$json,LOCK_EX)===false)result(['ok'=>false,'error'=>'บันทึกข้อมูล tracker ลงโน้ตบุ๊กไม่ได้'],500);result(['ok'=>true,'count'=>count($profiles)]);
}
$path=__DIR__.DIRECTORY_SEPARATOR.'private_checkin'.DIRECTORY_SEPARATOR.'classroom_data.json';
if ($action==='auth') result(['ok'=>true]);
if ($action==='load_profiles') {
    $profilePath=__DIR__.DIRECTORY_SEPARATOR.'private_checkin'.DIRECTORY_SEPARATOR.'student_profiles.json';
    if(!is_file($profilePath)) result(['ok'=>true,'exists'=>false,'students'=>[],'photos'=>[],'roomInfo'=>[],'count'=>0,'photoCount'=>0]);
    $raw=file_get_contents($profilePath);$stored=json_decode($raw?:'',true);
    if(!is_array($stored)||!is_array($stored['profiles']??null)) result(['ok'=>false,'error'=>'ไฟล์โปรไฟล์นักเรียนบนโน้ตบุ๊กเสียหาย'],500);
    $rosterPath=__DIR__.DIRECTORY_SEPARATOR.'private_checkin'.DIRECTORY_SEPARATOR.'classroom_data.json';
    $roster=[];if(is_file($rosterPath)){$classData=json_decode((string)file_get_contents($rosterPath),true);foreach(($classData['studentRoster']??[]) as $r)if(is_array($r)&&isset($r[0]))$roster[(string)$r[0]]=$r;}
    $students=[];$photos=[];
    foreach($stored['profiles'] as $sid=>$profile){if(!is_array($profile))continue;$sid=(string)$sid;$base=is_array($profile['student']??null)?$profile['student']:[];
        if(!$base){$r=$roster[$sid]??[];$base=['id'=>$sid,'sid'=>$sid,'num'=>(string)($r[1]??''),'room'=>(string)($r[2]??''),'name'=>(string)($r[3]??('SID '.$sid)),'nick'=>(string)($profile['nick']??''),'behavior'=>$profile['behavior']??75,'absences'=>$profile['absences']??0,'note'=>(string)($profile['note']??''),'semGrades'=>$profile['semGrades']??[]];}
        $base['sid']=$sid;if(!isset($base['id']))$base['id']=$sid;
        foreach(['nick','behavior','absences','note','semGrades'] as $key)if(array_key_exists($key,$profile))$base[$key]=$profile[$key];
        $students[]=$base;$photo=$profile['photo']??null;if(is_string($photo)&&str_starts_with($photo,'data:image/'))$photos[(string)$base['id']]=$photo;
    }
    result(['ok'=>true,'exists'=>true,'students'=>$students,'photos'=>$photos,'roomInfo'=>$stored['roomInfo']??[],'count'=>count($students),'photoCount'=>count($photos),'savedAt'=>$stored['savedAt']??null]);
}
if ($action==='load') {
    if (!is_file($path)) result(['ok'=>true,'exists'=>false,'data'=>null]);
    $fp=fopen($path,'rb'); if (!$fp) result(['ok'=>false,'error'=>'อ่านไฟล์ข้อมูลจากโน้ตบุ๊กไม่ได้'],500);
    if (!flock($fp,LOCK_SH)) { fclose($fp); result(['ok'=>false,'error'=>'ล็อกข้อมูลไม่สำเร็จ'],503); }
    $raw=stream_get_contents($fp); flock($fp,LOCK_UN); fclose($fp);
    $data=json_decode($raw ?: '',true);
    if (!is_array($data) || !isset($data['classes']) || !is_array($data['classes'])) result(['ok'=>false,'error'=>'ไฟล์ข้อมูลบนโน้ตบุ๊กเสียหาย'],500);
    result(['ok'=>true,'exists'=>true,'data'=>$data,'updatedAt'=>date(DATE_ATOM)]);
}
if ($action==='save') {
    $data=$body['data'] ?? null;
    if (!is_array($data) || !isset($data['classes']) || !is_array($data['classes'])) result(['ok'=>false,'error'=>'ข้อมูลห้องเรียนไม่ถูกต้อง'],400);
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json===false || strlen($json)>25000000) result(['ok'=>false,'error'=>'ข้อมูลใหญ่เกิน 25 MB หรือแปลงข้อมูลไม่ได้'],413);
    $fp=fopen($path,'c+b'); if (!$fp) result(['ok'=>false,'error'=>'เขียนไฟล์บนโน้ตบุ๊กไม่ได้ ตรวจสิทธิ์โฟลเดอร์ private_checkin'],500);
    if (!flock($fp,LOCK_EX)) { fclose($fp); result(['ok'=>false,'error'=>'ล็อกข้อมูลไม่สำเร็จ'],503); }
    rewind($fp); ftruncate($fp,0); $written=fwrite($fp,$json); fflush($fp); flock($fp,LOCK_UN); fclose($fp);
    if ($written!==strlen($json)) result(['ok'=>false,'error'=>'บันทึกข้อมูลไม่ครบ'],500);
    result(['ok'=>true,'bytes'=>$written,'savedAt'=>date(DATE_ATOM)]);
}
result(['ok'=>false,'error'=>'คำสั่งไม่ถูกต้อง'],400);
