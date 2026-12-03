<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/checkin_config.php';
require_once __DIR__ . '/auth_lib.php';

function reply(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function readBody(): array {
    $raw = file_get_contents('php://input');
    $value = json_decode($raw ?: '', true);
    return is_array($value) ? $value : $_POST;
}
function storePath(): string { return __DIR__ . DIRECTORY_SEPARATOR . 'private_checkin' . DIRECTORY_SEPARATOR . 'store.json'; }
function withStore(callable $callback): mixed {
    $path = storePath();
    $fp = fopen($path, 'c+');
    if (!$fp) reply(['ok' => false, 'error' => 'เปิดพื้นที่เก็บข้อมูลไม่ได้'], 500);
    if (!flock($fp, LOCK_EX)) { fclose($fp); reply(['ok' => false, 'error' => 'ล็อกข้อมูลไม่สำเร็จ ลองใหม่'], 503); }
    rewind($fp);
    $raw = stream_get_contents($fp);
    $db = json_decode($raw ?: '', true);
    if (!is_array($db)) $db = ['sessions' => []];
    if (!isset($db['sessions']) || !is_array($db['sessions'])) $db['sessions'] = [];
    $result = $callback($db);
    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}
function withStoreRead(callable $callback): mixed {
    $path = storePath();
    $fp = fopen($path, 'rb');
    if (!$fp) reply(['ok' => false, 'error' => 'เปิดประวัติเช็คชื่อบนโน้ตบุ๊กไม่ได้'], 500);
    if (!flock($fp, LOCK_SH)) { fclose($fp); reply(['ok' => false, 'error' => 'อ่านประวัติเช็คชื่อไม่ได้ ลองใหม่'], 503); }
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $db = json_decode($raw ?: '', true);
    if (!is_array($db) || !isset($db['sessions']) || !is_array($db['sessions'])) reply(['ok' => false, 'error' => 'ไฟล์ประวัติเช็คชื่ออ่านไม่ได้ ข้อมูลเดิมยังไม่ได้แก้ไข'], 500);
    return $callback($db);
}
function requireTeacher(array $body): void {
    $token = (string)($body['token'] ?? '');
    if (!classroomTokenValid($token)) reply(['ok' => false, 'error' => 'Session หมดอายุหรือไม่ถูกต้อง กรุณาเข้าสู่ระบบใหม่'], 403);
}
function safeText(mixed $value, int $max = 120): string {
    $text = trim((string)$value);
    return mb_substr($text, 0, $max, 'UTF-8');
}
function safeFilePart(string $value): string {
    $value = preg_replace('/[^\p{Thai}a-zA-Z0-9_-]+/u', '', $value) ?? '';
    return mb_substr($value, 0, 70, 'UTF-8') ?: 'class';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isMultipart = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0;
$body = $method === 'POST' ? ($isMultipart ? $_POST : readBody()) : [];
$action = (string)($_GET['action'] ?? $body['action'] ?? '');

if ($action === 'active' && ($method === 'GET' || $method === 'POST')) {
    $sid = (string)($_GET['sid'] ?? $body['sid'] ?? '');
    if (!preg_match('/^\d{1,20}$/', $sid)) reply(['ok' => false, 'error' => 'กรอกรหัส SID เป็นตัวเลข'], 400);
    $result = withStore(function (&$db) use ($sid) {
        $sessions = [];
        $name = '';
        foreach ($db['sessions'] as $session) {
            if (empty($session['open'])) continue;
            foreach (($session['roster'] ?? []) as $student) {
                if ((string)($student['sid'] ?? '') !== $sid) continue;
                $name = (string)($student['name'] ?? '');
                $sessions[] = [
                    'id' => $session['id'],
                    'label' => $session['label'],
                    'room' => $session['room'],
                    'subject' => $session['subject'],
                    'date' => $session['date'],
                    'period' => $session['period'],
                    'scope' => $session['scope'] ?? 'period',
                    'periods' => $session['periods'] ?? []
                ];
                break;
            }
        }
        return ['ok' => true, 'name' => $name, 'sessions' => $sessions];
    });
    reply($result);
}

if ($method !== 'POST') reply(['ok' => false, 'error' => 'Method not allowed'], 405);

if ($action === 'publish') {
    requireTeacher($body);
    $source = $body['session'] ?? [];
    $id = (string)($source['id'] ?? '');
    $code = (string)($source['code'] ?? '');
    $rosterIn = $source['roster'] ?? [];
    if (!preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $id) || !preg_match('/^\d{4,8}$/', $code) || !is_array($rosterIn) || count($rosterIn) < 1) {
        reply(['ok' => false, 'error' => 'ข้อมูลเช็คชื่อหรือรายชื่อนักเรียนไม่ครบ'], 400);
    }
    $roster = [];
    foreach ($rosterIn as $student) {
        if (!is_array($student)) continue;
        $sid = (string)($student['sid'] ?? '');
        if (!preg_match('/^\d{1,20}$/', $sid)) continue;
        $roster[$sid] = ['sid' => $sid, 'name' => safeText($student['name'] ?? '', 120), 'room' => safeText($student['room'] ?? '', 30), 'no' => (int)($student['no'] ?? 0)];
    }
    if (!$roster) reply(['ok' => false, 'error' => 'ไม่มี SID ที่ใช้ได้ในรายชื่อ'], 400);
    $session = [
        'id' => $id,
        'label' => safeText($source['label'] ?? '', 180),
        'room' => safeText($source['room'] ?? '', 40),
        'subject' => safeText($source['subject'] ?? '', 120),
        'date' => safeText($source['date'] ?? '', 12),
        'period' => (int)($source['period'] ?? 0),
        'scope' => (($source['scope'] ?? '') === 'day') ? 'day' : 'period',
        'periods' => array_values(array_filter(array_map('intval', is_array($source['periods'] ?? null) ? $source['periods'] : []), static fn($p) => $p > 0 && $p <= 20)),
        'codeHash' => password_hash($code, PASSWORD_DEFAULT),
        'roster' => array_values($roster),
        'checkins' => [],
        'open' => true,
        'openedAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format(DateTimeInterface::ATOM)
    ];
    $result = withStore(function (&$db) use ($id, $session) {
        if (isset($db['sessions'][$id])) return ['ok' => false, 'error' => 'SessionID นี้มีอยู่แล้ว ระบบไม่เขียนทับรอบเดิม'];
        $db['sessions'][$id] = $session;
        return ['ok' => true, 'count' => count($session['roster'])];
    });
    reply($result, !empty($result['ok']) ? 200 : 409);
}

if ($action === 'history') {
    requireTeacher($body);
    $room = safeText($body['room'] ?? '', 40);
    $subject = safeText($body['subject'] ?? '', 120);
    $date = safeText($body['date'] ?? '', 10);
    if ($room === '' || $subject === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) reply(['ok' => false, 'error' => 'ระบุห้อง วิชา และวันที่เพื่อค้นหารอบ'], 400);
    $result = withStoreRead(function (array $db) use ($room, $subject, $date) {
        $sessions = [];
        foreach ($db['sessions'] as $session) {
            if (safeText($session['room'] ?? '', 40) !== $room || safeText($session['subject'] ?? '', 120) !== $subject || safeText($session['date'] ?? '', 10) !== $date) continue;
            $checkins = [];
            foreach (($session['checkins'] ?? []) as $sid => $checkin) {
                $checkins[(string)$sid] = [
                    'receivedAt' => (string)($checkin['receivedAt'] ?? ''),
                    'hasPhoto' => !empty($checkin['photoFile'])
                ];
            }
            $sessions[] = [
                'id' => (string)($session['id'] ?? ''),
                'label' => (string)($session['label'] ?? ''),
                'room' => (string)($session['room'] ?? ''),
                'subject' => (string)($session['subject'] ?? ''),
                'date' => (string)($session['date'] ?? ''),
                'period' => (int)($session['period'] ?? 0),
                'scope' => (string)($session['scope'] ?? 'period'),
                'periods' => is_array($session['periods'] ?? null) ? $session['periods'] : [],
                'open' => !empty($session['open']),
                'openedAt' => (string)($session['openedAt'] ?? ''),
                'checkedCount' => count($checkins),
                'total' => count($session['roster'] ?? []),
                'hasCodeHash' => !empty($session['codeHash']),
                'checkins' => $checkins
            ];
        }
        usort($sessions, static function (array $a, array $b): int { return strcmp($a['openedAt'], $b['openedAt']); });
        return ['ok' => true, 'sessions' => $sessions];
    });
    reply($result);
}

if ($action === 'rotateCode') {
    requireTeacher($body);
    $sessionId = (string)($body['sessionId'] ?? '');
    $code = (string)($body['code'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $sessionId) || !preg_match('/^\d{4,8}$/', $code)) reply(['ok' => false, 'error' => 'ข้อมูล Session หรือรหัสเช็คชื่อไม่ถูกต้อง'], 400);
    $result = withStore(function (&$db) use ($sessionId, $code) {
        if (empty($db['sessions'][$sessionId])) return ['ok' => false, 'error' => 'ไม่พบรอบเช็คชื่อนี้'];
        if (empty($db['sessions'][$sessionId]['open'])) return ['ok' => false, 'error' => 'รอบนี้ปิดรับแล้ว จึงเปลี่ยนรหัสไม่ได้'];
        $db['sessions'][$sessionId]['codeHash'] = password_hash($code, PASSWORD_DEFAULT);
        $db['sessions'][$sessionId]['codeUpdatedAt'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format(DateTimeInterface::ATOM);
        return ['ok' => true];
    });
    reply($result, !empty($result['ok']) ? 200 : 404);
}

if ($action === 'submit') {
    $sid = (string)($body['sid'] ?? '');
    $sessionId = (string)($body['sessionId'] ?? '');
    $code = (string)($body['code'] ?? '');
    if (!preg_match('/^\d{1,20}$/', $sid) || !preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $sessionId)) reply(['ok' => false, 'error' => 'ข้อมูลไม่ถูกต้อง'], 400);
    $file = $_FILES['photo'] ?? null;
    if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) reply(['ok' => false, 'error' => 'กรุณาถ่ายหรือเลือกรูปก่อนส่ง'], 400);
    if ((int)($file['size'] ?? 0) < 1000 || (int)$file['size'] > 1200000) reply(['ok' => false, 'error' => 'รูปต้องมีขนาดไม่เกิน 1.2 MB ลองถ่ายใหม่'], 413);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    if ($finfo->file($file['tmp_name']) !== 'image/jpeg') reply(['ok' => false, 'error' => 'รับเฉพาะรูป JPEG ที่บีบอัดแล้ว'], 415);
    $imageInfo = @getimagesize($file['tmp_name']);
    if (!$imageInfo || $imageInfo[0] > 1600 || $imageInfo[1] > 1600) reply(['ok' => false, 'error' => 'ขนาดรูปไม่ถูกต้อง กรุณาถ่ายใหม่'], 415);
    $result = withStore(function (&$db) use ($sid, $sessionId, $code, $file) {
        if (empty($db['sessions'][$sessionId]) || empty($db['sessions'][$sessionId]['open'])) return ['ok' => false, 'error' => 'รายการนี้ปิดรับเช็คชื่อแล้ว'];
        $session = &$db['sessions'][$sessionId];
        $student = null;
        foreach ($session['roster'] as $row) if ((string)$row['sid'] === $sid) { $student = $row; break; }
        if (!$student) return ['ok' => false, 'error' => 'รหัสนักเรียนนี้ไม่มีสิทธิ์ในรายการเช็คชื่อนี้'];
        if (!password_verify($code, $session['codeHash'])) return ['ok' => false, 'error' => 'รหัสเช็คชื่อไม่ถูกต้อง'];
        if (isset($session['checkins'][$sid])) return ['ok' => true, 'already' => true, 'receivedAt' => $session['checkins'][$sid]['receivedAt'], 'name' => $student['name']];
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        $photoDir = __DIR__ . DIRECTORY_SEPARATOR . 'private_checkin' . DIRECTORY_SEPARATOR . 'photos';
        if (!is_dir($photoDir) && !mkdir($photoDir, 0700, true) && !is_dir($photoDir)) return ['ok' => false, 'error' => 'สร้างพื้นที่เก็บรูปไม่ได้'];
        $subject = safeFilePart((string)($session['subject'] ?? 'class'));
        $beYear = (int)$now->format('Y') + 543;
        $filename = substr((string)$beYear, -2) . '-' . $subject . '-' . $sid . '-' . $now->format('dm') . $beYear . '.jpg';
        if (file_exists($photoDir . DIRECTORY_SEPARATOR . $filename)) $filename = substr($filename, 0, -4) . '-' . $now->format('His') . '.jpg';
        if (!move_uploaded_file($file['tmp_name'], $photoDir . DIRECTORY_SEPARATOR . $filename)) return ['ok' => false, 'error' => 'บันทึกรูปไม่สำเร็จ ตรวจสิทธิ์โฟลเดอร์ XAMPP'];
        $receivedAt = $now->format(DateTimeInterface::ATOM);
        $session['checkins'][$sid] = ['sid' => $sid, 'name' => $student['name'], 'room' => $student['room'], 'receivedAt' => $receivedAt, 'photoFile' => $filename, 'photoSize' => (int)$file['size']];
        return ['ok' => true, 'already' => false, 'receivedAt' => $receivedAt, 'name' => $student['name'], 'hasPhoto' => true];
    });
    reply($result, !empty($result['ok']) ? 200 : 403);
}

