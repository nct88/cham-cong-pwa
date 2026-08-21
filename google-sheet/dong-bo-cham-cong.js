/*** ĐỒNG BỘ CHẤM CÔNG DŨNG MOBILE → GOOGLE SHEET ***/
const CONFIG = {
  API_URL: PropertiesService.getScriptProperties().getProperty('DUNG_API_URL') || '',
  SHEET_NAME: '',                 // để trống = tự chọn tab "THÁNG <số>" theo tháng hiện tại
  DAY_HEADER_ROW: 3,              // dòng chứa số ngày 01..30
  NAME_COL: 2,                    // cột B = Họ và tên
  DEPT_COL: 3,                    // cột C = Bộ phận
  FIRST_DATA_ROW: 5,
  LAST_DATA_ROW: 40,
  // Ký hiệu theo CA khi đi làm:
  SHIFT_LABELS: { 'Ca 1': 'C1', 'Ca 2': 'C2', 'Gãy': 'G', 'Full': 'FULL' },
  // Ký hiệu theo trạng thái khác:
  STATUS_LABELS: { off: 'OFF', off_inferred: 'OFF', no_checkin: 'KCC' },
  MARK_LATE: true,                // thêm "*" nếu đi trễ (vd C1*, G*)
  WRITE_TOTALS: false,             // false: để "Tổng cộng ngày công"/"Số ngày OFF" giữ công thức có sẵn trên sheet, không bị setValue() ghi đè
  NAME_OVERRIDES: {
    // 'username_hệ_thống': { name: 'Tên trên sheet', dept: 'Bộ phận (tuỳ chọn)' }
  },
  // Gửi ẢNH bảng thật lên Telegram:
  EXPORT_RANGE: 'A1:AM20',
  PDF2PNG_URL: PropertiesService.getScriptProperties().getProperty('DUNG_PDF2PNG_URL') || '',
  SYNC_TOKEN: PropertiesService.getScriptProperties().getProperty('DUNG_SYNC_TOKEN') || '',
  _forceMonth: null,
  _forceSheet: null,
};

function onOpen() {
  SpreadsheetApp.getUi().createMenu('⏱️ Chấm công')
    .addItem('🔄 Đồng bộ ngay', 'syncAttendance')
    .addItem('📅 Đồng bộ tháng khác…', 'syncOtherMonthPrompt')
    .addItem('📷 Gửi ẢNH bảng chấm công → Telegram', 'sendSheetImageToTelegram')
    .addItem('⏰ Bật tự động 21h', 'setupDailyTrigger')
    .addItem('📋 Kiểm tra lịch tự động', 'checkTriggers')
    .addToUi();
}

function cellLabel(cell) {
  if (cell.status === 'worked') {
    let lb = CONFIG.SHIFT_LABELS[cell.shift] || 'G';
    if (CONFIG.MARK_LATE && cell.late) lb += '*';
    return lb;
  }
  return CONFIG.STATUS_LABELS[cell.status] !== undefined ? CONFIG.STATUS_LABELS[cell.status] : '';
}

function requireConfig(needPdf) {
  if (!CONFIG.API_URL) throw new Error('Thiếu Script Property DUNG_API_URL');
  if (!CONFIG.SYNC_TOKEN) throw new Error('Thiếu Script Property DUNG_SYNC_TOKEN');
  if (needPdf && !CONFIG.PDF2PNG_URL) throw new Error('Thiếu Script Property DUNG_PDF2PNG_URL');
}

function syncAttendance() {
  requireConfig(false);
  const ym = CONFIG._forceMonth || Utilities.formatDate(new Date(), 'Asia/Ho_Chi_Minh', 'yyyy-MM');
  const monthNum = parseInt(ym.split('-')[1], 10);

  const res = UrlFetchApp.fetch(CONFIG.API_URL + (CONFIG.API_URL.indexOf('?') >= 0 ? '&' : '?') + 'token=' + encodeURIComponent(CONFIG.SYNC_TOKEN) + '&month=' + encodeURIComponent(ym), { muteHttpExceptions: true });
  const data = JSON.parse(res.getContentText());
  if (!data.ok) throw new Error('API lỗi: ' + (data.error || '?'));

  const ss = SpreadsheetApp.getActiveSpreadsheet();
  const sheetName = CONFIG._forceSheet || CONFIG.SHEET_NAME || ('THÁNG ' + monthNum);
  const sh = ss.getSheetByName(sheetName);
  if (!sh) throw new Error('Không tìm thấy tab "' + sheetName + '"');

  const lastCol = sh.getLastColumn();
  const headerVals = sh.getRange(CONFIG.DAY_HEADER_ROW, 1, 1, lastCol).getDisplayValues()[0];
  const dayCol = {}; let lastDayCol = 0;
  headerVals.forEach((v, i) => {
    const n = parseInt(String(v).trim(), 10);
    if (n >= 1 && n <= 31) { dayCol[n] = i + 1; lastDayCol = Math.max(lastDayCol, i + 1); }
  });

  let workCol = 0, offCol = 0;
  if (CONFIG.WRITE_TOTALS && lastDayCol < lastCol) {
    const top = sh.getRange(1, lastDayCol + 1, CONFIG.DAY_HEADER_ROW + 1, lastCol - lastDayCol).getDisplayValues();
    for (let r = 0; r < top.length; r++) for (let c = 0; c < top[r].length; c++) {
      const t = norm(top[r][c]); const col = lastDayCol + 1 + c;
      if (!workCol && t.indexOf('ngay cong') >= 0) workCol = col;
      if (!offCol && t.indexOf('off') >= 0) offCol = col;
    }
  }

  const rng = sh.getRange(CONFIG.FIRST_DATA_ROW, 1, CONFIG.LAST_DATA_ROW - CONFIG.FIRST_DATA_ROW + 1, Math.max(CONFIG.NAME_COL, CONFIG.DEPT_COL)).getDisplayValues();
  const sheetRows = [];
  rng.forEach((r, i) => {
    const nm = String(r[CONFIG.NAME_COL - 1] || '').trim();
    if (nm) sheetRows.push({ row: CONFIG.FIRST_DATA_ROW + i, name: norm(nm), dept: norm(r[CONFIG.DEPT_COL - 1] || '') });
  });

  let updated = 0; const missing = [];
  data.employees.forEach((emp) => {
    const ov = CONFIG.NAME_OVERRIDES[emp.username] || {};
    const wantName = norm(ov.name || emp.name);
    const wantDept = ov.dept ? norm(ov.dept) : null;
    let m = sheetRows.filter((sr) => sr.name === wantName);
    if (m.length > 1 && wantDept) m = m.filter((sr) => sr.dept.indexOf(wantDept) >= 0);
    if (m.length === 0) { missing.push(emp.name); return; }
    const row = m[0].row;
    Object.keys(emp.cells).forEach((date) => {
      const col = dayCol[parseInt(date.split('-')[2], 10)];
      if (!col) return;
      sh.getRange(row, col).setValue(cellLabel(emp.cells[date]));
    });
    if (CONFIG.WRITE_TOTALS) {
      if (workCol) sh.getRange(row, workCol).setValue(emp.work_days);
      if (offCol) sh.getRange(row, offCol).setValue(emp.off_days + emp.inferred_off_days);
    }
    updated++;
  });

  Logger.log('Đồng bộ ' + updated + '/' + data.employees.length + ' NV → ' + sheetName
    + ' | số cột ngày: ' + Object.keys(dayCol).length
    + (missing.length ? ' | KHÔNG khớp: ' + missing.join(', ') : ''));
}

