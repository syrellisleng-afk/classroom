<?php
declare(strict_types=1);
require_once __DIR__.'/checkin_config.php';
const CLASSROOM_TOKEN_FILE=__DIR__.'/private_checkin/teacher_tokens.json';
function classroomTokens(callable $fn): mixed {
 $p=CLASSROOM_TOKEN_FILE;$dir=dirname($p);if(!is_dir($dir))mkdir($dir,0700,true);$f=fopen($p,'c+b');if(!$f)throw new RuntimeException('เปิดคลัง token ไม่ได้');if(!flock($f,LOCK_EX)){fclose($f);throw new RuntimeException('ล็อกคลัง token ไม่ได้');}$d=json_decode(stream_get_contents($f)?:'',true);if(!is_array($d))$d=[];$ret=$fn($d);rewind($f);ftruncate($f,0);fwrite($f,json_encode($d,JSON_UNESCAPED_SLASHES));fflush($f);flock($f,LOCK_UN);fclose($f);return $ret;
}
function classroomIssueToken(): array {$t=bin2hex(random_bytes(32));$exp=time()+2592000;$h=hash('sha256',$t);classroomTokens(function(&$d)use($h,$exp){foreach($d as $k=>$v)if(($v['expires']??0)<time())unset($d[$k]);$d[$h]=['expires'=>$exp];});return ['token'=>$t,'expiresAt'=>$exp*1000];}
function classroomTokenValid(string $t): bool {if(strlen($t)<40)return false;$h=hash('sha256',$t);return classroomTokens(function(&$d)use($h){foreach($d as $k=>$v)if(($v['expires']??0)<time())unset($d[$k]);return isset($d[$h]);});}
function classroomRevokeToken(string $t): void {$h=hash('sha256',$t);classroomTokens(function(&$d)use($h){unset($d[$h]);return true;});}
