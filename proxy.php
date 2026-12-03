<?php
/**
 * proxy.php - ตัวกลางดึงข้อมูลจาก Google Apps Script / Google Sheets
 * แก้ปัญหา CORS ที่เบราว์เซอร์ localhost ไม่สามารถเรียก Google API ตรงๆ ได้
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

$url = $_GET['url'] ?? '';

if (empty($url)) {
    echo json_encode(['error' => 'กรุณาระบุ URL ด้วยครับ'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ตรวจสอบว่าเป็น URL ของ Google เท่านั้น (เพื่อความปลอดภัย)
if (strpos($url, 'script.google.com') === false && 
    strpos($url, 'docs.google.com') === false && 
    strpos($url, 'googleapis.com') === false) {
    echo json_encode(['error' => 'อนุญาตเฉพาะ URL จาก Google เท่านั้นครับ'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ใช้ cURL เพื่อดึงข้อมูลจาก server-side (ไม่มี CORS ปัญหา)
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 10,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    CURLOPT_HTTPHEADER => ['Accept: application/json'],
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
$error = curl_error($ch);
curl_close($ch);

// === Debug Info ===
$debug = [
    'requestedUrl' => $url,
    'finalUrl' => $finalUrl,
    'httpCode' => $httpCode,
    'contentType' => $contentType,
    'responseLength' => strlen($response),
    'responsePreview' => mb_substr($response, 0, 200),
];

if ($error) {
    echo json_encode([
        'error' => 'ไม่สามารถเชื่อมต่อ Google ได้: ' . $error,
        'debug' => $debug
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ตรวจสอบว่าถูก redirect ไปหน้า Google Login หรือไม่
if (strpos($finalUrl, 'accounts.google.com') !== false ||
    strpos($finalUrl, 'ServiceLogin') !== false) {
    echo json_encode([
        'error' => 'Google ต้องการให้ล็อกอิน — แสดงว่าสิทธิ์ Apps Script ยังตั้งค่าไม่ถูกต้อง',
        'hint' => 'ไปที่ Apps Script → Deploy → Manage Deployments → แก้ไข → ตั้ง "Who has access" เป็น "Anyone" (ไม่ใช่ "Anyone within js.ac.th")',
        'debug' => $debug
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($httpCode !== 200) {
    echo json_encode([
        'error' => 'Google ตอบกลับด้วย HTTP ' . $httpCode,
        'hint' => 'ตรวจสอบว่า URL ถูกต้องและลงท้ายด้วย /exec หรือไม่ และ Apps Script ถูก Deploy เป็น Web App แล้ว',
        'debug' => $debug
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ตรวจสอบว่าเป็น JSON จริงหรือไม่
$jsonData = json_decode($response);
if ($jsonData === null && json_last_error() !== JSON_ERROR_NONE) {
    // ไม่ใช่ JSON — อาจเป็น HTML ของหน้า Google Login
    $isHtml = (stripos($response, '<html') !== false || stripos($response, '<!DOCTYPE') !== false);
    
    if ($isHtml) {
        echo json_encode([
            'error' => 'Google ส่งกลับมาเป็นหน้าเว็บ HTML (ไม่ใช่ JSON)',
            'hint' => 'สาเหตุน่าจะเป็นเพราะสิทธิ์การเข้าถึง Apps Script ตั้งเป็น "Anyone within js.ac.th" อยู่ ต้องเปลี่ยนเป็น "Anyone" — หากไม่มีตัวเลือกนี้ ให้ติดต่อผู้ดูแลระบบ Google Workspace ของโรงเรียน',
            'debug' => $debug
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode([
            'error' => 'ข้อมูลที่ได้กลับมาไม่ใช่ JSON',
            'hint' => 'ตรวจสอบว่าโค้ด Apps Script ถูกต้องและ return ContentService.createTextOutput(JSON.stringify(...))',
            'debug' => $debug
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ส่งข้อมูล JSON กลับ
echo $response;
?>
