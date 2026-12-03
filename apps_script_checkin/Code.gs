const ROSTER_SHEET = 'Roster';
const SESSIONS_SHEET = 'Sessions';
const CHECKINS_SHEET = 'Checkins';
const PHOTO_FOLDER_NAME = 'ClassroomCheckinPhotos';
const PHOTO_MAX_BYTES = 1200000;
const TZ = 'Asia/Bangkok';

function doGet(e) {
  var teacher = String((e && e.parameter && e.parameter.teacher) || '') === '1';
  var page = HtmlService.createTemplateFromFile(teacher ? 'Teacher' : 'Index');
  page.roomFilter = String((e && e.parameter && e.parameter.room) || '').slice(0, 80);
  page.today = Utilities.formatDate(new Date(), TZ, 'yyyy-MM-dd');
  return page.evaluate().setTitle(teacher ? 'จัดการการเช็คชื่อ' : 'เช็คชื่อเข้าเรียน').addMetaTag('viewport', 'width=device-width, initial-scale=1');
}

// The spreadsheet owner configures the PIN from the bound Sheet menu once.
function onOpen() {
  SpreadsheetApp.getUi().createMenu('ระบบเช็คชื่อ')
    .addItem('ตั้ง/เปลี่ยนรหัสเข้าเมนูครู', 'setTeacherPin')
    .addToUi();
}

function setTeacherPin() {
  var ui = SpreadsheetApp.getUi();
  var answer = ui.prompt('ตั้งรหัสเข้าเมนูครู', 'กำหนดรหัสอย่างน้อย 8 ตัวอักษร (ระบบจะเก็บเฉพาะค่าแฮช)', ui.ButtonSet.OK_CANCEL);
  if (answer.getSelectedButton() !== ui.Button.OK) return;
  var pin = String(answer.getResponseText() || '').trim();
  if (pin.length < 8) { ui.alert('รหัสต้องมีอย่างน้อย 8 ตัวอักษร'); return; }
  var salt = Utilities.getUuid();
  PropertiesService.getScriptProperties().setProperties({TEACHER_PIN_SALT: salt, TEACHER_PIN_HASH: hashText_(salt + pin)});
  ui.alert('ตั้งรหัสเข้าเมนูครูแล้ว');
}

function teacherLogin(pin) {
  var props = PropertiesService.getScriptProperties();
  var salt = props.getProperty('TEACHER_PIN_SALT');
  var expected = props.getProperty('TEACHER_PIN_HASH');
  if (!salt || !expected) return {ok:false, error:'ยังไม่ได้ตั้งรหัสครู ให้เปิด Google Sheet แล้วเลือกเมนู ระบบเช็คชื่อ → ตั้ง/เปลี่ยนรหัสเข้าเมนูครู'};
  var attemptKey = 'teacherLoginAttempts:' + hashText_(String(Session.getTemporaryActiveUserKey() || 'anonymous'));
  var cache = CacheService.getScriptCache();
  var attempts = Number(cache.get(attemptKey) || 0);
  if (attempts >= 5) return {ok:false, error:'ลองรหัสผิดหลายครั้ง กรุณารอ 15 นาทีแล้วลองใหม่'};
  if (hashText_(salt + String(pin || '').trim()) !== expected) {
    cache.put(attemptKey, String(attempts + 1), 900);
    return {ok:false, error:'รหัสครูไม่ถูกต้อง'};
  }
  cache.remove(attemptKey);
  var token = Utilities.getUuid() + Utilities.getUuid().replace(/-/g, '');
  cache.put('teacherSession:' + hashText_(token), '1', 21600);
  return {ok:true, token:token, expiresAt:Date.now() + 21600000};
}

function teacherLogout(token) {
  if (token) CacheService.getScriptCache().remove('teacherSession:' + hashText_(String(token)));
  return {ok:true};
}

function getTeacherSessions(token) {
  requireTeacher_(token);
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var sessions = readRows_(ss.getSheetByName(SESSIONS_SHEET));
  var roster = readRows_(ss.getSheetByName(ROSTER_SHEET));
  var checkins = readRows_(ss.getSheetByName(CHECKINS_SHEET));
  return sessions.map(function(r) {
    var id = String(r.SessionID || '').trim();
    var seen = {};
    checkins.filter(function(x) { return String(x.SessionID || '').trim() === id; }).forEach(function(x) { seen[String(x.SID)] = true; });
    return {sessionId:id, room:String(r.Room || ''), subject:String(r.Subject || ''), date:dateText_(r.Date), period:String(r.Period || ''), code:String(r.Code || ''), open:isOpen_(r.Open), checked:Object.keys(seen).length, total:roster.filter(function(x) { return String(x.Room || '').trim() === String(r.Room || '').trim(); }).length};
  }).sort(function(a,b) { return Number(b.open)-Number(a.open) || b.date.localeCompare(a.date) || a.room.localeCompare(b.room); });
}

