// BIẾN TOÀN CỤC
let locationCheckInterval = null;
let currentLocation = null;
let isInsideStore = false;
let gpsPermissionGranted = false;
let isRequestingGPS = false;
let isSubmittingCheckin = false;
let cachedUserData = null;
let adminTestProfile = '';
let adminDashboardDate = '';
let activeAppTab = 'attendance';
let assignedStore = {
    name: 'Chi nhánh mẫu',
    latitude: 10.762622,
    longitude: 106.660172,
    radius: 100
};

function switchAppTab(tabName, options = {}) {
    const targetButton = document.querySelector(`[data-app-tab="${tabName}"]`);
    const targetPanel = document.querySelector(`[data-tab-panel="${tabName}"]`);
    if (!targetButton || !targetPanel || targetButton.hidden) return;

    activeAppTab = tabName;
    document.querySelectorAll('[data-app-tab]').forEach((button) => {
        const isActive = button.dataset.appTab === tabName;
        button.classList.toggle('is-active', isActive);
        if (isActive) button.setAttribute('aria-current', 'page');
        else button.removeAttribute('aria-current');
    });

    document.querySelectorAll('[data-tab-panel]').forEach((panel) => {
        const isActive = panel.dataset.tabPanel === tabName;
        panel.classList.toggle('is-active', isActive);
        panel.hidden = !isActive;
    });

    if (options.scroll !== false) {
        window.scrollTo({ top: 0, behavior: 'auto' });
    }
}