function syncOtherMonthPrompt() {
  const ui = SpreadsheetApp.getUi();
  const r = ui.prompt('Đồng bộ tháng khác', 'Nhập tháng dạng YYYY-MM (vd 2026-05):', ui.ButtonSet.OK_CANCEL);
  if (r.getSelectedButton() !== ui.Button.OK) return;
  const ym = r.getResponseText().trim();
  if (!/^\d{4}-\d{2}$/.test(ym)) { ui.alert('Sai định dạng. Ví dụ: 2026-05'); return; }
  const sheetName = CONFIG.SHEET_NAME || ('THÁNG ' + parseInt(ym.split('-')[1], 10));
  try {
    CONFIG._forceMonth = ym; CONFIG._forceSheet = sheetName;
    syncAttendance();
    ui.alert('Đã đồng bộ tháng ' + ym + ' → tab "' + sheetName + '"');
  } finally {
    CONFIG._forceMonth = null; CONFIG._forceSheet = null;
  }
}

function sendSheetImageToTelegram() {
  requireConfig(true);
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  const ym = Utilities.formatDate(new Date(), 'Asia/Ho_Chi_Minh', 'yyyy-MM');
  const monthNum = parseInt(ym.split('-')[1], 10);
  const sheetName = CONFIG.SHEET_NAME || ('THÁNG ' + monthNum);
  const sh = ss.getSheetByName(sheetName);
  if (!sh) throw new Error('Không tìm thấy tab "' + sheetName + '"');

  const params = {
    format: 'pdf', gid: sh.getSheetId(), range: CONFIG.EXPORT_RANGE,
    portrait: false, scale: 4, gridlines: true,
    sheetnames: false, printtitle: false, pagenumbers: false, fzr: false,
    top_margin: 0.1, bottom_margin: 0.1, left_margin: 0.1, right_margin: 0.1
  };
  const qs = Object.keys(params).map(k => k + '=' + encodeURIComponent(params[k])).join('&');
  const url = 'https://docs.google.com/spreadsheets/d/' + ss.getId() + '/export?' + qs;
  const pdf = UrlFetchApp.fetch(url, {
    headers: { Authorization: 'Bearer ' + ScriptApp.getOAuthToken() }, muteHttpExceptions: true
  }).getBlob().setName('chamcong.pdf');

  const res = UrlFetchApp.fetch(CONFIG.PDF2PNG_URL, {
    method: 'post', muteHttpExceptions: true,
    payload: { token: CONFIG.SYNC_TOKEN, month: ym, pdf: pdf }
  });
  const r = JSON.parse(res.getContentText());
  try {
    SpreadsheetApp.getUi().alert(r.ok ? 'Đã gửi ẢNH bảng chấm công lên Telegram ✅' : ('Lỗi: ' + (r.error || '?')));
  } catch (e) {}
}

function norm(s) {
  return String(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').replace(/\s+/g, ' ').trim();
}

function setupDailyTrigger() {
  ScriptApp.getProjectTriggers().forEach((t) => { if (t.getHandlerFunction() === 'syncAttendance') ScriptApp.deleteTrigger(t); });
  ScriptApp.newTrigger('syncAttendance').timeBased().atHour(21).everyDays(1).create();
  try { SpreadsheetApp.getUi().alert('Đã bật tự động đồng bộ 21h mỗi ngày ✅'); } catch (e) {}
}

function checkTriggers() {
  const t = ScriptApp.getProjectTriggers().filter(x => x.getHandlerFunction() === 'syncAttendance');
  SpreadsheetApp.getUi().alert(t.length
    ? ('Đang có ' + t.length + ' lịch tự động cho syncAttendance ✅')
    : 'Chưa có lịch tự động. Hãy bấm "Bật tự động 21h".');
}