function getTeacherSessionDetail(token, sessionId) {
  requireTeacher_(token);
  sessionId = String(sessionId || '').trim();
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var session = readRows_(ss.getSheetByName(SESSIONS_SHEET)).find(function(r) { return String(r.SessionID || '').trim() === sessionId; });
  if (!session) throw new Error('ไม่พบรอบเช็คชื่อนี้ใน Sessions');
  var checkins = readRows_(ss.getSheetByName(CHECKINS_SHEET)).filter(function(r) { return String(r.SessionID || '').trim() === sessionId; }).map(function(r) {
    var fileId = String(r.DriveFileID || '').trim();
    return {sid:String(r.SID || ''), name:String(r.Name || ''), room:String(r.Room || ''), receivedAt:isoDate_(r.ReceivedAt), bytes:Number(r.Bytes || 0), photoUrl:String(r.DriveURL || (fileId ? 'https://drive.google.com/open?id=' + encodeURIComponent(fileId) : ''))};
  }).sort(function(a,b) { return a.sid.localeCompare(b.sid, undefined, {numeric:true}); });
  return {session:{sessionId:String(session.SessionID),room:String(session.Room || ''),subject:String(session.Subject || ''),date:dateText_(session.Date),period:String(session.Period || ''),code:String(session.Code || ''),open:isOpen_(session.Open)}, checkins:checkins};
}

// Reuses the active room+subject+date row and its code after a computer/browser restart.
// It never deletes or rewrites an existing Sessions row.
function openOrResumeDailySession(token, payload) {
  requireTeacher_(token);
  payload = payload || {};
  var room = String(payload.room || '').trim();
  var subject = String(payload.subject || '').trim();
  var date = String(payload.date || '').trim();
  if (!room || !subject || !/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('กรอกห้อง วิชา และวันที่ให้ครบ');
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(15000)) throw new Error('ระบบกำลังทำงาน กรุณาลองอีกครั้ง');
  try {
    var ss = SpreadsheetApp.getActiveSpreadsheet();
    var roster = readRows_(ss.getSheetByName(ROSTER_SHEET));
    if (!roster.some(function(r) { return String(r.Room || '').trim() === room; })) throw new Error('ไม่พบรายชื่อนักเรียนห้องนี้ใน Roster');
    var sh = ss.getSheetByName(SESSIONS_SHEET);
    var rows = readRows_(sh);
    var active = rows.filter(function(r) { return isOpen_(r.Open) && String(r.Room || '').trim() === room && String(r.Subject || '').trim() === subject && dateText_(r.Date) === date; });
    if (active.length > 1) throw new Error('พบหลายรอบที่ยังเปิดอยู่สำหรับห้อง วิชา และวันนี้ กรุณาเลือกรอบจากรายการด้านล่างก่อน ระบบจะไม่สร้างหรือแก้รอบเดิม');
    if (active.length) {
      var existing = active[active.length - 1];
      if (!String(existing.SessionID || '').trim()) throw new Error('พบรอบเดิมที่ยังเปิดอยู่แต่ไม่มี SessionID กรุณาตรวจแถวเดิมใน Sessions ก่อน ระบบจะไม่แก้หรือลบรอบนี้');
      if (!String(existing.Code || '').trim()) throw new Error('รอบนี้ยังเปิดอยู่แต่ไม่มีรหัสใน Sessions กรุณาตรวจแถวเดิมก่อน ห้ามสร้างทับ');
      return {ok:true, resumed:true, sessionId:String(existing.SessionID), room:room, subject:subject, date:date, code:String(existing.Code), checked:readRows_(ss.getSheetByName(CHECKINS_SHEET)).filter(function(x) { return String(x.SessionID || '').trim() === String(existing.SessionID || '').trim(); }).length};
    }
    var sessionId = Utilities.getUuid().replace(/-/g, '');
    var code = String(Math.floor(100000 + Math.random() * 900000));
    sh.appendRow([sessionId, room, subject, date, 0, code, true]);
    return {ok:true, resumed:false, sessionId:sessionId, room:room, subject:subject, date:date, code:code, checked:0};
  } finally { lock.releaseLock(); }
}

