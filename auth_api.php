<?php
declare(strict_types=1);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');require_once __DIR__.'/auth_lib.php';
function authOut(array $d,int $s=200): never {http_response_code($s);echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')authOut(['ok'=>false,'error'=>'ใช้ POST เท่านั้น'],405);$b=json_decode(file_get_contents('php://input')?:'',true);if(!is_array($b))authOut(['ok'=>false,'error'=>'ข้อมูลไม่ถูกต้อง'],400);$a=(string)($b['action']??'');
if($a==='login'){if(!hash_equals(CLASSROOM_CHECKIN_ADMIN_TOKEN,(string)($b['password']??'')))authOut(['ok'=>false,'error'=>'รหัสผ่านไม่ถูกต้อง'],403);try{authOut(['ok'=>true]+classroomIssueToken());}catch(Throwable $e){authOut(['ok'=>false,'error'=>'ออก token ไม่สำเร็จ'],500);}}
if($a==='logout'){try{classroomRevokeToken((string)($b['token']??''));authOut(['ok'=>true]);}catch(Throwable $e){authOut(['ok'=>false,'error'=>'ยกเลิก token ไม่สำเร็จ'],500);}}authOut(['ok'=>false,'error'=>'คำสั่งไม่ถูกต้อง'],400);
