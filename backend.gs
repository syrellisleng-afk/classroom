function doGet(e) {
  // เปิดเพื่อให้อนุญาตการทำ Cross-Origin (CORS) ให้สามารถ fetch() จากเว็บอื่นได้
  var output = ContentService.createTextOutput();
  output.setMimeType(ContentService.MimeType.JSON);
  
  try {
    // กำหนด ID ของ Google Sheet ของคุณที่นี่
    // var SPREADSHEET_ID = "ใส่_ID_ของ_Google_Sheet_ตรงนี้";
    // var sheet = SpreadsheetApp.openById(SPREADSHEET_ID);
    
    // สำหรับการสาธิต ถ้ารันด้วย Web App มันจะอ่าน Active Spreadsheet ที่แนบสคริปต์นี้
    var sheet = SpreadsheetApp.getActiveSpreadsheet();
    
    var action = e.parameter.action || "getDashboard";
    var userEmail = e.parameter.email;
    
    if (!userEmail) {
      return responseJSON(output, { error: "Missing email parameter", success: false });
    }

    if (action === "getDashboard") {
      var data = buildDashboardData(sheet, userEmail);
      return responseJSON(output, { data: data, success: true });
    } else {
      return responseJSON(output, { error: "Unknown action", success: false });
    }

  } catch (error) {
    return responseJSON(output, { error: error.toString(), success: false });
  }
}

function responseJSON(output, payload) {
  output.setContent(JSON.stringify(payload));
  return output;
}

function buildDashboardData(ss, email) {
  // ดึงข้อมูลจากชีตต่างๆ
  var studentsSheet = ss.getSheetByName("Students");
  var worksSheet = ss.getSheetByName("Works");
  var scoresSheet = ss.getSheetByName("Scores");
  var settingsSheet = ss.getSheetByName("Settings");
  
  // โครงสร้างสำหรับคืนค่า
  var response = {
    role: "student", // ค่าเริ่มต้น (student หรือ teacher)
    user: null,      // ข้อมูลผู้ใช้
    rooms: {}        // ข้อมูลห้องเรียนและวิชา
  };
  
  var studentsData = getSheetDataAsObjects(studentsSheet);
  
  // เช็คสิทธิ์ (จำลองว่าถ้าเป็นครู จะมี email เฉพาะ เช่น teacher@school.com หรือเช็คจากตาราง Teachers)
  // ในที่นี้สมมติว่าถ้าไม่ใช่นักเรียนที่มีในตาราง ให้ถือว่าเป็นครู (หรือคุณอาจจะสร้างชีต Teachers แยก)
  var student = studentsData.find(function(s) { return s.Email === email; });
  
  if (student) {
    response.role = "student";
    response.user = { id: student.StudentID, name: student.Name, room: student.Room };
  } else {
    // ถ้าไม่ใช่นักเรียน ให้ถือว่าเป็นครู (สมมติชั่วคราว)
    response.role = "teacher";
    response.user = { name: "คุณครู (" + email + ")" };
  }

  // --- สร้างโครงสร้างห้องเรียน (Rooms & Subjects) ---
  var worksData = getSheetDataAsObjects(worksSheet);
  var scoresData = getSheetDataAsObjects(scoresSheet);
  var settingsData = getSheetDataAsObjects(settingsSheet);
  
  // จำลองโครงสร้าง rooms เหมือนใน frontend: rooms[rid].subjects[sid].works...
  // ในการนำไปใช้งานจริง คุณจะต้องใช้ loop นำข้อมูล worksData, scoresData มาประกอบกัน
  // เนื่องจากในตัวอย่างนี้เป็นเพียง API Template จึงขอจำลองข้อมูล JSON ให้อยู่ในโครงสร้างที่ถูกต้อง
  
  // (ตัวอย่าง การประกอบข้อมูล)
  // ...
  
  return response;
}

// Helper: ดึงข้อมูลจากชีตมาเป็น Array ของ Object (โดยใช้ Header แถวแรกเป็น Key)
function getSheetDataAsObjects(sheet) {
  if (!sheet) return [];
  var data = sheet.getDataRange().getValues();
  if (data.length < 2) return [];
  
  var headers = data[0];
  var results = [];
  
  for (var i = 1; i < data.length; i++) {
    var row = data[i];
    var obj = {};
    for (var j = 0; j < headers.length; j++) {
      obj[headers[j]] = row[j];
    }
    results.push(obj);
  }
  return results;
}