function closeTeacherSession(token, sessionId) {
  requireTeacher_(token);
  sessionId = String(sessionId || '').trim();
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(15000)) throw new Error('ระบบกำลังทำงาน กรุณาลองอีกครั้ง');
  try {
    var sh = SpreadsheetApp.getActiveSpreadsheet().getSheetByName(SESSIONS_SHEET);
    if (!sh || sh.getLastRow() < 2) throw new Error('ไม่พบรอบเช็คชื่อ');
    var data = sh.getDataRange().getValues();
    var headers = data[0].map(function(v) { return String(v).trim(); });
    var idCol = headers.indexOf('SessionID');
    var openCol = headers.indexOf('Open');
    if (idCol < 0 || openCol < 0) throw new Error('หัวคอลัมน์ Sessions ไม่ครบ');
    for (var i = 1; i < data.length; i++) if (String(data[i][idCol]).trim() === sessionId) {
      sh.getRange(i + 1, openCol + 1).setValue(false);
      return {ok:true, closed:true};
    }
    throw new Error('ไม่พบ SessionID นี้');
  } finally { lock.releaseLock(); }
}

function requireTeacher_(token) {
  var key = 'teacherSession:' + hashText_(String(token || ''));
  if (!token || CacheService.getScriptCache().get(key) !== '1') throw new Error('เซสชันครูหมดอายุ กรุณาเข้าสู่ระบบใหม่');
}

function hashText_(value) {
  return Utilities.computeDigest(Utilities.DigestAlgorithm.SHA_256, String(value), Utilities.Charset.UTF_8).map(function(b) { return ('0' + ((b + 256) % 256).toString(16)).slice(-2); }).join('');
}

// Run once from the Apps Script editor, attached to the attendance spreadsheet.
function setupSheets() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  if (!ss) throw new Error('ให้เปิด Apps Script จาก Google Sheet ที่ต้องการเก็บข้อมูล');
  ensureSheet_(ss, ROSTER_SHEET, ['SID', 'Room', 'Name', 'StudentNo']);
  ensureSheet_(ss, SESSIONS_SHEET, ['SessionID', 'Room', 'Subject', 'Date', 'Period', 'Code', 'Open']);
  ensureSheet_(ss, CHECKINS_SHEET, ['SessionID', 'SID', 'Name', 'Room', 'Subject', 'Date', 'Period', 'ReceivedAt', 'DriveFileID', 'DriveURL', 'Bytes']);
  return 'สร้างชีต Roster, Sessions, Checkins แล้ว';
}

function ensureSheet_(ss, name, headers) {
  var sh = ss.getSheetByName(name) || ss.insertSheet(name);
  if (sh.getLastRow() === 0) sh.getRange(1, 1, 1, headers.length).setValues([headers]);
  sh.setFrozenRows(1);
  sh.getRange(1, 1, 1, headers.length).setFontWeight('bold');
  return sh;
}

function lookupStudent(sid, roomFilter) {
  sid = String(sid || '').replace(/\D/g, '');
  roomFilter = String(roomFilter || '').trim();
  if (!/^\d{4,20}$/.test(sid)) return { ok: false, error: 'กรอกรหัส SID ให้ถูกต้อง' };
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  if (!ss) return { ok: false, error: 'ยังไม่ได้ผูก Apps Script กับ Google Sheet' };
  var roster = readRows_(ss.getSheetByName(ROSTER_SHEET));
  var matches = roster.filter(function(r) { return String(r.SID).trim() === sid; });
  if (!matches.length) return { ok: false, error: 'ไม่พบ SID นี้ในทะเบียน' };
  var student = { sid: sid, name: String(matches[0].Name || ''), number: String(matches[0].StudentNo || ''), rooms: matches.map(function(r) { return String(r.Room || ''); }) };
  var sessions = readRows_(ss.getSheetByName(SESSIONS_SHEET)).filter(function(r) {
    var room = String(r.Room || '').trim();
    return isOpen_(r.Open) && (!roomFilter || room === roomFilter) && matches.some(function(m) { return String(m.Room || '').trim() === room; });
  }).map(function(r) {
    return { id: String(r.SessionID), room: String(r.Room), subject: String(r.Subject), date: dateText_(r.Date), period: String(r.Period), label: String(r.Subject) + ' · ' + String(r.Room) + ' · คาบ ' + String(r.Period) };
  });
  return { ok: true, student: student, sessions: sessions, roomFilter: roomFilter };
}