if ($action === 'photo') {
    requireTeacher($body);
    $sessionId = (string)($body['sessionId'] ?? '');
    $sid = (string)($body['sid'] ?? '');
    $result = withStore(function (&$db) use ($sessionId, $sid) {
        $checkin = $db['sessions'][$sessionId]['checkins'][$sid] ?? null;
        return $checkin && !empty($checkin['photoFile']) ? ['ok' => true, 'file' => basename($checkin['photoFile'])] : ['ok' => false, 'error' => 'ไม่พบรูปของนักเรียนคนนี้'];
    });
    if (empty($result['ok'])) reply($result, 404);
    $path = __DIR__ . DIRECTORY_SEPARATOR . 'private_checkin' . DIRECTORY_SEPARATOR . 'photos' . DIRECTORY_SEPARATOR . $result['file'];
    if (!is_file($path)) reply(['ok' => false, 'error' => 'ไม่พบไฟล์รูปในเซิร์ฟเวอร์'], 404);
    header_remove('Content-Type');
    header('Content-Type: image/jpeg');
    header('Content-Disposition: inline; filename="selfie.jpg"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if ($action === 'status' || $action === 'close') {
    requireTeacher($body);
    $sessionId = (string)($body['sessionId'] ?? '');
    $result = withStore(function (&$db) use ($sessionId, $action) {
        if (empty($db['sessions'][$sessionId])) return ['ok' => false, 'error' => 'ไม่พบรายการเช็คชื่อนี้'];
        $session = &$db['sessions'][$sessionId];
        if ($action === 'close') {
            $session['open'] = false;
            $session['closedAt'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format(DateTimeInterface::ATOM);
            return ['ok' => true];
        }
        $students = [];
        foreach ($session['roster'] as $student) {
            $checked = $session['checkins'][$student['sid']] ?? null;
            $students[] = $student + ['checked' => (bool)$checked, 'receivedAt' => $checked['receivedAt'] ?? null, 'hasPhoto' => !empty($checked['photoFile'])];
        }
        return ['ok' => true, 'open' => (bool)$session['open'], 'students' => $students, 'checkedCount' => count($session['checkins']), 'total' => count($session['roster'])];
    });
    reply($result, !empty($result['ok']) ? 200 : 404);
}

reply(['ok' => false, 'error' => 'ไม่รู้จักคำสั่งนี้'], 400);