function switchSubTab(buttonSelector, panelSelector, dataKey, tabName) {
    document.querySelectorAll(buttonSelector).forEach((button) => {
        const isActive = button.dataset[dataKey] === tabName;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    document.querySelectorAll(panelSelector).forEach((panel) => {
        const isActive = panel.dataset[dataKey.replace('Tab', 'Panel')] === tabName;
        panel.classList.toggle('is-active', isActive);
        panel.hidden = !isActive;
    });
}

function switchRequestTab(tabName) {
    switchSubTab('[data-request-tab]', '[data-request-panel]', 'requestTab', tabName);
}

function switchAdminTab(tabName) {
    switchSubTab('[data-admin-tab]', '[data-admin-panel]', 'adminTab', tabName);
}

function switchSwapMode(modeName) {
    document.querySelectorAll('[data-swap-mode]').forEach((button) => {
        const isActive = button.dataset.swapMode === modeName;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    document.querySelectorAll('[data-swap-mode-panel]').forEach((panel) => {
        const isActive = panel.dataset.swapModePanel === modeName;
        panel.classList.toggle('is-active', isActive);
        panel.hidden = !isActive;
    });
}

function switchAttendanceMode(modeName) {
    document.querySelectorAll('[data-attendance-mode]').forEach((button) => {
        const isActive = button.dataset.attendanceMode === modeName;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    document.querySelectorAll('[data-attendance-mode-panel]').forEach((panel) => {
        const isActive = panel.dataset.attendanceModePanel === modeName;
        panel.classList.toggle('is-active', isActive);
        panel.hidden = !isActive;
    });
    document.querySelector('.attendance-card')?.classList.toggle('is-swap-mode', modeName === 'swap');
    window.scrollTo({ top: 0, behavior: 'auto' });
}

function updateAppNavigation(userData) {
    const isAdmin = !!userData?.is_admin;
    const adminButton = document.getElementById('tabAdmin');
    const adminPanel = document.getElementById('adminTabPanel');
    if (adminButton) adminButton.hidden = !isAdmin;

    if (!isAdmin && activeAppTab === 'admin') {
        switchAppTab('attendance', { scroll: false });
        return;
    }

    if (adminPanel && activeAppTab !== 'admin') {
        adminPanel.hidden = true;
    }
}

function initializeAppNavigation() {
    document.querySelectorAll('[data-app-tab]').forEach((button) => {
        button.addEventListener('click', () => {
            switchAppTab(button.dataset.appTab);
            if (button.dataset.appTab === 'attendance') switchAttendanceMode('checkin');
        });
    });
    document.querySelectorAll('[data-request-tab]').forEach((button) => {
        button.addEventListener('click', () => switchRequestTab(button.dataset.requestTab));
    });
    document.querySelectorAll('[data-admin-tab]').forEach((button) => {
        button.addEventListener('click', () => switchAdminTab(button.dataset.adminTab));
    });
    document.querySelectorAll('[data-swap-mode]').forEach((button) => {
        button.addEventListener('click', () => switchSwapMode(button.dataset.swapMode));
    });
    document.querySelectorAll('[data-attendance-mode]').forEach((button) => {
        button.addEventListener('click', () => switchAttendanceMode(button.dataset.attendanceMode));
    });

    switchAppTab('attendance', { scroll: false });
    switchRequestTab('off');
    switchAdminTab('overview');
    switchSwapMode('self');
    switchAttendanceMode('checkin');
}

function isIOSSafari() {
    const ua = navigator.userAgent || '';
    const isIOS = /iPhone|iPad|iPod/i.test(ua);
    const isSafari = /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|DuckDuckGo/i.test(ua);
    return isIOS && isSafari;
}

function isLocationSupportedContext() {
    return window.isSecureContext || location.hostname === 'localhost' || location.hostname === '127.0.0.1';
}

function updateSafariGPSHelper(message = '', isVisible = false) {
    const helperWrap = document.getElementById('gpsSafariHelper');
    const helperText = document.getElementById('gpsSafariText');
    const helperButton = document.getElementById('gpsSafariButton');

    if (!helperWrap || !helperText || !helperButton) return;

    if (isVisible) {
        helperWrap.style.display = 'block';
        helperText.textContent = message;
        helperButton.style.display = isIOSSafari() ? 'inline-flex' : 'none';
        return;
    }

    helperWrap.style.display = 'none';
    helperText.textContent = '';
    helperButton.style.display = 'none';
}

function updateActionButtons(disabled = false) {
    const buttons = document.querySelectorAll('[data-checkin-action]');
    buttons.forEach((button) => {
        button.disabled = disabled;
        button.classList.toggle('btn-disabled', disabled);
    });
}

function getDeviceId() {
    let deviceId = localStorage.getItem('deviceId');
    if (!deviceId) {
        deviceId = 'device_' + Date.now() + '_' + Math.random().toString(36).slice(2, 11);
        localStorage.setItem('deviceId', deviceId);
    }
    return deviceId;
}

async function fetchJson(url, options = {}) {
    const response = await fetch(url, options);
    return response.json();
}

// ===== LỊCH DROPDOWN CHUẨN VIỆT NAM (thay input[type=date] mặc định của trình duyệt) =====
const VN_WEEKDAYS = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN']; // tuần bắt đầu từ Thứ 2

function uiIconMarkup(name) {
    return `<svg class="ui-icon" aria-hidden="true"><use href="#ui-${name}"></use></svg>`;
}

function vnMonthLabel(year, monthIndex) {
    return `Tháng ${monthIndex + 1} năm ${year}`;
}

function parseISODate(str) {
    if (!str) return null;
    const [y, m, d] = String(str).split('-').map(Number);
    if (!y || !m || !d) return null;
    return new Date(y, m - 1, d);
}

function toISODate(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function initVNDatePicker(id) {
    const input = document.getElementById(id);
    if (!input || input.dataset.vnEnhanced === '1') return;
    input.dataset.vnEnhanced = '1';
    input.style.display = 'none';

    const wrapper = document.createElement('div');
    wrapper.className = 'vn-datepicker';

    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'vn-datepicker-trigger';
    trigger.setAttribute('aria-label', input.getAttribute('aria-label') || 'Chọn ngày');

    const valueSpan = document.createElement('span');
    valueSpan.className = 'vn-datepicker-value';
    valueSpan.textContent = input.value ? formatDateVN(input.value) : 'dd/mm/yyyy';

    const iconSpan = document.createElement('span');
    iconSpan.className = 'vn-datepicker-icon';
    iconSpan.innerHTML = uiIconMarkup('calendar');

    trigger.append(valueSpan, iconSpan);

    const panel = document.createElement('div');
    panel.className = 'vn-datepicker-panel';
    panel.hidden = true;

    wrapper.append(trigger, panel);
    input.insertAdjacentElement('afterend', wrapper);

    let viewDate = parseISODate(input.value) || new Date();

    function onOutsideClick(event) {
        if (!wrapper.contains(event.target)) closePanel();
    }

    function closePanel() {
        panel.hidden = true;
        trigger.classList.remove('vn-open');
        document.removeEventListener('click', onOutsideClick, true);
    }

    function selectDate(iso) {
        input.value = iso;
        valueSpan.textContent = formatDateVN(iso);
        input.dispatchEvent(new Event('change', { bubbles: true }));
        closePanel();
    }

    function render() {
        const y = viewDate.getFullYear();
        const m = viewDate.getMonth();
        const leading = (new Date(y, m, 1).getDay() + 6) % 7; // Chủ nhật=0 -> đưa về cuối tuần
        const daysInMonth = new Date(y, m + 1, 0).getDate();

        const todayISO = toISODate(new Date());
        const selectedISO = input.value || '';
        const minISO = input.min || '';
        const maxISO = input.max || '';

        let cells = '';
        for (let i = 0; i < leading; i++) cells += '<span class="vn-day vn-day-empty"></span>';
        for (let d = 1; d <= daysInMonth; d++) {
            const iso = `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
            const disabled = (minISO && iso < minISO) || (maxISO && iso > maxISO);
            const classes = ['vn-day'];
            if (iso === selectedISO) classes.push('vn-day-selected');
            if (iso === todayISO) classes.push('vn-day-today');
            if (disabled) classes.push('vn-day-disabled');
            cells += `<button type="button" class="${classes.join(' ')}" data-date="${iso}" ${disabled ? 'disabled' : ''}>${d}</button>`;
        }

        panel.innerHTML = `
            <div class="vn-datepicker-header">
                <button type="button" class="vn-nav vn-prev" aria-label="Tháng trước">‹</button>
                <span class="vn-month-label">${vnMonthLabel(y, m)}</span>
                <button type="button" class="vn-nav vn-next" aria-label="Tháng sau">›</button>
            </div>
            <div class="vn-weekdays">${VN_WEEKDAYS.map((w) => `<span>${w}</span>`).join('')}</div>
            <div class="vn-days">${cells}</div>
            <div class="vn-datepicker-footer">
                <button type="button" class="vn-today-btn">Hôm nay</button>
            </div>
        `;

        panel.querySelector('.vn-prev').addEventListener('click', () => {
            viewDate = new Date(y, m - 1, 1);
            render();
        });
        panel.querySelector('.vn-next').addEventListener('click', () => {
            viewDate = new Date(y, m + 1, 1);
            render();
        });
        panel.querySelector('.vn-today-btn').addEventListener('click', () => {
            if ((minISO && todayISO < minISO) || (maxISO && todayISO > maxISO)) return;
            selectDate(todayISO);
        });
        panel.querySelectorAll('.vn-day:not(.vn-day-disabled):not(.vn-day-empty)').forEach((btn) => {
            btn.addEventListener('click', () => selectDate(btn.dataset.date));
        });
    }

    trigger.addEventListener('click', () => {
        if (!panel.hidden) { closePanel(); return; }
        viewDate = parseISODate(input.value) || new Date();
        render();
        panel.hidden = false;
        trigger.classList.add('vn-open');
        document.addEventListener('click', onOutsideClick, true);
    });

    input._vnSync = () => {
        valueSpan.textContent = input.value ? formatDateVN(input.value) : 'dd/mm/yyyy';
    };
}

function syncVNDatePicker(id) {
    document.getElementById(id)?._vnSync?.();
}

// Biến thể lịch dropdown cho phép chọn NHIỀU ngày (dùng cho đăng ký OFF).
// input.value trở thành chuỗi các ngày ISO cách nhau bởi dấu phẩy (vd "2026-07-05,2026-07-12").
function initVNMultiDatePicker(id, chipsContainerId) {
    const input = document.getElementById(id);
    if (!input || input.dataset.vnEnhanced === '1') return;
    input.dataset.vnEnhanced = '1';
    // input[type=date] tự xoá giá trị không phải 1 ngày hợp lệ (vd "2026-07-05,2026-07-06" -> "")
    // nên phải đổi sang type=text trước khi chứa chuỗi nhiều ngày, nếu không registerOff luôn thấy 0 ngày.
    input.type = 'text';
    input.style.display = 'none';

    const chipsContainer = document.getElementById(chipsContainerId);
    const selected = new Set(
        (input.value || '').split(',').map((s) => s.trim()).filter(Boolean)
    );

    const wrapper = document.createElement('div');
    wrapper.className = 'vn-datepicker';

    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'vn-datepicker-trigger';
    trigger.setAttribute('aria-label', input.getAttribute('aria-label') || 'Chọn ngày nghỉ');

    const valueSpan = document.createElement('span');
    valueSpan.className = 'vn-datepicker-value';

    const iconSpan = document.createElement('span');
    iconSpan.className = 'vn-datepicker-icon';
    iconSpan.innerHTML = uiIconMarkup('calendar');
    trigger.append(valueSpan, iconSpan);

    const panel = document.createElement('div');
    panel.className = 'vn-datepicker-panel';
    panel.hidden = true;

    wrapper.append(trigger, panel);
    input.insertAdjacentElement('afterend', wrapper);

    let viewDate = new Date();

    function syncValue() {
        input.value = Array.from(selected).sort().join(',');
        valueSpan.textContent = selected.size ? `Đã chọn ${selected.size} ngày` : 'Chọn ngày nghỉ';
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function renderChips() {
        if (!chipsContainer) return;
        const dates = Array.from(selected).sort();
        chipsContainer.innerHTML = dates.map((iso) => `
            <span class="vn-chip">
                ${formatDateVN(iso)}
                <button type="button" class="vn-chip-remove" data-date="${iso}" aria-label="Bỏ chọn ${formatDateVN(iso)}">×</button>
            </span>
        `).join('');
        chipsContainer.querySelectorAll('.vn-chip-remove').forEach((btn) => {
            btn.addEventListener('click', () => {
                selected.delete(btn.dataset.date);
                syncValue();
                renderChips();
                if (!panel.hidden) render();
            });
        });
    }

    function toggleDate(iso) {
        if (selected.has(iso)) selected.delete(iso); else selected.add(iso);
        syncValue();
        renderChips();
        render();
    }

    function onOutsideClick(event) {
        if (!wrapper.contains(event.target)) closePanel();
    }
    function closePanel() {
        panel.hidden = true;
        trigger.classList.remove('vn-open');
        document.removeEventListener('click', onOutsideClick, true);
    }

    function render() {
        const y = viewDate.getFullYear();
        const m = viewDate.getMonth();
        const leading = (new Date(y, m, 1).getDay() + 6) % 7;
        const daysInMonth = new Date(y, m + 1, 0).getDate();
        const todayISO = toISODate(new Date());
        const minISO = input.min || todayISO;

        let cells = '';
        for (let i = 0; i < leading; i++) cells += '<span class="vn-day vn-day-empty"></span>';
        for (let d = 1; d <= daysInMonth; d++) {
            const iso = `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
            const disabled = minISO && iso < minISO;
            const classes = ['vn-day'];
            if (selected.has(iso)) classes.push('vn-day-selected');
            if (iso === todayISO) classes.push('vn-day-today');
            if (disabled) classes.push('vn-day-disabled');
            cells += `<button type="button" class="${classes.join(' ')}" data-date="${iso}" ${disabled ? 'disabled' : ''}>${d}</button>`;
        }

        panel.innerHTML = `
            <div class="vn-datepicker-header">
                <button type="button" class="vn-nav vn-prev" aria-label="Tháng trước">‹</button>
                <span class="vn-month-label">${vnMonthLabel(y, m)}</span>
                <button type="button" class="vn-nav vn-next" aria-label="Tháng sau">›</button>
            </div>
            <div class="vn-weekdays">${VN_WEEKDAYS.map((w) => `<span>${w}</span>`).join('')}</div>
            <div class="vn-days">${cells}</div>
            <div class="vn-datepicker-footer">
                <button type="button" class="vn-done-btn">Xong (${selected.size} ngày)</button>
            </div>
        `;

        panel.querySelector('.vn-prev').addEventListener('click', () => { viewDate = new Date(y, m - 1, 1); render(); });
        panel.querySelector('.vn-next').addEventListener('click', () => { viewDate = new Date(y, m + 1, 1); render(); });
        panel.querySelector('.vn-done-btn').addEventListener('click', () => closePanel());
        panel.querySelectorAll('.vn-day:not(.vn-day-disabled):not(.vn-day-empty)').forEach((btn) => {
            btn.addEventListener('click', () => toggleDate(btn.dataset.date));
        });
    }

    trigger.addEventListener('click', () => {
        if (!panel.hidden) { closePanel(); return; }
        render();
        panel.hidden = false;
        trigger.classList.add('vn-open');
        document.addEventListener('click', onOutsideClick, true);
    });

    input._vnMultiReset = () => {
        selected.clear();
        syncValue();
        renderChips();
    };

    syncValue();
    renderChips();
}

async function bootstrapCheckinScreen() {
    await loadUserLocationConfig(true);
    showCheckinScreen();
    await Promise.all([updateShiftOptions(), updateHistory(), loadOffData(), loadSwapData(), loadLateData()]);
    await loadAdminDashboard();
    requestGPSPermission();
}

// KHỞI TẠO
window.addEventListener('DOMContentLoaded', async () => {
    initializeAppNavigation();
    updateClock();
    setInterval(updateClock, 1000);

    const usernameInput = document.getElementById('username');
    const passwordInput = document.getElementById('password');
    [usernameInput, passwordInput].forEach((input) => {
        if (!input) return;
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                login();
            }
        });
    });

    ['historyDateInput', 'lateDateInput', 'swapDateInput'].forEach(initVNDatePicker);
    initVNMultiDatePicker('offDateInput', 'offSelectedDates');
    initVNMultiDatePicker('auditDateInput', 'auditSelectedDates');

    const historyDateInput = document.getElementById('historyDateInput');
    historyDateInput?.addEventListener('change', () => updateHistory());

    await autoLogin(getDeviceId());
});

// TỰ ĐỘNG ĐĂNG NHẬP
async function autoLogin(deviceId) {
    try {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 8000);

        const data = await fetchJson('auto_login.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ deviceId }),
            signal: controller.signal
        });

        clearTimeout(timeoutId);

        if (data.ok) {
            await bootstrapCheckinScreen();
        } else {
            showLoginScreen();
        }
    } catch (err) {
        console.error('Auto login error:', err);
        showLoginScreen();
    }
}

// ĐĂNG NHẬP THỦ CÔNG
async function login() {
    const username = document.getElementById('username')?.value.trim() || '';
    const password = document.getElementById('password')?.value.trim() || '';
    const deviceId = getDeviceId();

    if (!username || !password) {
        showMessage('Vui lòng nhập đầy đủ thông tin', true);
        return;
    }

    const loginButton = document.querySelector('#loginScreen .btn-primary');
    if (loginButton) loginButton.disabled = true;

    try {
        const data = await fetchJson('login.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ username, password, deviceId })
        });

        if (data.ok) {
            showMessage('Đăng nhập thành công!', false);
            setTimeout(async () => {
                await bootstrapCheckinScreen();
            }, 400);
        } else {
            showMessage(data.error || 'Đăng nhập thất bại', true);
        }
    } catch (err) {
        showMessage('Lỗi kết nối: ' + err.message, true);
    } finally {
        if (loginButton) loginButton.disabled = false;
    }
}

// ĐĂNG XUẤT
async function logout() {
    if (!confirm('Bạn có chắc muốn đăng xuất?')) return;

    stopLocationTracking();
    gpsPermissionGranted = false;
    currentLocation = null;
    isInsideStore = false;
    cachedUserData = null;

    try {
        await fetch('logout.php');
        localStorage.removeItem('deviceId');
        window.location.href = window.location.pathname + '?t=' + Date.now();
    } catch (err) {
        showMessage('Lỗi đăng xuất', true);
    }
}

// Lấy vị trí: ưu tiên GPS độ chính xác cao, nếu TIMEOUT (thường gặp khi đứng trong nhà,
// tín hiệu GPS yếu) thì tự động thử lại 1 lần bằng định vị mạng (WiFi/cell — nhanh hơn,
// đủ dùng vì bán kính cho phép của cửa hàng khá rộng) thay vì báo lỗi ngay.
function getPositionWithFallback(onSuccess, onError, timeoutMs) {
    navigator.geolocation.getCurrentPosition(
        onSuccess,
        (error) => {
            if (error.code === error.TIMEOUT) {
                navigator.geolocation.getCurrentPosition(
                    onSuccess,
                    onError,
                    { enableHighAccuracy: false, timeout: 8000, maximumAge: 15000 }
                );
                return;
            }
            onError(error);
        },
        { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 0 }
    );
}

// YÊU CẦU QUYỀN GPS
function requestGPSPermission(fromUserGesture = false) {
    if (!navigator.geolocation) {
        updateLocationStatus('outside', '❌ Thiết bị không hỗ trợ GPS');
        return;
    }

    const safariMode = isIOSSafari();
    if (safariMode && !isLocationSupportedContext()) {
        gpsPermissionGranted = false;
        updateSafariGPSHelper('⚠️ Safari chỉ cho lấy vị trí khi website chạy HTTPS.', true);
        updateLocationStatus('outside', '❌ Safari yêu cầu website chạy HTTPS để bật GPS');
        return;
    }

    if (safariMode && !fromUserGesture) {
        gpsPermissionGranted = false;
        updateSafariGPSHelper('📱 Trên Safari iPhone, hãy bấm nút bên dưới để cấp quyền GPS.', true);
        updateLocationStatus('checking', '📍 Safari cần bạn bấm nút Bật GPS để xin quyền vị trí');
        return;
    }

    if (isRequestingGPS) return;
    isRequestingGPS = true;
    updateSafariGPSHelper('', false);
    updateLocationStatus('checking', '📍 Đang yêu cầu quyền truy cập GPS...');

    getPositionWithFallback(
        (position) => {
            isRequestingGPS = false;
            gpsPermissionGranted = true;
            currentLocation = {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                accuracy: position.coords.accuracy
            };
            updateLocationStatus('inside', '✅ Đã cấp quyền GPS');
            startLocationTracking();
        },
        (error) => {
            isRequestingGPS = false;
            gpsPermissionGranted = false;
            let errorMsg = '';
            switch (error.code) {
                case error.PERMISSION_DENIED:
                    errorMsg = isIOSSafari()
                        ? '❌ Vui lòng cho phép vị trí trong Safari'
                        : '❌ Vui lòng cho phép truy cập vị trí';
                    if (isIOSSafari()) {
                        updateSafariGPSHelper('📱 Nếu đã chặn quyền, mở aA > Cài đặt trang web > Vị trí > Cho phép, rồi bấm lại nút Bật GPS.', true);
                    }
                    break;
                case error.POSITION_UNAVAILABLE:
                    errorMsg = '❌ Không thể xác định vị trí';
                    break;
                case error.TIMEOUT:
                    errorMsg = '⏱️ Quá thời gian chờ GPS';
                    break;
                default:
                    errorMsg = '❌ Lỗi GPS';
            }
            updateLocationStatus('outside', errorMsg);
        },
        10000
    );
}

function startLocationTracking() {
    if (!gpsPermissionGranted) return;
    stopLocationTracking();
    updateSafariGPSHelper('', false);
    checkLocation();
    locationCheckInterval = setInterval(checkLocation, 10000);
}

function stopLocationTracking() {
    if (locationCheckInterval) {
        clearInterval(locationCheckInterval);
        locationCheckInterval = null;
    }
}

function checkLocation() {
    if (!navigator.geolocation) {
        updateLocationStatus('outside', '❌ Thiết bị không hỗ trợ GPS');
        return;
    }

    updateLocationStatus('checking', '📍 Đang kiểm tra vị trí...');

    getPositionWithFallback(
        (position) => {
            currentLocation = {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                accuracy: position.coords.accuracy
            };

            const distance = calculateDistance(
                assignedStore.latitude,
                assignedStore.longitude,
                currentLocation.latitude,
                currentLocation.longitude
            );

            isInsideStore = distance <= assignedStore.radius;
            const accuracyText = Number.isFinite(currentLocation.accuracy)
                ? ` • GPS ±${Math.round(currentLocation.accuracy)}m`
                : '';

            if (isInsideStore) {
                updateLocationStatus('inside', `✅ Trong phạm vi ${assignedStore.name} (${Math.round(distance)}m)${accuracyText}`);
            } else {
                updateLocationStatus('outside', `⚠️ Ngoài phạm vi ${assignedStore.name} (${Math.round(distance)}m)${accuracyText}`);
            }
        },
        (error) => {
            currentLocation = null;
            isInsideStore = false;
            let errorMsg = '❌ ';
            switch (error.code) {
                case error.PERMISSION_DENIED:
                    errorMsg += 'Chưa cho phép truy cập vị trí';
                    gpsPermissionGranted = false;
                    break;
                case error.POSITION_UNAVAILABLE:
                    errorMsg += 'Không thể xác định vị trí';
                    break;
                case error.TIMEOUT:
                    errorMsg += 'Quá thời gian chờ GPS';
                    break;
                default:
                    errorMsg += 'Lỗi GPS';
            }
            updateLocationStatus('outside', errorMsg);
        },
        8000
    );
}

function updateLocationStatus(status, text) {
    const statusElement = document.getElementById('locationStatus');
    if (!statusElement) return;
    statusElement.className = 'location-status ' + status;
    statusElement.innerHTML = text;
}

function calculateDistance(lat1, lon1, lat2, lon2) {
    const R = 6371000;
    const phi1 = lat1 * Math.PI / 180;
    const phi2 = lat2 * Math.PI / 180;
    const deltaPhi = (lat2 - lat1) * Math.PI / 180;
    const deltaLambda = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(deltaPhi / 2) * Math.sin(deltaPhi / 2) +
              Math.cos(phi1) * Math.cos(phi2) *
              Math.sin(deltaLambda / 2) * Math.sin(deltaLambda / 2);
    const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    return R * c;
}

async function loadUserLocationConfig(force = false) {
    if (!force && cachedUserData) {
        return cachedUserData;
    }

    try {
        const url = adminTestProfile
            ? `get_user_info.php?profile=${encodeURIComponent(adminTestProfile)}`
            : 'get_user_info.php';
        const userData = await fetchJson(url);
        if (userData.ok && userData.location) {
            assignedStore = {
                name: userData.location.name || assignedStore.name,
                latitude: Number(userData.location.latitude ?? assignedStore.latitude),
                longitude: Number(userData.location.longitude ?? assignedStore.longitude),
                radius: Number(userData.location.radius ?? assignedStore.radius)
            };
        }

        cachedUserData = userData;
        return userData;
    } catch (err) {
        console.error('Lỗi lấy cấu hình vị trí:', err);
        return null;
    }
}

// CHẤM CÔNG
async function checkin(type) {
    if (isSubmittingCheckin) return;

    const shift = document.querySelector('input[name="shift"]:checked')?.value;
    if (!shift) {
        showMessage('❌ Vui lòng chọn ca làm việc', true);
        return;
    }

    const userData = await loadUserLocationConfig();
    const isAdmin = !!userData?.is_admin;
    const maxAccuracy = Number(userData?.gps_max_accuracy ?? 200);

    isSubmittingCheckin = true;
    updateActionButtons(true);
    showMessage('📍 Đang xác định vị trí chính xác...', false);

    const submitCheckin = async (payload) => {
        if (isAdmin && adminTestProfile) {
            payload.profile = adminTestProfile;
        }
        const data = await fetchJson('checkin.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (data.ok) {
            const isRecheck = !!data.is_recheck;
            const actionText = type === 'in' ? 'VÀO CA' : 'RA CA';
            const timingText = data.timing_info?.text ? ` (${data.timing_info.text})` : '';
                    const recheckText = isRecheck ? ` — đã ghi nhận chấm lại lần ${data.attempt}, lịch sử cũ vẫn được giữ.` : '';
                    showMessage(`✅ ${actionText} THÀNH CÔNG${timingText}${recheckText}`, false);
                    await updateHistory();
                    await loadAdminDashboard();
                    return;
                }

        showMessage('❌ ' + (data.error || 'Lỗi không xác định'), true);
    };

    getPositionWithFallback(
        async (position) => {
            const latitude = position.coords.latitude;
            const longitude = position.coords.longitude;
            const accuracy = position.coords.accuracy;

            currentLocation = { latitude, longitude, accuracy };
            const distance = calculateDistance(
                assignedStore.latitude,
                assignedStore.longitude,
                latitude,
                longitude
            );
            isInsideStore = distance <= assignedStore.radius;

            if (accuracy > maxAccuracy && !isAdmin) {
                isSubmittingCheckin = false;
                updateActionButtons(false);
                showMessage(`⚠️ GPS chưa đủ chính xác (±${Math.round(accuracy)}m). Vui lòng thử lại.`, true);
                return;
            }

            try {
                await submitCheckin({ type, shift, latitude, longitude, accuracy });
            } catch (err) {
                showMessage('❌ Lỗi kết nối: ' + err.message, true);
            } finally {
                isSubmittingCheckin = false;
                updateActionButtons(false);
            }
        },
        (error) => {
            let errorMsg = '';
            switch (error.code) {
                case error.PERMISSION_DENIED:
                    errorMsg = '🚫 Bạn chưa cho phép truy cập vị trí';
                    break;
                case error.POSITION_UNAVAILABLE:
                    errorMsg = '📡 Không thể xác định vị trí';
                    break;
                case error.TIMEOUT:
                    errorMsg = '⏱️ Quá thời gian chờ GPS';
                    break;
                default:
                    errorMsg = '❌ Lỗi GPS';
            }
            if (isAdmin) {
                submitCheckin({ type, shift })
                    .catch((err) => showMessage('❌ Lỗi kết nối: ' + err.message, true))
                    .finally(() => {
                        isSubmittingCheckin = false;
                        updateActionButtons(false);
                    });
                return;
            }

            isSubmittingCheckin = false;
            updateActionButtons(false);
            showMessage(errorMsg + '. Vui lòng bật vị trí chính xác, đứng yên vài giây rồi bấm lại.', true);
        },
        15000
    );
}

// CẬP NHẬT LỊCH SỬ
async function updateHistory() {
    try {
        const dateInput = document.getElementById('historyDateInput');
        const selectedDate = dateInput?.value || '';
        const url = selectedDate ? `history.php?date=${encodeURIComponent(selectedDate)}` : 'history.php';
        const data = await fetchJson(url);
        const historyDiv = document.getElementById('history');
        if (!historyDiv) return;

        if (!data.ok) {
            historyDiv.innerHTML = `<p class="history-empty">${escapeHtml(data.error || 'Không tải được lịch sử')}</p>`;
            return;
        }

        if (dateInput) {
            if (data.today) dateInput.max = data.today;
            if (!dateInput.value) dateInput.value = data.date || data.today;
            syncVNDatePicker('historyDateInput');
        }

        if (!data.logs || data.logs.length === 0) {
            const isToday = !data.date || data.date === data.today;
            historyDiv.innerHTML = `<p class="history-empty">Chưa có lịch sử chấm công ${isToday ? 'hôm nay' : `ngày ${formatDateVN(data.date)}`}</p>`;
            return;
        }

        historyDiv.innerHTML = data.logs.map((log) => {
            const typeIcon = log.type === 'in' ? '🟢' : '🔴';
            const typeText = log.type === 'in' ? 'Vào ca' : 'Ra ca';
            const typeClass = log.type === 'in' ? 'checkin-in' : 'checkin-out';
            const attemptBadge = log.is_recheck
                ? `<span class="history-badge history-badge-warning">Chấm lại lần ${log.attempt}</span>`
                : `<span class="history-badge">Lần ${log.attempt || 1}</span>`;
            const effectiveBadge = log.effective === false
                ? `<span class="history-badge history-badge-muted">Lịch sử cũ</span>`
                : `<span class="history-badge">Đang tính báo cáo</span>`;
            const timingDetail = log.timing_text
                ? `<div class="history-detail">⌛ ${log.timing_text}</div>`
                : '';
            const distanceDetail = Number.isFinite(Number(log.distance))
                ? `<div class="history-detail">📍 Cách điểm chấm: ${Math.round(Number(log.distance))}m</div>`
                : '';
            const accuracyDetail = Number.isFinite(Number(log.accuracy))
                ? `<div class="history-detail">🎯 Độ chính xác GPS: ±${Math.round(Number(log.accuracy))}m</div>`
                : '';

            return `
                <div class="history-item ${typeClass}">
                    <div class="history-row history-row-top">
                        <div class="history-title">${typeIcon} ${typeText}</div>
                        <div class="history-badges">${attemptBadge}${effectiveBadge}</div>
                    </div>
                    <div class="history-detail">⏰ Thời gian: ${log.time}</div>
                    <div class="history-detail">📅 Ca làm: ${log.shift}</div>
                    ${timingDetail}
                    ${distanceDetail}
                    ${accuracyDetail}
                </div>
            `;
        }).join('');
    } catch (err) {
        console.error('Lỗi lấy lịch sử:', err);
    }
}

function goToTodayHistory() {
    const dateInput = document.getElementById('historyDateInput');
    if (dateInput) dateInput.value = dateInput.max || '';
    updateHistory();
}

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatAdminTime(log) {
    if (!log) return '--:--';
    return escapeHtml(String(log.time || '').slice(0, 5) || '--:--');
}

function formatAdminStatus(person) {
    const status = person.status || 'no_checkin';
    if (status === 'worked') return '✅ Đã chấm';
    if (status === 'off_inferred') return '🟠 OFF suy luận';
    if (status === 'off') return '🟡 OFF';
    return '❌ Chưa chấm';
}

function renderAdminPerson(person) {
    const timingText = person.timing_info?.text ? ` • ${person.timing_info.text}` : '';
    const replacementText = person.replacement_note ? `<div>${escapeHtml(person.replacement_note)}</div>` : '';
    const logCount = Array.isArray(person.logs) ? person.logs.length : 0;
    const latestIn = person.latest_in;
    const latestOut = person.latest_out;
    const shift = person.shift || latestIn?.shift || latestOut?.shift || '';
    const isOff = (person.status || '') === 'off';
    const offBtnLabel = isOff ? 'Bỏ OFF' : 'Đánh dấu OFF';
    const swapName = person.swap_partner_name || '';
    const isPersonalShiftChange = person.swap_kind === 'self';
    const swapText = isPersonalShiftChange
        ? `<div>🔁 Đổi ca cá nhân: ${escapeHtml(person.swap_from_shift || '?')} → ${escapeHtml(shift || '?')}</div>`
        : (swapName ? `<div>🔄 Đổi ca với ${escapeHtml(swapName)}</div>` : '');
    const swapBtn = (swapName || isPersonalShiftChange)
        ? `<button class="btn btn-out btn-small" onclick="cancelMySwap('${escapeHtml(adminDashboardDate)}', '${escapeHtml(person.username)}')">Huỷ đổi ca</button>`
        : '';

    return `
        <div class="admin-person ${escapeHtml(person.status || 'no_checkin')}">
            <div class="admin-person-head">
                <div>
                    <div class="admin-person-name">${escapeHtml(person.name)}</div>
                    <div class="admin-person-meta">${escapeHtml(person.role)} • @${escapeHtml(person.username)}</div>
                </div>
                <span class="history-badge admin-status">${escapeHtml(formatAdminStatus(person))}</span>
            </div>
            <div class="admin-person-lines">
                <div>Ca: ${escapeHtml(shift || 'Chưa có')} • Vào: ${formatAdminTime(latestIn)} • Ra: ${formatAdminTime(latestOut)}${escapeHtml(timingText)}</div>
                <div>Log hôm nay: ${logCount} bản ghi${latestIn?.effective === false ? ' • Vào hiện tại không hiệu lực' : ''}</div>
                ${replacementText}
                ${swapText}
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:6px;">
                    <button class="btn btn-small ${isOff ? 'btn-out' : 'btn-primary'}" onclick="toggleEmployeeOff('${escapeHtml(person.username)}', ${isOff ? 'true' : 'false'})">${offBtnLabel}</button>
                    ${swapBtn}
                </div>
            </div>
        </div>
    `;
}

async function toggleEmployeeOff(username, currentlyOff) {
    try {
        const data = await fetchJson('set_off.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                username,
                date: adminDashboardDate || undefined,
                off: !currentlyOff
            })
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Không cập nhật được OFF'), true);
            return;
        }
        showMessage(`✅ Đã ${!currentlyOff ? 'đánh dấu' : 'bỏ'} OFF cho @${username}`, false);
        await loadAdminDashboard();
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

async function loadAdminDashboard() {
    const userData = await loadUserLocationConfig();
    updateAppNavigation(userData);
    const panel = document.getElementById('adminPanel');
    const dashboard = document.getElementById('adminDashboard');
    const auditCard = document.getElementById('adminAuditCard');
    if (!panel || !dashboard) return;

    if (!userData?.is_admin) {
        panel.style.display = 'none';
        dashboard.innerHTML = '';
        if (auditCard) auditCard.style.display = 'none';
        return;
    }

    panel.style.display = 'block';
    if (auditCard) auditCard.style.display = 'block';
    dashboard.innerHTML = '<p class="history-empty">Đang tải dữ liệu admin...</p>';

    try {
        const data = await fetchJson('admin_status.php');
        if (!data.ok) {
            dashboard.innerHTML = `<p class="history-empty">${escapeHtml(data.error || 'Không tải được dữ liệu admin')}</p>`;
            return;
        }

        adminDashboardDate = data.date || '';

        dashboard.innerHTML = (data.branches || []).map((branch) => `
            <div class="admin-branch">
                <div class="admin-branch-title">${escapeHtml(branch.name)}</div>
                ${(branch.groups || []).map((group) => `
                    <div class="admin-group">
                        <div class="admin-group-title">${escapeHtml(group.name)}</div>
                        ${(group.employees || []).map(renderAdminPerson).join('')}
                    </div>
                `).join('')}
            </div>
        `).join('');
    } catch (err) {
        dashboard.innerHTML = `<p class="history-empty">Lỗi tải admin: ${escapeHtml(err.message)}</p>`;
    }
}

// ===== TRA CỨU LOG NHÂN VIÊN (admin) =====
async function loadAuditLog() {
    const result = document.getElementById('auditLogResult');
    const username = (document.getElementById('auditUsernameInput')?.value || '').trim();
    if (!result) return;
    if (!username) {
        result.innerHTML = '<p class="history-empty">Vui lòng nhập tên đăng nhập cần tra cứu.</p>';
        return;
    }

    result.innerHTML = '<p class="history-empty">Đang tải log...</p>';
    try {
        const dateInput = document.getElementById('auditDateInput');
        const selectedDatesStr = dateInput?.value || '';
        const selectedDates = selectedDatesStr.split(',').map((s) => s.trim()).filter(Boolean);

        let url = `admin_audit_log.php?username=${encodeURIComponent(username)}`;

        if (selectedDates.length > 0) {
            const sortedDates = [...selectedDates].sort();
            const fromDate = sortedDates[0];
            const toDate = sortedDates[sortedDates.length - 1];
            url += `&from=${encodeURIComponent(fromDate)}&to=${encodeURIComponent(toDate)}`;
        }

        const data = await fetchJson(url);
        if (!data.ok) {
            result.innerHTML = `<p class="history-empty">${escapeHtml(data.error || 'Không tải được log')}</p>`;
            return;
        }

        let entries = Array.isArray(data.entries) ? data.entries : [];

        if (selectedDates.length > 0) {
            entries = entries.filter((e) => {
                const datePart = (e.ts || '').substring(0, 10);
                return selectedDates.includes(datePart);
            });
        }

        if (!entries.length) {
            const dateMsg = selectedDates.length 
                ? `vào các ngày đã chọn` 
                : `trong 30 ngày qua`;
            result.innerHTML = `<p class="history-empty">Không có log nào cho "${escapeHtml(username)}" ${dateMsg}.</p>`;
            return;
        }
        result.innerHTML = entries.map((e) => {
            const statusIcon = e.success ? '✅' : '❌';
            let contextStr = '';
            if (e.context) {
                if (typeof e.context === 'object') {
                    const parts = [];
                    if (e.context.shift) parts.push(`Ca: ${e.context.shift}`);
                    if (e.context.date) parts.push(`Ngày: ${formatDateVN(e.context.date)}`);
                    if (e.context.attempt) parts.push(`Lần: ${e.context.attempt}`);
                    if (e.context.distance !== undefined && e.context.distance !== null) {
                        parts.push(`Khoảng cách: ${e.context.distance}m`);
                    }
                    if (e.context.accuracy !== undefined && e.context.accuracy !== null) {
                        parts.push(`GPS ±${Math.round(e.context.accuracy)}m`);
                    }
                    if (e.context.timing_status) {
                        const statusLabels = {
                            'on_time': 'Đúng giờ',
                            'late': 'Trễ',
                            'late_excused': 'Trễ có phép',
                            'early': 'Sớm',
                            'early_out': 'Về sớm',
                            'late_out': 'Về muộn'
                        };
                        parts.push(`Giờ: ${statusLabels[e.context.timing_status] || e.context.timing_status}`);
                    }
                    if (e.context.partner_name || e.context.partner) {
                        parts.push(`Đồng nghiệp: ${e.context.partner_name || e.context.partner}`);
                    }
                    if (e.context.reason) {
                        parts.push(`Lý do: ${e.context.reason}`);
                    }
                    contextStr = parts.length ? parts.join(' | ') : JSON.stringify(e.context);
                } else {
                    contextStr = String(e.context);
                }
            }
            const contextHtml = contextStr ? `<div class="history-detail" style="font-weight: 500;">${escapeHtml(contextStr)}</div>` : '';
            const errorText = e.error ? `<div class="history-detail" style="color: #dc2626;">⚠️ ${escapeHtml(e.error)}</div>` : '';
            return `
                <div class="history-item ${e.success ? 'checkin-in' : 'checkin-out'}">
                    <div class="history-row history-row-top">
                        <div class="history-title">${statusIcon} ${escapeHtml(e.action || '')}</div>
                        <div class="history-detail">${escapeHtml(e.ts || '')}</div>
                    </div>
                    ${contextHtml}
                    ${errorText}
                </div>`;
        }).join('');
    } catch (err) {
        result.innerHTML = `<p class="history-empty">Lỗi tải log: ${escapeHtml(err.message)}</p>`;
    }
}

// ===== ĐĂNG KÝ NGHỈ (OFF) =====
function formatDateVN(dateStr) {
    if (!dateStr) return '';
    const parts = String(dateStr).split('-');
    return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : dateStr;
}

function revealLatestRequestRecord(listId) {
    requestAnimationFrame(() => {
        const list = document.getElementById(listId);
        const record = list?.lastElementChild;
        if (!record?.classList.contains('request-record')) return;

        const dock = document.querySelector('.bottom-nav');
        const safeBottom = (dock?.getBoundingClientRect().top || window.innerHeight) - 8;
        const overlap = record.getBoundingClientRect().bottom - safeBottom;
        if (overlap > 0) {
            window.scrollBy({ top: overlap, behavior: 'smooth' });
        }
    });
}

async function loadOffData() {
    const card = document.getElementById('offRequestCard');
    const list = document.getElementById('offList');
    const input = document.getElementById('offDateInput');
    if (!card || !list) return;

    try {
        const data = await fetchJson('request_off.php');
        if (!data.ok) return;

        if (input) {
            input.min = data.today;
        }

        const reasonSelect = document.getElementById('offReasonSelect');
        if (reasonSelect && reasonSelect.dataset.populated !== '1') {
            const opts = Array.isArray(data.reason_options) ? data.reason_options : [];
            reasonSelect.innerHTML = '<option value="">— Chọn lý do (nếu cần) —</option>'
                + opts.map((r) => `<option value="${escapeHtml(r)}">${escapeHtml(r)}</option>`).join('');
            reasonSelect.dataset.populated = '1';
        }

        const dates = Array.isArray(data.off_dates) ? data.off_dates : [];
        list.innerHTML = dates.length
            ? dates.map((d) => {
                const displayDate = escapeHtml(formatDateVN(d.date));
                const reasonText = d.reason
                    ? `<span>Lý do: <b>${escapeHtml(d.reason)}</b></span>`
                    : '<span>Không cần lý do</span>';
                return `
                <div class="history-item request-record">
                    <span class="request-record-content">
                        <span class="request-record-date">${displayDate}</span>
                        <span class="request-record-detail">${reasonText}</span>
                    </span>
                    <button class="btn btn-out btn-small request-record-action" aria-label="Huỷ OFF ngày ${displayDate}" onclick="cancelMyOff('${escapeHtml(d.date)}')">Huỷ</button>
                </div>`;
            }).join('')
            : '<p class="history-empty">Chưa đăng ký ngày nghỉ nào.</p>';
    } catch (err) {
        console.error('loadOffData error:', err);
    }
}

async function registerOff() {
    const input = document.getElementById('offDateInput');
    const dates = (input?.value || '').split(',').map((d) => d.trim()).filter(Boolean);
    const reason = document.getElementById('offReasonSelect')?.value || '';
    if (!dates.length) {
        showMessage('❌ Vui lòng chọn ít nhất 1 ngày nghỉ', true);
        return;
    }
    try {
        const data = await fetchJson('request_off.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ dates, off: true, reason })
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Lỗi đăng ký nghỉ'), true);
            return;
        }
        showMessage(`✅ Đã đăng ký OFF\n${dates.length} ngày`, false);
        input._vnMultiReset?.();
        const reasonSelect = document.getElementById('offReasonSelect');
        if (reasonSelect) reasonSelect.value = '';
        await loadOffData();
        revealLatestRequestRecord('offList');
        await loadAdminDashboard();
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

async function cancelMyOff(date) {
    const reason = (prompt(`Nhập lý do hủy ngày nghỉ ${formatDateVN(date)}:`) || '').trim();
    if (!reason) {
        showMessage('❌ Vui lòng nhập lý do hủy để hủy ngày nghỉ', true);
        return;
    }
    try {
        const data = await fetchJson('request_off.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ date, off: false, cancel_reason: reason })
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Lỗi hủy nghỉ'), true);
            return;
        }
        showMessage(`✅ Đã huỷ OFF\n${formatDateVN(date)}`, false);
        await loadOffData();
        await loadAdminDashboard();
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

// ===== XIN VÀO MUỘN (trễ có phép) =====
async function loadLateData() {
    const card = document.getElementById('lateRequestCard');
    const list = document.getElementById('lateList');
    const input = document.getElementById('lateDateInput');
    if (!card || !list) return;
    try {
        const data = await fetchJson('request_late.php');
        if (!data.ok) return;
        if (input && !input.value) { input.min = data.today; input.value = data.today; syncVNDatePicker('lateDateInput'); }
        const reqs = Array.isArray(data.requests) ? data.requests : [];
        list.innerHTML = reqs.length
            ? reqs.map((r) => {
                const displayDate = escapeHtml(formatDateVN(r.date));
                return `
                <div class="history-item request-record">
                    <span class="request-record-content">
                        <span class="request-record-date">${displayDate}</span>
                        <span class="request-record-detail"><span>Lý do: <b>${escapeHtml(r.reason || 'Không ghi')}</b></span></span>
                    </span>
                    <button class="btn btn-out btn-small request-record-action" aria-label="Huỷ xin vào muộn ngày ${displayDate}" onclick="cancelLate('${escapeHtml(r.date)}')">Huỷ</button>
                </div>`;
            }).join('')
            : '<p class="history-empty">Chưa có đơn xin vào muộn.</p>';
    } catch (err) {
        console.error('loadLateData error:', err);
    }
}

async function registerLate() {
    const date = document.getElementById('lateDateInput')?.value;
    const reason = (document.getElementById('lateReasonInput')?.value || '').trim();
    if (!date) { showMessage('❌ Vui lòng chọn ngày', true); return; }
    if (!reason) { showMessage('❌ Vui lòng nhập lý do', true); return; }
    try {
        const data = await fetchJson('request_late.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ date, on: true, reason })
        });
        if (!data.ok) { showMessage('❌ ' + (data.error || 'Lỗi'), true); return; }
        showMessage(`✅ Đã đăng ký vào muộn\n${formatDateVN(date)}`, false);
        const ri = document.getElementById('lateReasonInput'); if (ri) ri.value = '';
        await loadLateData();
        revealLatestRequestRecord('lateList');
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

async function cancelLate(date) {
    try {
        const data = await fetchJson('request_late.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ date, on: false })
        });
        if (!data.ok) { showMessage('❌ ' + (data.error || 'Lỗi'), true); return; }
        showMessage(`✅ Đã huỷ vào muộn\n${formatDateVN(date)}`, false);
        await loadLateData();
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

// ===== ĐỔI CA =====
async function loadSwapData() {
    const card = document.getElementById('swapCard');
    if (!card) return;

    try {
        const data = await fetchJson('swap.php');
        if (!data.ok) return;

        const dateInput = document.getElementById('swapDateInput');
        if (dateInput && !dateInput.value) {
            dateInput.min = data.today;
            dateInput.value = data.today;
            syncVNDatePicker('swapDateInput');
        }

        const partnerSelect = document.getElementById('swapPartnerSelect');
        if (partnerSelect) {
            const colleagues = Array.isArray(data.colleagues) ? data.colleagues : [];
            partnerSelect.innerHTML = colleagues.length
                ? colleagues.map((c) => `<option value="${escapeHtml(c.username)}">${escapeHtml(c.name)}</option>`).join('')
                : '<option value="">(Không có đồng nghiệp cùng bộ phận)</option>';
        }

        const shiftOptions = Array.isArray(data.shift_options) ? data.shift_options : [];
        const optionHtml = shiftOptions.map((s) => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
        const selfFromShift = document.getElementById('selfFromShift');
        const selfToShift = document.getElementById('selfToShift');
        const myShiftSel = document.getElementById('swapMyShift');
        const partnerShiftSel = document.getElementById('swapPartnerShift');
        if (selfFromShift) selfFromShift.innerHTML = optionHtml;
        if (selfToShift) {
            selfToShift.innerHTML = optionHtml;
            if (shiftOptions.length > 1) selfToShift.selectedIndex = 1;
        }
        if (myShiftSel) myShiftSel.innerHTML = optionHtml;
        if (partnerShiftSel) {
            partnerShiftSel.innerHTML = optionHtml;
            if (shiftOptions.length > 1) partnerShiftSel.selectedIndex = 1;
        }

        if (selfFromShift && selfToShift && selfFromShift.dataset.bound !== '1') {
            selfFromShift.dataset.bound = '1';
            selfFromShift.addEventListener('change', () => {
                if (selfToShift.value !== selfFromShift.value) return;
                const nextIndex = (selfFromShift.selectedIndex + 1) % Math.max(selfToShift.options.length, 1);
                selfToShift.selectedIndex = nextIndex;
            });
        }

        const list = document.getElementById('swapList');
        if (list) {
            const swaps = Array.isArray(data.my_swaps) ? data.my_swaps : [];
            const activeSelfChange = swaps.find((s) => s.kind === 'self' && s.date === dateInput?.value);
            if (activeSelfChange && selfFromShift && selfToShift) {
                selfFromShift.value = activeSelfChange.from_shift || selfFromShift.value;
                selfToShift.value = activeSelfChange.to_shift || activeSelfChange.my_shift || selfToShift.value;
            }
            list.innerHTML = swaps.length
                ? swaps.map((s) => {
                    const displayDate = escapeHtml(formatDateVN(s.date));
                    const detail = s.kind === 'self'
                        ? `<span><b>${escapeHtml(s.from_shift)}</b> → <b>${escapeHtml(s.to_shift || s.my_shift)}</b></span>`
                        : `<span>Tôi: <b>${escapeHtml(s.my_shift)}</b></span><span>${escapeHtml(s.partner_name)}: <b>${escapeHtml(s.partner_shift)}</b></span>`;
                    return `
                        <div class="history-item request-record">
                            <span class="request-record-content">
                                <span class="request-record-date">${displayDate}</span>
                                <span class="request-record-detail">${detail}</span>
                            </span>
                            <button class="btn btn-out btn-small request-record-action" aria-label="Huỷ đổi ca ngày ${displayDate}" onclick="cancelMySwap('${escapeHtml(s.date)}')">Huỷ</button>
                        </div>`;
                }).join('')
                : '<p class="history-empty">Chưa có đổi ca nào.</p>';
        }
    } catch (err) {
        console.error('loadSwapData error:', err);
    }
}

async function createPersonalShiftChange() {
    const date = document.getElementById('swapDateInput')?.value;
    const fromShift = document.getElementById('selfFromShift')?.value;
    const toShift = document.getElementById('selfToShift')?.value;

    if (!date || !fromShift || !toShift) {
        showMessage('❌ Vui lòng chọn ngày, ca đang xếp và ca muốn chuyển', true);
        return;
    }
    if (fromShift === toShift) {
        showMessage('❌ Ca đang xếp và ca muốn chuyển phải khác nhau', true);
        return;
    }

    try {
        const data = await fetchJson('swap.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'change_shift', date, from_shift: fromShift, to_shift: toShift })
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Không đăng ký được ca mới'), true);
            return;
        }
        showMessage(`✅ Đã đăng ký đổi ca\n${formatDateVN(date)} • ${data.from_shift} → ${data.to_shift}`, false);
        cachedUserData = null;
        await Promise.all([loadSwapData(), updateShiftOptions(), loadAdminDashboard()]);
        switchAttendanceMode('checkin');
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

async function createSwap() {
    const date = document.getElementById('swapDateInput')?.value;
    const partner = document.getElementById('swapPartnerSelect')?.value;
    const myShift = document.getElementById('swapMyShift')?.value;
    const partnerShift = document.getElementById('swapPartnerShift')?.value;

    if (!date || !partner || !myShift || !partnerShift) {
        showMessage('❌ Vui lòng điền đủ thông tin đổi ca', true);
        return;
    }
    if (myShift === partnerShift) {
        showMessage('❌ Hai ca phải khác nhau', true);
        return;
    }

    try {
        const data = await fetchJson('swap.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'create', date, partner, my_shift: myShift, partner_shift: partnerShift })
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Lỗi đổi ca'), true);
            return;
        }
        showMessage(`✅ Đã xác nhận đổi ca\n${formatDateVN(date)}\nTôi: ${data.my_shift}\n${data.partner_name}: ${data.partner_shift}`, false);
        cachedUserData = null;
        await Promise.all([loadSwapData(), updateShiftOptions(), loadAdminDashboard()]);
        switchAttendanceMode('checkin');
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

async function cancelMySwap(date, username) {
    try {
        const payload = { action: 'cancel', date };
        if (username) payload.username = username;
        const data = await fetchJson('swap.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        if (!data.ok) {
            showMessage('❌ ' + (data.error || 'Lỗi huỷ đổi ca'), true);
            return;
        }
        showMessage(`✅ Đã huỷ đổi ca\n${formatDateVN(date)}`, false);
        cachedUserData = null;
        await Promise.all([loadSwapData(), updateShiftOptions(), loadAdminDashboard()]);
        if (data.restored_shift) {
            const restoredInput = Array.from(document.querySelectorAll('input[name="shift"]'))
                .find((input) => input.value === data.restored_shift);
            if (restoredInput) restoredInput.checked = true;
        }
    } catch (err) {
        showMessage('❌ Lỗi kết nối: ' + err.message, true);
    }
}

// ===== PUSH NHẮC CHẤM RA CA =====
function urlB64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(base64);
    const arr = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
    return arr;
}

async function enablePushReminders() {
    try {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            showMessage('❌ Trình duyệt không hỗ trợ thông báo đẩy (iPhone cần "Thêm vào màn hình chính" rồi mở từ đó).', true);
            return;
        }
        const data = await loadUserLocationConfig();
        const vapid = data?.vapid_public_key;
        if (!vapid) { showMessage('❌ Server chưa có khóa VAPID', true); return; }

        const perm = await Notification.requestPermission();
        if (perm !== 'granted') { showMessage('⚠️ Bạn chưa cho phép thông báo', true); return; }

        const reg = await navigator.serviceWorker.register('/sw.js');
        await navigator.serviceWorker.ready;
        let sub = await reg.pushManager.getSubscription();
        if (!sub) {
            sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlB64ToUint8Array(vapid) });
        }
        const res = await fetchJson('save_subscription.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'subscribe', subscription: sub.toJSON() })
        });
        showMessage(res.ok ? '✅ Đã bật nhắc chấm ra ca trên máy này' : ('❌ ' + (res.error || 'Lỗi lưu')), !res.ok);
    } catch (err) {
        showMessage('❌ Lỗi bật nhắc: ' + err.message, true);
    }
}

function getActiveMessageElement() {
    const checkinScreen = document.getElementById('checkinScreen');
    const isCheckinVisible = checkinScreen && window.getComputedStyle(checkinScreen).display !== 'none';
    return document.getElementById(isCheckinVisible ? 'messageCheckin' : 'messageLogin');
}

function showMessage(msg, isError) {
    const msgDiv = getActiveMessageElement();
    if (!msgDiv) return;

    msgDiv.textContent = msg;
    msgDiv.className = 'message' + (msgDiv.id === 'messageCheckin' ? ' app-toast' : '') + ' ' + (isError ? 'error' : 'success');
    msgDiv.style.display = 'block';

    clearTimeout(showMessage._timer);
    showMessage._timer = setTimeout(() => {
        msgDiv.style.display = 'none';
    }, 4500);
}

function showLoginScreen() {
    document.getElementById('loginScreen').style.display = 'flex';
    document.getElementById('checkinScreen').style.display = 'none';
}

function showCheckinScreen() {
    document.getElementById('loginScreen').style.display = 'none';
    document.getElementById('checkinScreen').style.display = 'block';
    switchAppTab('attendance', { scroll: false });
    switchAttendanceMode('checkin');
}

function renderShiftGuide(shiftGuide) {
    const guideList = document.getElementById('shiftGuideList');
    const guideNotes = document.getElementById('shiftGuideNotes');
    if (!guideList || !guideNotes) return;

    const items = Array.isArray(shiftGuide?.items) ? shiftGuide.items : [];
    const notes = Array.isArray(shiftGuide?.notes) ? shiftGuide.notes : [];

    guideList.innerHTML = items.length
        ? items.map((item) => `
            <div class="guide-chip">
                <strong>${item.label}</strong>
                <span>${String(item.start).slice(0, 5)} - ${String(item.end).slice(0, 5)}</span>
            </div>
        `).join('')
        : '<div class="guide-empty">Chưa có dữ liệu ca làm việc.</div>';

    guideNotes.innerHTML = notes.length
        ? notes.map((note) => `<li>${note}</li>`).join('')
        : '<li>Không có ghi chú thêm.</li>';
}

// CẬP NHẬT TÙY CHỌN CA + THÔNG TIN USER
async function updateShiftOptions() {
    try {
        const data = await loadUserLocationConfig();
        if (!data || !data.ok) return;

        const nameEl = document.getElementById('userName');
        const roleEl = document.getElementById('userRole');
        const branchEl = document.getElementById('userBranch');
        const profileNameEl = document.getElementById('profileUserName');
        const profileRoleEl = document.getElementById('profileUserRole');
        const profileBranchEl = document.getElementById('profileUserBranch');
        const displayName = data.name || 'Nhân viên';
        const displayRole = data.role || '';
        const displayBranch = data.location?.name || assignedStore.name || '';
        if (nameEl) { nameEl.textContent = displayName; nameEl.title = displayName; }
        if (roleEl) { roleEl.textContent = displayRole; roleEl.title = displayRole; }
        if (branchEl) { branchEl.textContent = displayBranch; branchEl.title = displayBranch; }
        if (profileNameEl) profileNameEl.textContent = displayName;
        if (profileRoleEl) profileRoleEl.textContent = displayRole;
        if (profileBranchEl) profileBranchEl.textContent = displayBranch;
        updateAppNavigation(data);

        const shift3Input = document.getElementById('shift3');
        const shift3LabelSpan = document.querySelector('label[for="shift3"] span');
        if (shift3Input && shift3LabelSpan) {
            if (data.uses_full_shift_label) {
                shift3Input.value = 'Full';
                shift3LabelSpan.textContent = 'Full';
            } else {
                shift3Input.value = 'Gãy';
                shift3LabelSpan.textContent = 'Gãy';
            }
        }

        applyShiftRecommendations(data.shift_recommendations || {});
        applyRegisteredShift(data.registered_shift || '', data.registered_shift_kind || '');
        renderAdminProfileSelector(data);
        renderShiftGuide(data.shift_guide);
    } catch (err) {
        console.error('updateShiftOptions error:', err);
    }
}

// Làm mờ ca không phù hợp dựa trên gợi ý của bộ phận (vẫn chọn được — chỉ mờ, không khoá)
function applyShiftRecommendations(recommendations) {
    const inputs = document.querySelectorAll('input[name="shift"]');
    let firstRecommended = null;
    inputs.forEach((input) => {
        const label = document.querySelector(`label[for="${input.id}"]`);
        if (!label) return;
        // Mặc định coi là phù hợp nếu backend không trả về key tương ứng
        const ok = recommendations[input.value] !== false;
        label.style.opacity = ok ? '1' : '0.4';
        label.title = ok ? '' : 'Đồng nghiệp đã chấm ca tương ứng — cân nhắc ca khác hoặc đăng ký OFF';
        if (ok && !firstRecommended) firstRecommended = input;
    });
    // Tự chọn ca phù hợp đầu tiên nếu ca đang chọn bị mờ
    const checked = document.querySelector('input[name="shift"]:checked');
    if (firstRecommended && checked && recommendations[checked.value] === false) {
        firstRecommended.checked = true;
    }
}

function applyRegisteredShift(shift, kind = '') {
    const notice = document.getElementById('registeredShiftNotice');
    document.querySelectorAll('.shift-option').forEach((label) => label.classList.remove('is-registered'));

    if (!shift) {
        if (notice) notice.hidden = true;
        return;
    }

    const matchingInput = Array.from(document.querySelectorAll('input[name="shift"]'))
        .find((input) => input.value === shift);
    if (!matchingInput) {
        if (notice) notice.hidden = true;
        return;
    }

    matchingInput.checked = true;
    const matchingLabel = document.querySelector(`label[for="${matchingInput.id}"]`);
    if (matchingLabel) {
        matchingLabel.classList.add('is-registered');
        matchingLabel.style.opacity = '1';
    }
    if (notice) {
        notice.textContent = kind === 'self' ? `Đã đổi → ${shift}` : `Đã đổi → ${shift}`;
        notice.title = `Đã đăng ký đổi ca hôm nay. Hệ thống đã chọn sẵn ${shift}.`;
        notice.hidden = false;
    }
}

function renderAdminProfileSelector(data) {
    const wrap = document.getElementById('adminTestProfileWrap');
    const select = document.getElementById('adminProfileSelect');
    if (!wrap || !select) return;

    if (!data?.is_admin) {
        wrap.style.display = 'none';
        return;
    }

    wrap.style.display = 'block';

    const profiles = Array.isArray(data.profiles) ? data.profiles : [];
    if (select.dataset.populated !== '1') {
        const options = ['<option value="">— Mặc định (cấu hình admin) —</option>']
            .concat(profiles.map((p) => `<option value="${escapeHtml(p.username)}">${escapeHtml(p.label)}</option>`));
        select.innerHTML = options.join('');
        select.dataset.populated = '1';

        select.addEventListener('change', () => {
            adminTestProfile = select.value || '';
            cachedUserData = null; // ép tải lại cấu hình theo hồ sơ mới
            updateShiftOptions();
        });
    }

    select.value = adminTestProfile || '';
}

function updateClock() {
    const now = new Date();
    const h = String(now.getHours()).padStart(2, '0');
    const m = String(now.getMinutes()).padStart(2, '0');
    const s = String(now.getSeconds()).padStart(2, '0');
    const clockEl = document.getElementById('clock');
    if (clockEl) {
        clockEl.textContent = `${h}:${m}:${s}`;
    }
}

document.addEventListener('visibilitychange', () => {
    if (!document.hidden && document.getElementById('checkinScreen')?.style.display !== 'none' && gpsPermissionGranted) {
        checkLocation();
    }
});

window.addEventListener('pageshow', () => {
    if (document.getElementById('checkinScreen')?.style.display !== 'none' && gpsPermissionGranted) {
        checkLocation();
    }
});
