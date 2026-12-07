(() => {
    'use strict';

    // ==================== وضعیت حافظه موقت (منبع اصلی فقط دیتابیس سرور است) ====================
    const appState = {
        user: null,
        settings: {
            company_name: 'سامانه مدیریت تولید و انبار خوراک دام',
            default_waste_percent: 2.0,
            system_locked: false,
            app_version: '1.1.0',
        },
        systemLockedForUser: false,
        supportPhone: '09383717694',
        csrfToken: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        todayJalali: '',
        products: [],
        allProducts: [],
        pendingBatches: [],
        selectedPendingId: null,
        recentBatches: [],
        reportBatches: [],
        reportSummary: null,
        reportPreset: 'today',
        selectedRecipe: {},
        usersList: [],
        stockLogs: [],
        auditLogs: [],
        cardexOk: true,
        mismatches: [],
        updateHistory: [],
        activeModalBatch: null,
        activeView: null,
    };

    // صف ترتیبی درخواست‌های نوشتن تا درخواست قدیمی روی جدید ننشیند
    let writeQueue = Promise.resolve();

    const ROLE_LABELS = {
        creator: 'سازنده و پشتیبان سامانه',
        admin: 'مدیر کل',
        planner: 'سفارش‌دهنده / جیره‌نویس',
        operator: 'اپراتور انبار و تولید',
    };

    const PERM_LABELS = {
        create_batch: 'ثبت فرمول',
        execute_batch: 'تایید تولید',
        manage_stock: 'ورود/کسر انبار',
        manage_products: 'مدیریت کالاها',
        view_reports: 'گزارشات',
        view_audit: 'کاردکس و لاگ',
        manage_settings: 'تنظیمات',
        manage_users: 'مدیریت کاربران',
        manage_updates: 'بروزرسانی ZIP',
    };

    const ROLE_DEFAULT_PERMS = {
        admin: {
            create_batch: true, execute_batch: true, manage_stock: true, manage_products: true,
            view_reports: true, view_audit: true, manage_settings: true, manage_users: true,
            manage_updates: true,
        },
        planner: {
            create_batch: true, execute_batch: false, manage_stock: false, manage_products: false,
            view_reports: true, view_audit: false, manage_settings: false, manage_users: false,
            manage_updates: false,
        },
        operator: {
            create_batch: false, execute_batch: true, manage_stock: true, manage_products: true,
            view_reports: true, view_audit: false, manage_settings: false, manage_users: false,
            manage_updates: false,
        },
    };

    const VIEW_TITLES = {
        planner: 'فرمولاسیون و سفارش تولید روزانه',
        operator: 'تایید اجرای تولید و موجودی لحظه‌ای',
        warehouse: 'مدیریت انبار و تعریف کالاها',
        reports: 'گزارشات تولید، فرمول‌ها و چاپ',
        audit: 'کاردکس انبار و لاگ فعالیت‌های سیستم',
        users: 'مدیریت کاربران و سطوح دسترسی',
        settings: 'تنظیمات پایه و درصد افت تولید',
        updates: 'بروزرسانی درون‌برنامه‌ای سامانه (ZIP)',
    };

    // ==================== ابزارهای کمکی امن ====================
    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function toPersianNum(val) {
        if (val === null || val === undefined) return '۰';
        return String(val).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
    }

    function formatKg(num) {
        const n = Number(num);
        if (isNaN(n)) return '۰';
        const rounded = Math.round(n * 100) / 100;
        const formatted = rounded.toLocaleString('en-US', { maximumFractionDigits: 2 });
        return toPersianNum(formatted);
    }

    function showToast(message, type = 'info') {
        const container = document.getElementById('toast-container');
        if (!container) return;
        const item = document.createElement('div');
        item.className = `toast-item ${type}`;
        const icon = type === 'success' ? 'ri-checkbox-circle-fill' : (type === 'error' ? 'ri-error-warning-fill' : 'ri-information-fill');
        item.innerHTML = `<i class="${icon}" style="font-size:22px;flex-shrink:0;"></i><span>${escapeHtml(message)}</span>`;
        container.appendChild(item);
        setTimeout(() => {
            item.remove();
        }, 5000);
    }

    function isCreator() {
        return Boolean(appState.user && appState.user.is_creator === true);
    }

    function hasPerm(permKey) {
        if (!appState.user) return false;
        if (isCreator() || appState.user.role === 'admin') return true;
        return Boolean(appState.user.permissions && appState.user.permissions[permKey]);
    }

    function canAccessView(view) {
        switch (view) {
            case 'planner':   return hasPerm('create_batch');
            case 'operator':  return hasPerm('execute_batch');
            case 'warehouse': return hasPerm('manage_stock') || hasPerm('manage_products');
            case 'reports':   return hasPerm('view_reports');
            case 'audit':     return hasPerm('view_audit');
            case 'users':     return hasPerm('manage_users');
            case 'settings':  return hasPerm('manage_settings');
            case 'updates':   return isCreator();
            default:          return false;
        }
    }

    function getLandingView() {
        if (!appState.user) return null;
        if (appState.user.role === 'planner' && canAccessView('planner')) return 'planner';
        if (appState.user.role === 'operator' && canAccessView('operator')) return 'operator';
        const order = ['planner', 'operator', 'warehouse', 'reports', 'audit', 'users', 'settings', 'updates'];
        return order.find(v => canAccessView(v)) || null;
    }

    // ==================== کنترل نمایش قفل سراسری سمت کلاینت بر اساس پاسخ سرور ====================
    function applySystemLockState(lockedForUser, supportPhone) {
        appState.systemLockedForUser = Boolean(lockedForUser);
        if (supportPhone) appState.supportPhone = supportPhone;

        const lockModal = document.getElementById('modal-system-locked');
        const phoneLink = document.getElementById('lock-support-phone-link');
        if (phoneLink) {
            phoneLink.textContent = appState.supportPhone;
            phoneLink.href = `tel:${appState.supportPhone}`;
        }

        if (appState.systemLockedForUser && !isCreator()) {
            if (lockModal) lockModal.classList.remove('hidden');
        } else {
            if (lockModal) lockModal.classList.add('hidden');
        }

        // کارت کنترل قفل منحصراً برای سازنده سامانه
        const creatorCard = document.getElementById('creator-system-lock-card');
        if (creatorCard) {
            if (isCreator()) {
                creatorCard.classList.remove('hidden');
                const isGlobalLocked = Boolean(appState.settings.system_locked);
                const badge = document.getElementById('creator-lock-status-badge');
                const btnLock = document.getElementById('btn-lock-customer-system');
                const btnUnlock = document.getElementById('btn-unlock-customer-system');

                if (isGlobalLocked) {
                    badge.textContent = 'وضعیت سامانه مشتری: قفل شده (متوقف)';
                    badge.className = 'badge-tag red';
                    btnLock.classList.add('hidden');
                    btnUnlock.classList.remove('hidden');
                } else {
                    badge.textContent = 'وضعیت سامانه مشتری: آزاد (فعال)';
                    badge.className = 'badge-tag green';
                    btnLock.classList.remove('hidden');
                    btnUnlock.classList.add('hidden');
                }
            } else {
                creatorCard.classList.add('hidden');
            }
        }
    }

    // ==================== ارتباط واقعی با سرور PHP + مدیریت خطا ====================
    async function apiRequest(url, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const isFormData = (typeof FormData !== 'undefined') && (options.body instanceof FormData);
        const headers = {
            'Accept': 'application/json',
        };
        if (method !== 'GET') {
            headers['X-CSRF-Token'] = appState.csrfToken;
            if (!isFormData) {
                headers['Content-Type'] = 'application/json';
            }
        }

        const exec = async () => {
            let res;
            try {
                res = await fetch(url, {
                    method,
                    headers,
                    credentials: 'same-origin',
                    body: options.body === undefined
                        ? undefined
                        : (isFormData ? options.body : JSON.stringify(options.body)),
                });
            } catch (networkErr) {
                throw new Error('ارتباط با سرور برقرار نشد. لطفاً اینترنت یا وضعیت سرور را بررسی کنید.');
            }

            let data;
            try {
                data = await res.json();
            } catch (parseErr) {
                throw new Error(`پاسخ نامعتبر از سرور دریافت شد (کد ${res.status}).`);
            }

            if (res.status === 423 || data.system_locked) {
                applySystemLockState(true, data.support_phone);
                throw new Error(data.message || 'سامانه شما قفل شده با پشتیبانی تماس بگیرید');
            }

            if (res.status === 401 && data.auth_required) {
                handleSessionExpired();
                throw new Error(data.message || 'نشست کاربری شما منقضی شده است.');
            }

            if (!res.ok || data.success === false) {
                throw new Error(data.message || `خطای سرور (کد ${res.status})`);
            }

            return data;
        };

        if (method !== 'GET') {
            const chained = writeQueue.then(exec, exec);
            writeQueue = chained.catch(() => {});
            return chained;
        }
        return exec();
    }

    function handleSessionExpired() {
        appState.user = null;
        document.getElementById('main-app-layout').classList.add('hidden');
        document.getElementById('login-screen').classList.remove('hidden');
    }

    // ==================== احراز هویت و ورود / خروج ====================
    async function bootstrapApp() {
        initThemeFromPreference();
        startLiveClock();
        bindEvents();

        try {
            const res = await fetch('api/auth.php?action=me', { credentials: 'same-origin' });
            const data = await res.json();
            if (data.csrf_token) {
                appState.csrfToken = data.csrf_token;
            }
            if (data.authenticated && data.user) {
                appState.user = data.user;
                if (data.settings) appState.settings = data.settings;
                if (data.today_jalali) appState.todayJalali = data.today_jalali;
                await enterAuthenticatedApp(Boolean(data.system_locked), data.support_phone);
            } else {
                document.getElementById('login-screen').classList.remove('hidden');
                document.getElementById('main-app-layout').classList.add('hidden');
            }
        } catch (err) {
            showToast('خطا در بررسی وضعیت سرور: ' + err.message, 'error');
        }
    }

    async function handleLoginSubmit(e) {
        e.preventDefault();
        const username = document.getElementById('login-username').value.trim();
        const password = document.getElementById('login-password').value;
        const errBox = document.getElementById('login-error-msg');
        const btn = document.getElementById('btn-login-submit');

        errBox.classList.add('hidden');
        if (!username || !password) {
            errBox.textContent = 'لطفاً نام کاربری و رمز عبور را کامل وارد کنید.';
            errBox.classList.remove('hidden');
            return;
        }

        btn.disabled = true;
        try {
            const data = await apiRequest('api/auth.php?action=login', {
                method: 'POST',
                body: { username, password },
            });
            appState.user = data.user;
            appState.settings = data.settings || appState.settings;
            appState.csrfToken = data.csrf_token || appState.csrfToken;
            appState.todayJalali = data.today_jalali || '';

            document.getElementById('login-username').value = '';
            document.getElementById('login-password').value = '';
            showToast(data.message, 'success');
            await enterAuthenticatedApp(Boolean(data.system_locked), data.support_phone);
        } catch (err) {
            errBox.textContent = err.message;
            errBox.classList.remove('hidden');
        } finally {
            btn.disabled = false;
        }
    }

    async function handleLogout() {
        try {
            await apiRequest('api/auth.php?action=logout', { method: 'POST', body: {} });
        } catch (err) {
            // خروج انجام می‌شود
        }
        window.location.reload();
    }

    async function enterAuthenticatedApp(lockedForUser = false, supportPhone = '09383717694') {
        document.getElementById('login-screen').classList.add('hidden');
        document.getElementById('main-app-layout').classList.remove('hidden');

        applyBranding();
        renderUserSidebarAndNav();
        applySystemLockState(lockedForUser, supportPhone);

        if (lockedForUser && !isCreator()) {
            return;
        }

        const landing = getLandingView();
        if (landing) {
            await switchView(landing);
        } else {
            showToast('هیچ بخشی برای این حساب کاربری فعال نشده است. با مدیر کل تماس بگیرید.', 'error');
        }
    }

    async function handleCreatorToggleLock(lockState) {
        if (!isCreator()) return;
        const btnLock = document.getElementById('btn-lock-customer-system');
        const btnUnlock = document.getElementById('btn-unlock-customer-system');
        if (btnLock) btnLock.disabled = true;
        if (btnUnlock) btnUnlock.disabled = true;

        try {
            const data = await apiRequest('api/settings.php?action=toggle_lock', {
                method: 'POST',
                body: { locked: Boolean(lockState) },
            });
            if (data.settings) {
                appState.settings = data.settings;
            }
            applySystemLockState(false, appState.supportPhone);
            showToast(data.message, lockState ? 'error' : 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            if (btnLock) btnLock.disabled = false;
            if (btnUnlock) btnUnlock.disabled = false;
        }
    }

    function applyBranding() {
        const name = appState.settings.company_name || 'سامانه مدیریت تولید و انبار خوراک دام';
        const ver  = appState.settings.app_version || '1.1.0';
        document.getElementById('page-title').textContent = name;
        document.getElementById('brand-name').textContent = name;
        document.getElementById('login-brand-name').textContent = name;
        const loginVerEl = document.getElementById('login-version-text');
        if (loginVerEl) loginVerEl.textContent = ver;
        const updVerEl = document.getElementById('update-current-version');
        if (updVerEl) updVerEl.textContent = `نسخه فعلی: ${ver}`;
        const wasteEl = document.getElementById('calc-waste-pct');
        if (wasteEl) wasteEl.textContent = toPersianNum(appState.settings.default_waste_percent);
    }

    function renderUserSidebarAndNav() {
        if (!appState.user) return;
        document.getElementById('current-user-name').textContent = appState.user.full_name;
        document.getElementById('current-user-role').textContent = ROLE_LABELS[appState.user.role] || appState.user.role;
        document.getElementById('sidebar-avatar').textContent = appState.user.full_name.charAt(0);

        document.querySelectorAll('#sidebar-nav .nav-item').forEach(btn => {
            const view = btn.getAttribute('data-view');
            btn.classList.toggle('hidden', !canAccessView(view));
        });

        const adjustCard = document.getElementById('card-stock-adjust');
        const createCard = document.getElementById('card-product-create');
        if (adjustCard) adjustCard.classList.toggle('hidden', !hasPerm('manage_stock'));
        if (createCard) createCard.classList.toggle('hidden', !hasPerm('manage_products'));
    }

    async function switchView(viewName) {
        if (!canAccessView(viewName)) {
            showToast('شما مجوز دسترسی به این بخش را ندارید.', 'error');
            return;
        }
        appState.activeView = viewName;

        document.querySelectorAll('.view-section').forEach(sec => sec.classList.remove('active'));
        const target = document.getElementById(`view-${viewName}`);
        if (target) target.classList.add('active');

        document.querySelectorAll('#sidebar-nav .nav-item').forEach(btn => {
            btn.classList.toggle('active', btn.getAttribute('data-view') === viewName);
        });

        document.getElementById('current-view-title').textContent = VIEW_TITLES[viewName] || 'داشبورد';
        document.getElementById('sidebar').classList.remove('open');

        await loadDataForView(viewName);
    }

    async function loadDataForView(viewName) {
        try {
            if (viewName === 'planner') {
                await Promise.all([loadActiveProducts(), loadRecentBatches(), loadPendingCountBadge()]);
                renderPlannerView();
            } else if (viewName === 'operator') {
                await Promise.all([loadActiveProducts(), loadPendingBatches()]);
                renderOperatorView();
            } else if (viewName === 'warehouse') {
                await Promise.all([loadAllProducts(), loadPendingCountBadge()]);
                renderWarehouseView();
            } else if (viewName === 'reports') {
                await loadReports();
            } else if (viewName === 'audit') {
                await Promise.all([loadAllProducts(), loadAuditLogs()]);
                renderAuditView();
            } else if (viewName === 'users') {
                await loadUsers();
                renderUsersView();
            } else if (viewName === 'settings') {
                await loadSettings();
                renderSettingsView();
            } else if (viewName === 'updates') {
                await loadUpdateHistory();
                renderUpdatesView();
            }
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    // ==================== بارگذاری داده‌ها از API ====================
    async function loadActiveProducts() {
        const data = await apiRequest('api/products.php?action=list');
        appState.products = data.products || [];
    }

    async function loadAllProducts() {
        const data = await apiRequest('api/products.php?action=list&all=1');
        appState.allProducts = data.products || [];
        appState.products = appState.allProducts.filter(p => p.is_active);
    }

    async function loadPendingBatches() {
        const data = await apiRequest('api/batches.php?action=list&status=pending');
        appState.pendingBatches = data.batches || [];
        updatePendingBadge(appState.pendingBatches.length);
        if (appState.pendingBatches.length > 0) {
            const exists = appState.pendingBatches.some(b => b.id === appState.selectedPendingId);
            if (!exists) appState.selectedPendingId = appState.pendingBatches[0].id;
        } else {
            appState.selectedPendingId = null;
        }
    }

    async function loadPendingCountBadge() {
        if (!hasPerm('execute_batch')) return;
        try {
            const data = await apiRequest('api/batches.php?action=list&status=pending');
            updatePendingBadge((data.batches || []).length);
        } catch (e) {}
    }

    function updatePendingBadge(count) {
        const badge = document.getElementById('nav-pending-badge');
        if (!badge) return;
        if (count > 0) {
            badge.textContent = toPersianNum(count);
            badge.classList.remove('hidden');
        } else {
            badge.classList.add('hidden');
        }
    }

    async function loadRecentBatches() {
        const data = await apiRequest('api/batches.php?action=list&preset=7days');
        appState.recentBatches = data.batches || [];
    }

    async function loadReports() {
        const status = document.getElementById('rep-status-filter')?.value || 'all';
        const dateFrom = document.getElementById('rep-date-from')?.value.trim() || '';
        const dateTo = document.getElementById('rep-date-to')?.value.trim() || '';

        const params = new URLSearchParams({ action: 'list', status });
        if (dateFrom || dateTo) {
            if (dateFrom) params.set('date_from', dateFrom);
            if (dateTo) params.set('date_to', dateTo);
        } else if (appState.reportPreset && appState.reportPreset !== 'all') {
            params.set('preset', appState.reportPreset);
        }

        const data = await apiRequest(`api/batches.php?${params.toString()}`);
        appState.reportBatches = data.batches || [];
        appState.reportSummary = data.summary || null;
        renderReportsView();
    }

    async function loadAuditLogs() {
        const productId = document.getElementById('audit-product-filter')?.value || '0';
        const type = document.getElementById('audit-type-filter')?.value || 'all';
        const dateFrom = document.getElementById('audit-date-from')?.value.trim() || '';
        const dateTo = document.getElementById('audit-date-to')?.value.trim() || '';

        const params = new URLSearchParams({ product_id: productId, type });
        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);

        const data = await apiRequest(`api/logs.php?${params.toString()}`);
        appState.stockLogs = data.stock_logs || [];
        appState.auditLogs = data.audit_logs || [];
        appState.cardexOk = Boolean(data.cardex_ok);
        appState.mismatches = data.mismatches || [];
    }

    async function loadUsers() {
        const data = await apiRequest('api/users.php?action=list');
        appState.usersList = data.users || [];
    }

    async function loadSettings() {
        const data = await apiRequest('api/settings.php');
        if (data.settings) {
            appState.settings = data.settings;
            applyBranding();
        }
    }

    async function loadUpdateHistory() {
        const data = await apiRequest('api/update.php?action=history');
        appState.updateHistory = data.history || [];
        if (data.app_version) {
            appState.settings.app_version = data.app_version;
            applyBranding();
        }
        const zipBadge = document.getElementById('update-zip-status');
        if (zipBadge) {
            if (data.zip_extension_ready) {
                zipBadge.textContent = 'ZipArchive فعال روی سرور';
                zipBadge.className = 'badge-tag green';
            } else {
                zipBadge.textContent = 'ZipArchive غیرفعال روی PHP';
                zipBadge.className = 'badge-tag red';
            }
        }
    }

    // ==================== ۱. رندر و منطق زنده سفارش‌دهنده (۳ باکس) ====================
    function renderPlannerView() {
        const prodListEl = document.getElementById('planner-products-list');
        const stockListEl = document.getElementById('planner-stock-list');

        if (appState.products.length === 0) {
            prodListEl.innerHTML = '<div class="empty-hint">هیچ محصول فعالی در انبار تعریف نشده است.</div>';
            stockListEl.innerHTML = '<div class="empty-hint">انبار خالی است.</div>';
        } else {
            prodListEl.innerHTML = appState.products.map(p => {
                const isSelected = Object.prototype.hasOwnProperty.call(appState.selectedRecipe, p.id);
                return `
                    <label class="selectable-item ${isSelected ? 'selected' : ''}" data-toggle-prod="${p.id}">
                        <input type="checkbox" ${isSelected ? 'checked' : ''} data-prod-checkbox="${p.id}">
                        <span class="item-title">${escapeHtml(p.name)}</span>
                        <span class="item-unit">${escapeHtml(p.unit)}</span>
                    </label>
                `;
            }).join('');

            stockListEl.innerHTML = appState.products.map(p => {
                const isSelected = Object.prototype.hasOwnProperty.call(appState.selectedRecipe, p.id);
                return `
                    <div class="stock-row-card ${p.is_low ? 'low-stock' : ''} ${isSelected ? 'highlight-selected' : ''}">
                        <div>
                            <div class="stock-row-name">${escapeHtml(p.name)}</div>
                            <div class="stock-row-meta">
                                ${p.is_low
                                    ? `<span class="badge-tag red">کمبود / زیر حد هشدار (${formatKg(p.min_stock)})</span>`
                                    : `حد هشدار: ${formatKg(p.min_stock)} ${escapeHtml(p.unit)}`}
                            </div>
                        </div>
                        <div class="stock-row-val ${p.is_low ? 'text-red' : 'text-blue'}">
                            ${formatKg(p.current_stock)} <small style="font-size:13px;">${escapeHtml(p.unit)}</small>
                        </div>
                    </div>
                `;
            }).join('');
        }

        renderPlannerRecipeBox();
        renderPlannerRecentBatches();
    }

    function renderPlannerRecipeBox() {
        const container = document.getElementById('planner-recipe-items');
        const selectedIds = Object.keys(appState.selectedRecipe).map(Number);
        const validIds = selectedIds.filter(id => appState.products.some(p => p.id === id));

        if (validIds.length === 0) {
            container.innerHTML = '<div class="empty-hint">از باکس ۱ روی اقلام مورد نیاز امروز تیک بزنید تا اینجا ظاهر شوند.</div>';
            updatePlannerCalculations();
            return;
        }

        container.innerHTML = validIds.map(pid => {
            const p = appState.products.find(x => x.id === pid);
            const val = appState.selectedRecipe[pid] ?? '';
            return `
                <div class="recipe-item-box" id="recipe-box-${pid}">
                    <div class="recipe-item-top">
                        <strong>${escapeHtml(p.name)}</strong>
                        <button type="button" class="btn-soft" style="min-height:36px;padding:4px 12px;color:var(--accent-red);" data-remove-recipe="${pid}">
                            <i class="ri-close-line"></i> حذف
                        </button>
                    </div>
                    <div class="weight-input-wrap">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            class="clean-input recipe-weight-input"
                            data-weight-prod="${pid}"
                            value="${escapeHtml(val)}"
                            placeholder="وزن را وارد کنید"
                        >
                        <span class="weight-unit-tag">${escapeHtml(p.unit)}</span>
                    </div>
                    <div class="recipe-stock-feedback hidden" id="recipe-fb-${pid}"></div>
                </div>
            `;
        }).join('');

        updatePlannerCalculations();
    }

    function updatePlannerCalculations() {
        const wastePct = Number(appState.settings.default_waste_percent) || 0;
        document.getElementById('calc-waste-pct').textContent = toPersianNum(wastePct);

        const selectedIds = Object.keys(appState.selectedRecipe).map(Number)
            .filter(id => appState.products.some(p => p.id === id));

        let totalInput = 0;
        let allPositive = selectedIds.length > 0;
        const shortages = [];
        const remainingLines = [];

        selectedIds.forEach(pid => {
            const p = appState.products.find(x => x.id === pid);
            const rawVal = appState.selectedRecipe[pid];
            const qty = parseFloat(rawVal);
            const boxEl = document.getElementById(`recipe-box-${pid}`);
            const fbEl = document.getElementById(`recipe-fb-${pid}`);

            if (!rawVal || isNaN(qty) || qty <= 0) {
                allPositive = false;
                if (boxEl) boxEl.classList.remove('has-shortage', 'is-ok');
                if (fbEl) fbEl.classList.add('hidden');
                return;
            }

            totalInput += qty;
            const remaining = Math.round((p.current_stock - qty) * 100) / 100;

            if (remaining < 0) {
                const shortage = Math.abs(remaining);
                shortages.push(`«${p.name}»: ${formatKg(shortage)} ${p.unit} کسری دارد! (موجودی فعلی: ${formatKg(p.current_stock)})`);
                if (boxEl) {
                    boxEl.classList.add('has-shortage');
                    boxEl.classList.remove('is-ok');
                }
                if (fbEl) {
                    fbEl.className = 'recipe-stock-feedback err';
                    fbEl.textContent = `⚠️ کمبود موجودی! ${formatKg(shortage)} ${p.unit} کسری دارد (موجودی انبار: ${formatKg(p.current_stock)})`;
                }
            } else {
                remainingLines.push(`«${p.name}»: باقی‌مانده پس از تولید ${formatKg(remaining)} ${p.unit}`);
                if (boxEl) {
                    boxEl.classList.add('is-ok');
                    boxEl.classList.remove('has-shortage');
                }
                if (fbEl) {
                    fbEl.className = 'recipe-stock-feedback ok';
                    fbEl.textContent = `✓ موجودی کافی است — باقی‌مانده در انبار: ${formatKg(remaining)} ${p.unit}`;
                }
            }
        });

        totalInput = Math.round(totalInput * 100) / 100;
        const wasteKg = Math.round((totalInput * (wastePct / 100)) * 100) / 100;
        const netOutput = Math.round((totalInput - wasteKg) * 100) / 100;

        document.getElementById('calc-total-input').textContent = `${formatKg(totalInput)} کیلوگرم`;
        document.getElementById('calc-waste-kg').textContent = `${formatKg(wasteKg)} کیلوگرم`;
        document.getElementById('calc-net-output').textContent = `${formatKg(netOutput)} کیلوگرم`;

        const valBox = document.getElementById('planner-validation-box');
        const submitBtn = document.getElementById('btn-submit-batch');

        if (selectedIds.length === 0) {
            valBox.classList.add('hidden');
            submitBtn.disabled = true;
            return;
        }

        if (shortages.length > 0) {
            valBox.className = 'validation-summary-box err';
            valBox.innerHTML = `<div>❌ امکان ثبت نیست! کسری موجودی انبار:</div>` +
                shortages.map(s => `<div>• ${escapeHtml(s)}</div>`).join('');
            submitBtn.disabled = true;
        } else if (!allPositive) {
            valBox.className = 'validation-summary-box err';
            valBox.textContent = 'لطفاً وزن تمام اقلام انتخاب‌شده را (عددی بزرگ‌تر از صفر) وارد کنید.';
            submitBtn.disabled = true;
        } else {
            valBox.className = 'validation-summary-box ok';
            valBox.innerHTML = `<div>✅ موجودی تمام اقلام برای تولید کافی است و آماده ثبت می‌باشد:</div>` +
                remainingLines.map(l => `<div>• ${escapeHtml(l)}</div>`).join('');
            submitBtn.disabled = false;
        }
    }

    function renderPlannerRecentBatches() {
        const tbody = document.getElementById('planner-recent-batches-tbody');
        if (!tbody) return;
        if (appState.recentBatches.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="empty-hint">در ۷ روز اخیر فرمولی ثبت نشده است.</td></tr>';
            return;
        }
        tbody.innerHTML = appState.recentBatches.slice(0, 15).map(b => `
            <tr>
                <td><strong>${escapeHtml(b.batch_code)}</strong></td>
                <td>${escapeHtml(b.title)}</td>
                <td>${toPersianNum(b.created_jalali)}</td>
                <td><strong>${formatKg(b.total_input_kg)} ک‌گ</strong></td>
                <td class="text-green"><strong>${formatKg(b.net_output_kg)} ک‌گ</strong></td>
                <td>${renderBatchStatusBadge(b.status)}</td>
                <td>
                    <button type="button" class="btn-soft" data-view-batch="${b.id}" data-batch-source="recent">
                        <i class="ri-eye-line"></i> جزئیات / چاپ
                    </button>
                </td>
            </tr>
        `).join('');
    }

    async function handleSubmitBatch() {
        const items = Object.keys(appState.selectedRecipe).map(pid => ({
            product_id: Number(pid),
            quantity_kg: parseFloat(appState.selectedRecipe[pid]),
        })).filter(it => it.product_id > 0 && it.quantity_kg > 0);

        if (items.length === 0) {
            showToast('حداقل یک قلم با وزن معتبر وارد کنید.', 'error');
            return;
        }

        const title = document.getElementById('planner-batch-title').value.trim();
        const notes = document.getElementById('planner-batch-notes').value.trim();
        const btn = document.getElementById('btn-submit-batch');
        btn.disabled = true;

        try {
            const data = await apiRequest('api/batches.php?action=create', {
                method: 'POST',
                body: { title, notes, items },
            });
            showToast(data.message, 'success');
            appState.selectedRecipe = {};
            document.getElementById('planner-batch-title').value = '';
            document.getElementById('planner-batch-notes').value = '';
            await Promise.all([loadActiveProducts(), loadRecentBatches(), loadPendingCountBadge()]);
            renderPlannerView();
        } catch (err) {
            showToast(err.message, 'error');
            updatePlannerCalculations();
        }
    }

    // ==================== ۲. رندر و منطق اپراتور تولید (۳ باکس + تایید اجرا) ====================
    function renderOperatorView() {
        const prodEl = document.getElementById('operator-products-list');
        const stockEl = document.getElementById('operator-stock-list');
        const tabsEl = document.getElementById('operator-pending-tabs');
        const detailEl = document.getElementById('operator-selected-batch-box');

        if (appState.products.length === 0) {
            prodEl.innerHTML = '<div class="empty-hint">محصولی تعریف نشده است.</div>';
            stockEl.innerHTML = '<div class="empty-hint">انبار خالی است.</div>';
        } else {
            prodEl.innerHTML = appState.products.map((p, idx) => `
                <div class="stock-row-card">
                    <span class="stock-row-name">${toPersianNum(idx + 1)}. ${escapeHtml(p.name)}</span>
                    <span class="badge-tag blue">${escapeHtml(p.unit)}</span>
                </div>
            `).join('');

            stockEl.innerHTML = appState.products.map(p => `
                <div class="stock-row-card ${p.is_low ? 'low-stock' : ''}">
                    <div>
                        <div class="stock-row-name">${escapeHtml(p.name)}</div>
                        ${p.is_low ? `<div class="stock-row-meta"><span class="badge-tag red">زیر حد هشدار (${formatKg(p.min_stock)})</span></div>` : ''}
                    </div>
                    <div class="stock-row-val ${p.is_low ? 'text-red' : 'text-blue'}">
                        ${formatKg(p.current_stock)} <small style="font-size:13px;">${escapeHtml(p.unit)}</small>
                    </div>
                </div>
            `).join('');
        }

        if (appState.pendingBatches.length === 0) {
            tabsEl.innerHTML = '';
            detailEl.innerHTML = '<div class="empty-hint">در حال حاضر هیچ فرمولِ «در انتظار اجرا» ثبت نشده است.</div>';
            return;
        }

        tabsEl.innerHTML = appState.pendingBatches.map(b => `
            <button type="button" class="pending-tab-btn ${b.id === appState.selectedPendingId ? 'active' : ''}" data-select-pending="${b.id}">
                ${escapeHtml(b.title)} (${toPersianNum(b.batch_date_jalali)})
            </button>
        `).join('');

        const activeBatch = appState.pendingBatches.find(b => b.id === appState.selectedPendingId) || appState.pendingBatches[0];
        let hasAnyShortage = false;

        const itemsHtml = (activeBatch.items || []).map(it => {
            const shortage = it.quantity_kg > it.live_stock;
            if (shortage) hasAnyShortage = true;
            const remain = Math.round((it.live_stock - it.quantity_kg) * 100) / 100;
            return `
                <div class="recipe-item-box ${shortage ? 'has-shortage' : 'is-ok'}" style="margin-bottom:10px;">
                    <div class="recipe-item-top" style="margin-bottom:4px;">
                        <strong>${escapeHtml(it.product_name)}</strong>
                        <strong class="text-blue" style="font-size:20px;">${formatKg(it.quantity_kg)} ${escapeHtml(it.unit)}</strong>
                    </div>
                    <div class="recipe-stock-feedback ${shortage ? 'err' : 'ok'}" style="margin-top:4px;">
                        ${shortage
                            ? `⚠️ کمبود موجودی! موجودی فعلی: ${formatKg(it.live_stock)} — کسری: ${formatKg(Math.abs(remain))} ${escapeHtml(it.unit)}`
                            : `✓ موجودی فعلی: ${formatKg(it.live_stock)} ← پس از کسر: ${formatKg(remain)} ${escapeHtml(it.unit)}`}
                    </div>
                </div>
            `;
        }).join('');

        detailEl.innerHTML = `
            <div style="margin-bottom:14px;padding:12px 14px;border-radius:12px;background:var(--bg-main);border:1.5px solid var(--border-soft);">
                <div style="font-size:18px;font-weight:900;">${escapeHtml(activeBatch.title)}</div>
                <div style="font-size:14px;color:var(--text-secondary);margin-top:4px;">
                    کد: <strong>${escapeHtml(activeBatch.batch_code)}</strong> | ثبت‌کننده: <strong>${escapeHtml(activeBatch.created_by_name || '---')}</strong> | زمان: ${toPersianNum(activeBatch.created_jalali)}
                </div>
                ${activeBatch.notes ? `<div style="margin-top:6px;font-size:14.5px;"><strong>توضیح:</strong> ${escapeHtml(activeBatch.notes)}</div>` : ''}
            </div>

            ${itemsHtml}

            <div class="live-calc-panel">
                <div class="calc-row"><span>جمع کل مواد ورودی:</span><strong>${formatKg(activeBatch.total_input_kg)} کیلوگرم</strong></div>
                <div class="calc-row"><span>افت تولید (${toPersianNum(activeBatch.waste_percent)}٪):</span><strong class="text-orange">${formatKg(activeBatch.waste_kg)} کیلوگرم</strong></div>
                <div class="calc-row highlight-row"><span>وزن خالص خروجی نهایی:</span><strong class="text-green">${formatKg(activeBatch.net_output_kg)} کیلوگرم</strong></div>
            </div>

            ${hasAnyShortage ? '<div class="alert-box red" style="margin-bottom:14px;">⚠️ به دلیل کمبود موجودی یک یا چند کالا، فعلاً امکان تایید اجرا نیست. ابتدا موجودی انبار را شارژ کنید.</div>' : ''}

            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn-action green btn-xl" style="flex:1;" id="btn-execute-active-batch" data-exec-batch="${activeBatch.id}" ${hasAnyShortage ? 'disabled' : ''}>
                    <i class="ri-checkbox-circle-fill"></i> تایید اجرای تولید و کسر قطعی از انبار
                </button>
                <button type="button" class="btn-action red" data-cancel-batch="${activeBatch.id}">
                    <i class="ri-close-circle-line"></i> لغو
                </button>
            </div>
        `;
    }

    async function handleExecuteBatch(batchId) {
        const batch = appState.pendingBatches.find(b => b.id === batchId);
        if (!batch) return;
        const ok = confirm(`آیا از تایید اجرای «${batch.title}» و کسر قطعی ${formatKg(batch.total_input_kg)} کیلوگرم مواد اولیه از موجودی انبار اطمینان دارید؟`);
        if (!ok) return;

        const btn = document.getElementById('btn-execute-active-batch');
        if (btn) btn.disabled = true;

        try {
            const data = await apiRequest('api/batches.php?action=execute', {
                method: 'POST',
                body: { batch_id: batchId },
            });
            showToast(data.message, 'success');
            await Promise.all([loadActiveProducts(), loadPendingBatches()]);
            renderOperatorView();
        } catch (err) {
            showToast(err.message, 'error');
            if (btn) btn.disabled = false;
        }
    }

    async function handleCancelBatch(batchId) {
        if (!confirm('آیا از لغو این فرمول اطمینان دارید؟ هیچ موجودی‌ای از انبار کسر نخواهد شد.')) return;
        try {
            const data = await apiRequest('api/batches.php?action=cancel', {
                method: 'POST',
                body: { batch_id: batchId },
            });
            showToast(data.message, 'success');
            await loadPendingBatches();
            renderOperatorView();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    // ==================== ۳. رندر و منطق انبار و کالاها ====================
    function renderWarehouseView() {
        const sel = document.getElementById('adjust-product-id');
        if (sel) {
            sel.innerHTML = appState.allProducts.map(p =>
                `<option value="${p.id}">${escapeHtml(p.name)} (موجودی: ${formatKg(p.current_stock)} ${escapeHtml(p.unit)})</option>`
            ).join('');
        }

        const tbody = document.getElementById('warehouse-products-tbody');
        if (!tbody) return;
        if (appState.allProducts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="empty-hint">کالایی در انبار تعریف نشده است.</td></tr>';
            return;
        }

        tbody.innerHTML = appState.allProducts.map((p, idx) => `
            <tr>
                <td>${toPersianNum(idx + 1)}</td>
                <td><strong>${escapeHtml(p.name)}</strong> ${!p.is_active ? '<span class="badge-tag orange">غیرفعال</span>' : ''}</td>
                <td><strong style="font-size:18px;" class="${p.is_low ? 'text-red' : 'text-blue'}">${formatKg(p.current_stock)} ${escapeHtml(p.unit)}</strong></td>
                <td>${formatKg(p.min_stock)} ${escapeHtml(p.unit)}</td>
                <td>
                    ${p.is_low
                        ? '<span class="badge-tag red">⚠️ کمبود موجودی</span>'
                        : '<span class="badge-tag green">✓ موجودی مناسب</span>'}
                </td>
                <td>${toPersianNum(p.updated_jalali)}</td>
                <td>
                    ${hasPerm('manage_products')
                        ? `<button type="button" class="btn-soft" data-edit-prod="${p.id}"><i class="ri-edit-line"></i> ویرایش</button>`
                        : '---'}
                </td>
            </tr>
        `).join('');
    }

    async function handleStockAdjustSubmit(e) {
        e.preventDefault();
        const product_id = Number(document.getElementById('adjust-product-id').value);
        const direction = document.getElementById('adjust-direction').value;
        const amount = parseFloat(document.getElementById('adjust-amount').value);
        const note = document.getElementById('adjust-note').value.trim();
        const btn = document.getElementById('btn-adjust-submit');

        btn.disabled = true;
        try {
            const data = await apiRequest('api/products.php?action=adjust_stock', {
                method: 'POST',
                body: { product_id, direction, amount, note },
            });
            showToast(data.message, 'success');
            document.getElementById('adjust-amount').value = '';
            document.getElementById('adjust-note').value = '';
            await loadAllProducts();
            renderWarehouseView();
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    async function handleProductCreateSubmit(e) {
        e.preventDefault();
        const name = document.getElementById('prod-name').value.trim();
        const unit = document.getElementById('prod-unit').value.trim() || 'کیلوگرم';
        const initial_stock = parseFloat(document.getElementById('prod-initial-stock').value) || 0;
        const min_stock = parseFloat(document.getElementById('prod-min-stock').value) || 0;
        const btn = document.getElementById('btn-create-product');

        btn.disabled = true;
        try {
            const data = await apiRequest('api/products.php?action=create', {
                method: 'POST',
                body: { name, unit, initial_stock, min_stock },
            });
            showToast(data.message, 'success');
            document.getElementById('prod-name').value = '';
            document.getElementById('prod-initial-stock').value = '0';
            await loadAllProducts();
            renderWarehouseView();
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    function openEditProductModal(pid) {
        const p = appState.allProducts.find(x => x.id === pid);
        if (!p) return;
        document.getElementById('edit-prod-id').value = p.id;
        document.getElementById('edit-prod-name').value = p.name;
        document.getElementById('edit-prod-unit').value = p.unit;
        document.getElementById('edit-prod-min').value = p.min_stock;
        document.getElementById('edit-prod-active').checked = p.is_active;
        document.getElementById('modal-edit-product').classList.remove('hidden');
    }

    async function handleProductEditSubmit(e) {
        e.preventDefault();
        const id = Number(document.getElementById('edit-prod-id').value);
        const name = document.getElementById('edit-prod-name').value.trim();
        const unit = document.getElementById('edit-prod-unit').value.trim() || 'کیلوگرم';
        const min_stock = parseFloat(document.getElementById('edit-prod-min').value) || 0;
        const is_active = document.getElementById('edit-prod-active').checked;

        try {
            const data = await apiRequest('api/products.php?action=update', {
                method: 'POST',
                body: { id, name, unit, min_stock, is_active },
            });
            showToast(data.message, 'success');
            closeAllModals();
            await loadAllProducts();
            renderWarehouseView();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    // ==================== ۴. رندر گزارشات و چاپ ====================
    function renderBatchStatusBadge(status) {
        if (status === 'executed') return '<span class="badge-tag green">✓ اجرا شده</span>';
        if (status === 'cancelled') return '<span class="badge-tag red">✗ لغو شده</span>';
        return '<span class="badge-tag orange">⏳ در انتظار اجرا</span>';
    }

    function renderReportsView() {
        const sum = appState.reportSummary || { executed_count: 0, executed_input: 0, executed_waste: 0, executed_net_out: 0 };
        document.getElementById('rep-executed-count').textContent = toPersianNum(sum.executed_count);
        document.getElementById('rep-total-input').textContent = `${formatKg(sum.executed_input)} ک‌گ`;
        document.getElementById('rep-total-waste').textContent = `${formatKg(sum.executed_waste)} ک‌گ`;
        document.getElementById('rep-total-output').textContent = `${formatKg(sum.executed_net_out)} ک‌گ`;

        const tbody = document.getElementById('reports-batches-tbody');
        if (appState.reportBatches.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="empty-hint">در این بازه زمانی گزارشی یافت نشد.</td></tr>';
            return;
        }

        tbody.innerHTML = appState.reportBatches.map(b => `
            <tr>
                <td><strong>${escapeHtml(b.batch_code)}</strong></td>
                <td>${escapeHtml(b.title)}</td>
                <td>${toPersianNum(b.batch_date_jalali)}</td>
                <td>${escapeHtml(b.created_by_name || '---')}</td>
                <td><strong>${formatKg(b.total_input_kg)} ک‌گ</strong></td>
                <td class="text-orange">${formatKg(b.waste_kg)} (${toPersianNum(b.waste_percent)}٪)</td>
                <td class="text-green"><strong>${formatKg(b.net_output_kg)} ک‌گ</strong></td>
                <td>${renderBatchStatusBadge(b.status)}</td>
                <td>
                    <button type="button" class="btn-soft" data-view-batch="${b.id}" data-batch-source="reports">
                        <i class="ri-printer-line"></i> مشاهده / چاپ
                    </button>
                </td>
            </tr>
        `).join('');
    }

    function openBatchDetailModal(batchId, source) {
        const list = source === 'recent' ? appState.recentBatches : appState.reportBatches;
        const b = list.find(x => x.id === batchId) || appState.pendingBatches.find(x => x.id === batchId);
        if (!b) return;
        appState.activeModalBatch = b;

        document.getElementById('modal-batch-title').textContent = `${b.title} (${b.batch_code})`;
        document.getElementById('modal-batch-body').innerHTML = buildSingleBatchHTML(b);
        document.getElementById('modal-batch-detail').classList.remove('hidden');
    }

    function buildSingleBatchHTML(b) {
        const statusText = b.status === 'executed' ? 'اجرا شده (کسر از انبار انجام شد)'
            : (b.status === 'cancelled' ? 'لغو شده' : 'در انتظار اجرا');

        return `
            <div class="print-meta-grid" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:10px;margin-bottom:16px;">
                <div class="print-meta-box" style="background:var(--bg-main);padding:12px;border-radius:10px;border:1px solid var(--border-soft);">
                    <small style="display:block;color:var(--text-muted);">کد و تاریخ فرمول</small>
                    <strong>${escapeHtml(b.batch_code)} — ${toPersianNum(b.batch_date_jalali)}</strong>
                </div>
                <div class="print-meta-box" style="background:var(--bg-main);padding:12px;border-radius:10px;border:1px solid var(--border-soft);">
                    <small style="display:block;color:var(--text-muted);">وضعیت</small>
                    <strong>${escapeHtml(statusText)}</strong>
                </div>
                <div class="print-meta-box" style="background:var(--bg-main);padding:12px;border-radius:10px;border:1px solid var(--border-soft);">
                    <small style="display:block;color:var(--text-muted);">ثبت‌کننده / اجراکننده</small>
                    <strong>${escapeHtml(b.created_by_name || '---')} / ${escapeHtml(b.executed_by_name || '---')}</strong>
                </div>
            </div>

            <div class="table-responsive" style="margin-bottom:16px;">
                <table class="clean-table print-table">
                    <thead>
                        <tr>
                            <th>ردیف</th>
                            <th>نام ماده اولیه</th>
                            <th>وزن مصرفی</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${(b.items || []).map((it, idx) => `
                            <tr>
                                <td>${toPersianNum(idx + 1)}</td>
                                <td><strong>${escapeHtml(it.product_name)}</strong></td>
                                <td><strong>${formatKg(it.quantity_kg)} ${escapeHtml(it.unit)}</strong></td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>

            <div class="live-calc-panel">
                <div class="calc-row"><span>جمع کل مواد ورودی:</span><strong>${formatKg(b.total_input_kg)} کیلوگرم</strong></div>
                <div class="calc-row"><span>افت تولید (${toPersianNum(b.waste_percent)}٪):</span><strong>${formatKg(b.waste_kg)} کیلوگرم</strong></div>
                <div class="calc-row highlight-row"><span>وزن خالص خروجی نهایی:</span><strong>${formatKg(b.net_output_kg)} کیلوگرم</strong></div>
            </div>
            ${b.notes ? `<p style="margin-top:10px;"><strong>توضیحات:</strong> ${escapeHtml(b.notes)}</p>` : ''}
        `;
    }

    function printReportHtml(reportTitle, bodyHtml) {
        const mount = document.getElementById('print-mount-node');
        mount.innerHTML = `
            <div class="print-header">
                <div>
                    <h2 style="font-size:18px;font-weight:900;">${escapeHtml(appState.settings.company_name)}</h2>
                    <div style="font-size:14px;font-weight:700;margin-top:4px;">${escapeHtml(reportTitle)}</div>
                </div>
                <div style="text-align:left;font-size:12px;">
                    <div>تاریخ چاپ: ${toPersianNum(appState.todayJalali || document.getElementById('header-live-date').textContent)}</div>
                    <div>کاربر: ${escapeHtml(appState.user?.full_name || '')}</div>
                </div>
            </div>
            ${bodyHtml}
        `;

        document.body.classList.add('is-printing-report');
        const cleanup = () => {
            document.body.classList.remove('is-printing-report');
            window.removeEventListener('afterprint', cleanup);
        };
        window.addEventListener('afterprint', cleanup);
        setTimeout(() => {
            window.print();
            setTimeout(cleanup, 1500);
        }, 100);
    }

    // ==================== ۵. رندر کاردکس و لاگ فعالیت‌ها ====================
    function renderAuditView() {
        const prodSel = document.getElementById('audit-product-filter');
        if (prodSel && prodSel.options.length <= 1) {
            prodSel.innerHTML = '<option value="0">همه کالاها</option>' +
                appState.allProducts.map(p => `<option value="${p.id}">${escapeHtml(p.name)}</option>`).join('');
        }

        const banner = document.getElementById('cardex-health-banner');
        if (appState.cardexOk) {
            banner.className = 'alert-box green';
            banner.innerHTML = '<i class="ri-shield-check-fill"></i><span>تطابق کاردکس انبار ۱۰۰٪ تایید شد — موجودی تمامی کالاها دقیقاً با مجموع تراکنش‌های ورودی و خروجی برابر است.</span>';
        } else {
            const listStr = appState.mismatches.map(m => `${m.name} (اختلاف: ${formatKg(m.diff)})`).join(' ، ');
            banner.className = 'alert-box red';
            banner.innerHTML = `<i class="ri-error-warning-fill"></i><span>هشدار مغایرت کاردکس در کالاهای: ${escapeHtml(listStr)}</span>`;
        }

        const typeLabels = {
            opening: '<span class="badge-tag blue">موجودی اولیه</span>',
            in: '<span class="badge-tag green">ورود بار (+)</span>',
            out_production: '<span class="badge-tag orange">مصرف تولید (-)</span>',
            out_manual: '<span class="badge-tag red">کسر دستی (-)</span>',
        };

        const slTbody = document.getElementById('stock-logs-tbody');
        if (appState.stockLogs.length === 0) {
            slTbody.innerHTML = '<tr><td colspan="8" class="empty-hint">تراکنشی یافت نشد.</td></tr>';
        } else {
            slTbody.innerHTML = appState.stockLogs.map(r => {
                const isPos = r.change_amount >= 0;
                return `
                    <tr>
                        <td>${toPersianNum(r.created_jalali)}</td>
                        <td><strong>${escapeHtml(r.product_name)}</strong></td>
                        <td>${typeLabels[r.change_type] || escapeHtml(r.change_type)}</td>
                        <td>${formatKg(r.balance_before)}</td>
                        <td class="${isPos ? 'text-green' : 'text-red'}"><strong dir="ltr">${isPos ? '+' : ''}${formatKg(r.change_amount)}</strong></td>
                        <td><strong>${formatKg(r.balance_after)}</strong></td>
                        <td>${escapeHtml(r.user_name)}</td>
                        <td>${escapeHtml(r.note || '---')}</td>
                    </tr>
                `;
            }).join('');
        }

        const alTbody = document.getElementById('audit-logs-tbody');
        if (appState.auditLogs.length === 0) {
            alTbody.innerHTML = '<tr><td colspan="4" class="empty-hint">رویدادی ثبت نشده است.</td></tr>';
        } else {
            alTbody.innerHTML = appState.auditLogs.map(a => `
                <tr>
                    <td>${toPersianNum(a.created_jalali)}</td>
                    <td><strong>${escapeHtml(a.user_name)}</strong></td>
                    <td><span class="badge-tag blue">${escapeHtml(a.action_type)}</span></td>
                    <td>${escapeHtml(a.description)}</td>
                </tr>
            `).join('');
        }
    }

    // ==================== ۶. مدیریت کاربران ====================
    function renderUsersView() {
        const tbody = document.getElementById('users-tbody');
        if (!tbody) return;
        tbody.innerHTML = appState.usersList.map(u => {
            const activePerms = Object.keys(PERM_LABELS)
                .filter(k => u.role === 'admin' || (u.permissions && u.permissions[k]))
                .map(k => PERM_LABELS[k])
                .join(' ، ');
            const roleBadge = u.role === 'admin' ? 'green' : (u.role === 'planner' ? 'blue' : 'orange');
            return `
                <tr>
                    <td><strong>${escapeHtml(u.full_name)}</strong></td>
                    <td><code>${escapeHtml(u.username)}</code></td>
                    <td><span class="badge-tag ${roleBadge}">${escapeHtml(ROLE_LABELS[u.role] || u.role)}</span></td>
                    <td>${u.is_active ? '<span class="badge-tag green">فعال</span>' : '<span class="badge-tag red">غیرفعال</span>'}</td>
                    <td style="font-size:13.5px;">${escapeHtml(activePerms || '---')}</td>
                    <td>
                        <button type="button" class="btn-soft" data-edit-user="${u.id}">
                            <i class="ri-edit-line"></i> ویرایش / دسترسی
                        </button>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function applyRolePermCheckboxes(role) {
        const defs = ROLE_DEFAULT_PERMS[role] || ROLE_DEFAULT_PERMS.operator;
        Object.keys(PERM_LABELS).forEach(k => {
            const cb = document.getElementById(`perm-${k}`);
            if (cb) cb.checked = Boolean(defs[k]);
        });
    }

    function openUserModal(userObj = null) {
        const isEdit = Boolean(userObj);
        document.getElementById('modal-user-title').textContent = isEdit ? `ویرایش کاربر: ${userObj.full_name}` : 'تعریف کاربر جدید';
        document.getElementById('user-id').value = isEdit ? userObj.id : '';
        document.getElementById('user-fullname').value = isEdit ? userObj.full_name : '';
        document.getElementById('user-username').value = isEdit ? userObj.username : '';
        document.getElementById('user-password').value = '';
        document.getElementById('user-pass-label').textContent = isEdit
            ? 'رمز عبور جدید (در صورت عدم تغییر خالی بگذارید):'
            : 'رمز عبور (حداقل ۴ کاراکتر):';
        document.getElementById('user-role').value = isEdit ? userObj.role : 'planner';
        document.getElementById('user-is-active').checked = isEdit ? userObj.is_active : true;
        document.getElementById('user-active-group').classList.toggle('hidden', !isEdit);

        if (isEdit) {
            Object.keys(PERM_LABELS).forEach(k => {
                const cb = document.getElementById(`perm-${k}`);
                if (cb) cb.checked = Boolean(userObj.permissions && userObj.permissions[k]);
            });
        } else {
            applyRolePermCheckboxes('planner');
        }
        document.getElementById('modal-user').classList.remove('hidden');
    }

    async function handleUserFormSubmit(e) {
        e.preventDefault();
        const id = Number(document.getElementById('user-id').value || 0);
        const full_name = document.getElementById('user-fullname').value.trim();
        const username = document.getElementById('user-username').value.trim();
        const password = document.getElementById('user-password').value;
        const role = document.getElementById('user-role').value;
        const is_active = document.getElementById('user-is-active').checked;

        const permissions = {};
        Object.keys(PERM_LABELS).forEach(k => {
            const cb = document.getElementById(`perm-${k}`);
            permissions[k] = cb ? cb.checked : false;
        });

        const action = id > 0 ? 'update' : 'create';
        try {
            const data = await apiRequest(`api/users.php?action=${action}`, {
                method: 'POST',
                body: { id, full_name, username, password, role, is_active, permissions },
            });
            showToast(data.message, 'success');
            closeAllModals();
            await loadUsers();
            renderUsersView();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    // ==================== ۷. تنظیمات سامانه ====================
    function renderSettingsView() {
        document.getElementById('set-company-name').value = appState.settings.company_name || '';
        document.getElementById('set-waste-percent').value = appState.settings.default_waste_percent ?? 2;
    }

    async function handleSettingsSubmit(e) {
        e.preventDefault();
        const company_name = document.getElementById('set-company-name').value.trim();
        const default_waste_percent = parseFloat(document.getElementById('set-waste-percent').value);
        const btn = document.getElementById('btn-save-settings');
        btn.disabled = true;

        try {
            const data = await apiRequest('api/settings.php', {
                method: 'POST',
                body: { company_name, default_waste_percent },
            });
            if (data.settings) {
                appState.settings = data.settings;
                applyBranding();
            }
            showToast(data.message, 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    // ==================== ۸. بروزرسانی امن سامانه با فایل ZIP ====================
    function renderUpdatesView() {
        const tbody = document.getElementById('update-history-tbody');
        if (!tbody) return;
        if (appState.updateHistory.length === 0) {
            tbody.innerHTML = '<tr><td colspan="3" class="empty-hint">هنوز بسته بروزرسانی‌ای روی سرور نصب نشده است.</td></tr>';
            return;
        }
        tbody.innerHTML = appState.updateHistory.map(h => `
            <tr>
                <td>${toPersianNum(h.created_jalali)}</td>
                <td><strong>${escapeHtml(h.user_name)}</strong></td>
                <td>${escapeHtml(h.description)}</td>
            </tr>
        `).join('');
    }

    async function handleZipUpdateSubmit(e) {
        e.preventDefault();
        const fileInput = document.getElementById('input-update-zip');
        const keyInput  = document.getElementById('input-update-secret-key');
        const resultBox = document.getElementById('update-result-box');
        const btn       = document.getElementById('btn-install-zip-update');

        const file = fileInput?.files?.[0];
        const updateKey = keyInput?.value.trim() || '';

        if (!file) {
            showToast('لطفاً ابتدا فایل بروزرسانی (.zip) را انتخاب کنید.', 'error');
            return;
        }
        if (!updateKey) {
            showToast('لطفاً کلید امنیتی بروزرسانی را وارد کنید.', 'error');
            keyInput?.focus();
            return;
        }

        const formData = new FormData();
        formData.append('update_zip', file);
        formData.append('update_key', updateKey);

        btn.disabled = true;
        resultBox.className = 'alert-box green';
        resultBox.textContent = '⏳ در حال ارسال فایل به سرور و استخراج امن توسط PHP...';

        try {
            const data = await apiRequest('api/update.php?action=install', {
                method: 'POST',
                body: formData,
            });
            // پیام موفقیت فقط پس از تایید واقعی سرور و استخراج فایل‌ها نمایش داده می‌شود
            resultBox.className = 'alert-box green';
            resultBox.textContent = '✅ ' + data.message;
            showToast(data.message, 'success');

            fileInput.value = '';
            keyInput.value = '';
            document.getElementById('selected-zip-name').textContent = 'برای انتخاب فایل بروزرسانی (update.zip) اینجا کلیک کنید';
            await loadUpdateHistory();
            renderUpdatesView();
        } catch (err) {
            resultBox.className = 'alert-box red';
            resultBox.textContent = '❌ ' + err.message;
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    // ==================== ساعت و تاریخ شمسی زنده + تم شب/روز ====================
    function startLiveClock() {
        const tick = () => {
            const now = new Date();
            const clockStr = toPersianNum(now.toTimeString().slice(0, 8));
            const hClock = document.getElementById('header-live-clock');
            const lClock = document.getElementById('login-live-clock');
            if (hClock) hClock.textContent = clockStr;
            if (lClock) lClock.textContent = clockStr;

            const hDate = document.getElementById('header-live-date');
            if (hDate) {
                if (appState.todayJalali) {
                    hDate.textContent = toPersianNum(appState.todayJalali);
                } else {
                    try {
                        hDate.textContent = new Intl.DateTimeFormat('fa-IR', { year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
                    } catch (e) {}
                }
            }
        };
        tick();
        setInterval(tick, 1000);
    }

    function initThemeFromPreference() {
        if (window.localStorage?.getItem('feed_ui_theme') === 'dark') {
            document.body.classList.add('dark-mode');
            const icon = document.getElementById('theme-icon');
            if (icon) icon.className = 'ri-sun-line';
        }
    }

    function toggleTheme() {
        const isDark = document.body.classList.toggle('dark-mode');
        const icon = document.getElementById('theme-icon');
        if (icon) icon.className = isDark ? 'ri-sun-line' : 'ri-moon-line';
        try { window.localStorage.setItem('feed_ui_theme', isDark ? 'dark' : 'light'); } catch (e) {}
    }

    function closeAllModals() {
        document.querySelectorAll('.modal-backdrop').forEach(m => m.classList.add('hidden'));
    }

    // ==================== اتصال رویدادها (Event Delegation) ====================
    function bindEvents() {
        document.getElementById('login-form')?.addEventListener('submit', handleLoginSubmit);

        document.getElementById('btn-toggle-login-pass')?.addEventListener('click', () => {
            const inp = document.getElementById('login-password');
            const eye = document.getElementById('login-pass-eye');
            if (inp.type === 'password') {
                inp.type = 'text';
                eye.className = 'ri-eye-off-line';
            } else {
                inp.type = 'password';
                eye.className = 'ri-eye-line';
            }
        });

        document.getElementById('btn-logout-sidebar')?.addEventListener('click', handleLogout);
        document.getElementById('btn-lock-modal-logout')?.addEventListener('click', handleLogout);
        document.getElementById('btn-lock-customer-system')?.addEventListener('click', () => handleCreatorToggleLock(true));
        document.getElementById('btn-unlock-customer-system')?.addEventListener('click', () => handleCreatorToggleLock(false));

        document.getElementById('btn-toggle-theme')?.addEventListener('click', toggleTheme);
        document.getElementById('btn-open-sidebar')?.addEventListener('click', () => document.getElementById('sidebar').classList.add('open'));
        document.getElementById('btn-close-sidebar')?.addEventListener('click', () => document.getElementById('sidebar').classList.remove('open'));
        document.getElementById('btn-refresh-all')?.addEventListener('click', () => {
            if (appState.activeView) loadDataForView(appState.activeView).then(() => showToast('اطلاعات از سرور بروزرسانی شد.', 'info'));
        });

        document.querySelectorAll('#sidebar-nav .nav-item').forEach(btn => {
            btn.addEventListener('click', () => switchView(btn.getAttribute('data-view')));
        });

        // رویدادهای باکس ۱ و باکس ۳ سفارش‌دهنده
        document.getElementById('planner-products-list')?.addEventListener('change', e => {
            const cb = e.target.closest('input[data-prod-checkbox]');
            if (!cb) return;
            const pid = Number(cb.getAttribute('data-prod-checkbox'));
            if (cb.checked) {
                if (!Object.prototype.hasOwnProperty.call(appState.selectedRecipe, pid)) {
                    appState.selectedRecipe[pid] = '';
                }
            } else {
                delete appState.selectedRecipe[pid];
            }
            renderPlannerView();
        });

        document.getElementById('planner-recipe-items')?.addEventListener('input', e => {
            const inp = e.target.closest('input[data-weight-prod]');
            if (!inp) return;
            const pid = Number(inp.getAttribute('data-weight-prod'));
            appState.selectedRecipe[pid] = inp.value;
            updatePlannerCalculations();
        });

        document.getElementById('planner-recipe-items')?.addEventListener('click', e => {
            const rmBtn = e.target.closest('[data-remove-recipe]');
            if (!rmBtn) return;
            const pid = Number(rmBtn.getAttribute('data-remove-recipe'));
            delete appState.selectedRecipe[pid];
            renderPlannerView();
        });

        document.getElementById('btn-submit-batch')?.addEventListener('click', handleSubmitBatch);

        // رویدادهای اپراتور
        document.getElementById('operator-pending-tabs')?.addEventListener('click', e => {
            const tab = e.target.closest('[data-select-pending]');
            if (!tab) return;
            appState.selectedPendingId = Number(tab.getAttribute('data-select-pending'));
            renderOperatorView();
        });

        document.getElementById('operator-selected-batch-box')?.addEventListener('click', e => {
            const execBtn = e.target.closest('[data-exec-batch]');
            if (execBtn) {
                handleExecuteBatch(Number(execBtn.getAttribute('data-exec-batch')));
                return;
            }
            const cancelBtn = e.target.closest('[data-cancel-batch]');
            if (cancelBtn) {
                handleCancelBatch(Number(cancelBtn.getAttribute('data-cancel-batch')));
            }
        });

        // رویدادهای انبار
        const btnIn = document.getElementById('btn-mode-in');
        const btnOut = document.getElementById('btn-mode-out');
        const dirInput = document.getElementById('adjust-direction');
        const adjSubmit = document.getElementById('btn-adjust-submit');
        btnIn?.addEventListener('click', () => {
            dirInput.value = 'in';
            btnIn.className = 'mode-btn active-in';
            btnOut.className = 'mode-btn';
            adjSubmit.className = 'btn-action green full-width btn-lg';
            adjSubmit.innerHTML = '<i class="ri-save-3-line"></i> ثبت ورود بار در انبار و کاردکس';
        });
        btnOut?.addEventListener('click', () => {
            dirInput.value = 'out_manual';
            btnOut.className = 'mode-btn active-out';
            btnIn.className = 'mode-btn';
            adjSubmit.className = 'btn-action red full-width btn-lg';
            adjSubmit.innerHTML = '<i class="ri-save-3-line"></i> ثبت کسر دستی در انبار و کاردکس';
        });

        document.getElementById('stock-adjust-form')?.addEventListener('submit', handleStockAdjustSubmit);
        document.getElementById('product-create-form')?.addEventListener('submit', handleProductCreateSubmit);
        document.getElementById('product-edit-form')?.addEventListener('submit', handleProductEditSubmit);

        document.getElementById('warehouse-products-tbody')?.addEventListener('click', e => {
            const btn = e.target.closest('[data-edit-prod]');
            if (btn) openEditProductModal(Number(btn.getAttribute('data-edit-prod')));
        });

        // رویدادهای گزارشات
        document.querySelectorAll('.preset-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('.preset-btn').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                appState.reportPreset = btn.getAttribute('data-preset');
                document.getElementById('rep-date-from').value = '';
                document.getElementById('rep-date-to').value = '';
                loadReports().catch(err => showToast(err.message, 'error'));
            });
        });

        document.getElementById('btn-apply-report-filter')?.addEventListener('click', () => {
            loadReports().catch(err => showToast(err.message, 'error'));
        });

        document.getElementById('btn-print-reports-summary')?.addEventListener('click', () => {
            const tableEl = document.querySelector('#view-reports .table-responsive')?.innerHTML || '';
            printReportHtml('گزارش تجمیعی بچ‌ها و فرمول‌های تولید', tableEl);
        });

        document.getElementById('btn-print-single-batch')?.addEventListener('click', () => {
            if (!appState.activeModalBatch) return;
            printReportHtml(`برگه فرمول تولید — ${appState.activeModalBatch.title}`, buildSingleBatchHTML(appState.activeModalBatch));
        });

        document.body.addEventListener('click', e => {
            const viewBtn = e.target.closest('[data-view-batch]');
            if (viewBtn) {
                openBatchDetailModal(Number(viewBtn.getAttribute('data-view-batch')), viewBtn.getAttribute('data-batch-source'));
                return;
            }
            if (e.target.closest('[data-close-modal]')) {
                closeAllModals();
            }
        });

        // رویدادهای کاردکس
        document.getElementById('btn-apply-audit-filter')?.addEventListener('click', async () => {
            try {
                await loadAuditLogs();
                renderAuditView();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        document.getElementById('btn-print-cardex')?.addEventListener('click', () => {
            const cardexTable = document.querySelector('#view-audit .table-responsive')?.innerHTML || '';
            printReportHtml('گزارش کاردکس ورود و خروج انبار', cardexTable);
        });

        // رویدادهای کاربران، تنظیمات و بروزرسانی ZIP
        document.getElementById('btn-open-create-user')?.addEventListener('click', () => openUserModal(null));
        document.getElementById('user-role')?.addEventListener('change', e => applyRolePermCheckboxes(e.target.value));
        document.getElementById('user-form')?.addEventListener('submit', handleUserFormSubmit);
        document.getElementById('users-tbody')?.addEventListener('click', e => {
            const btn = e.target.closest('[data-edit-user]');
            if (!btn) return;
            const u = appState.usersList.find(x => x.id === Number(btn.getAttribute('data-edit-user')));
            if (u) openUserModal(u);
        });

        document.getElementById('settings-form')?.addEventListener('submit', handleSettingsSubmit);

        document.getElementById('zip-drop-zone')?.addEventListener('click', () => {
            document.getElementById('input-update-zip')?.click();
        });
        document.getElementById('input-update-zip')?.addEventListener('change', e => {
            const f = e.target.files?.[0];
            const label = document.getElementById('selected-zip-name');
            if (!f) {
                if (label) label.textContent = 'برای انتخاب فایل بروزرسانی (update.zip) اینجا کلیک کنید';
                return;
            }
            if (!f.name.toLowerCase().endsWith('.zip')) {
                showToast('فقط فایل فشرده با پسوند .zip مجاز است.', 'error');
                e.target.value = '';
                return;
            }
            if (label) label.textContent = `فایل انتخاب‌شده: ${f.name} (${Math.round(f.size / 1024)} کیلوبایت)`;
        });
        document.getElementById('zip-update-form')?.addEventListener('submit', handleZipUpdateSubmit);
    }

    window.addEventListener('DOMContentLoaded', bootstrapApp);
})();