function submitCheckin(payload) {
  payload = payload || {};
  var sid = String(payload.sid || '').replace(/\D/g, '');
  var sessionId = String(payload.sessionId || '').trim();
  var code = String(payload.code || '').trim();
  var imageData = String(payload.imageData || '');
  if (!/^\d{4,20}$/.test(sid) || !sessionId || !/^\d{4,8}$/.test(code)) return { ok: false, error: 'กรุณาตรวจ SID และรหัสคาบ' };
  if (!imageData.startsWith('data:image/jpeg;base64,')) return { ok: false, error: 'กรุณาถ่ายหรือเลือกรูปก่อนส่ง' };
  var encoded = imageData.substring(imageData.indexOf(',') + 1);
  if (encoded.length > Math.ceil(PHOTO_MAX_BYTES * 4 / 3) + 8) return { ok: false, error: 'รูปใหญ่เกิน 1.2 MB' };
  var bytes = Utilities.base64Decode(encoded);
  if (bytes.length < 1000 || bytes.length > PHOTO_MAX_BYTES) return { ok: false, error: 'รูปต้องมีขนาดไม่เกิน 1.2 MB' };

  var lock = LockService.getScriptLock();
  if (!lock.tryLock(15000)) throw new Error('ระบบกำลังรับรายการจากหลายคน กรุณากดส่งอีกครั้ง');
  try {
    var ss = SpreadsheetApp.getActiveSpreadsheet();
    var sessions = readRows_(ss.getSheetByName(SESSIONS_SHEET));
    var session = sessions.find(function(r) { return String(r.SessionID).trim() === sessionId; });
    if (!session || !isOpen_(session.Open)) return { ok: false, error: 'คาบนี้ปิดรับเช็คชื่อแล้ว' };
    var roster = readRows_(ss.getSheetByName(ROSTER_SHEET));
    var studentRow = roster.find(function(r) { return String(r.SID).trim() === sid && String(r.Room).trim() === String(session.Room).trim(); });
    if (!studentRow) return { ok: false, error: 'SID นี้ไม่มีสิทธิ์เช็คชื่อในห้องที่เลือก' };
    if (String(session.Code).trim() !== code) return { ok: false, error: 'รหัสเช็คชื่อไม่ถูกต้อง' };
    var checkSheet = ss.getSheetByName(CHECKINS_SHEET);
    var checkRows = readRows_(checkSheet);
    var previous = checkRows.find(function(r) { return String(r.SessionID) === sessionId && String(r.SID) === sid; });
    if (previous) return { ok: true, already: true, name: String(studentRow.Name), receivedAt: isoDate_(previous.ReceivedAt) };

    var now = new Date();
    var date = Utilities.formatDate(now, TZ, 'ddMMyyyy');
    var beYear = String(Number(Utilities.formatDate(now, TZ, 'yyyy')) + 543);
    var subject = safeFile_(String(session.Subject || 'class'));
    var filename = beYear.slice(-2) + '-' + subject + '-' + sid + '-' + date.slice(0, 4) + beYear + '.jpg';
    var blob = Utilities.newBlob(bytes, 'image/jpeg', filename);
    var folder = photoFolder_();
    var file = folder.createFile(blob);
    checkSheet.appendRow([sessionId, sid, String(studentRow.Name), String(session.Room), String(session.Subject), dateText_(session.Date), String(session.Period), now, file.getId(), file.getUrl(), bytes.length]);
    return { ok: true, already: false, name: String(studentRow.Name), receivedAt: now.toISOString(), filename: filename };
  } finally {
    lock.releaseLock();
  }
}

function readRows_(sheet) {
  if (!sheet || sheet.getLastRow() < 2) return [];
  var data = sheet.getDataRange().getValues();
  var headers = data.shift().map(function(x) { return String(x).trim(); });
  return data.filter(function(row) { return row.some(function(v) { return v !== ''; }); }).map(function(row) {
    var out = {};
    headers.forEach(function(h, i) { out[h] = row[i]; });
    return out;
  });
}
function isOpen_(v) { return v === true || ['true', 'yes', '1', 'เปิด'].indexOf(String(v).trim().toLowerCase()) >= 0; }
function dateText_(v) { return v instanceof Date ? Utilities.formatDate(v, TZ, 'yyyy-MM-dd') : String(v || ''); }
function isoDate_(v) { return v instanceof Date ? v.toISOString() : String(v || ''); }
function safeFile_(s) { return s.replace(/[^\u0E00-\u0E7Fa-zA-Z0-9_-]+/g, '').slice(0, 70) || 'class'; }
function photoFolder_() {
  var props = PropertiesService.getScriptProperties();
  var id = props.getProperty('PHOTO_FOLDER_ID');
  if (id) { try { return DriveApp.getFolderById(id); } catch (e) {} }
  var it = DriveApp.getFoldersByName(PHOTO_FOLDER_NAME);
  var folder = it.hasNext() ? it.next() : DriveApp.createFolder(PHOTO_FOLDER_NAME);
  props.setProperty('PHOTO_FOLDER_ID', folder.getId());
  return folder;
}
