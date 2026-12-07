<?php
require_once __DIR__ . '/includes/auth.php';
start_secure_session();
$csrfToken = get_csrf_token();
$currentUser = null;
$settings = [
    'company_name'          => 'سامانه مدیریت تولید و انبار خوراک دام',
    'default_waste_percent' => 2.0,
    'system_locked'         => false,
    'app_version'           => APP_VERSION,
];
$dbError = '';

try {
    $pdo = get_db();
    $settings = get_app_settings($pdo);
    $currentUser = get_authenticated_user();
} catch (Throwable $e) {
    $dbError = 'اتصال به دیتابیس برقرار نشد. لطفاً تنظیمات فایل config.php را بررسی کنید.';
}

$pageTitle = htmlspecialchars($settings['company_name'], ENT_QUOTES, 'UTF-8');
$verLabel  = htmlspecialchars($settings['app_version'] ?? APP_VERSION, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <title id="page-title"><?php echo $pageTitle; ?></title>
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet" type="text/css">
    <link href="https://cdn.jsdelivr.net/npm/remixicon@3.5.0/fonts/remixicon.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo $verLabel; ?>">
</head>
<body>

    <!-- نوار پیام سراسری (فقط پس از پاسخ واقعی سرور نمایش داده می‌شود) -->
    <div id="toast-container" class="toast-container" aria-live="polite"></div>

    <!-- ==================== صفحه ورود (Login) ==================== -->
    <div id="login-screen" class="login-screen-wrapper <?php echo $currentUser ? 'hidden' : ''; ?>">
        <div class="login-card">
            <div class="login-header">
                <div class="login-icon-badge">
                    <i class="ri-scales-3-line"></i>
                </div>
                <h1 id="login-brand-name"><?php echo $pageTitle; ?></h1>
                <p>ورود به سامانه فرمولاسیون و کنترل انبار</p>
            </div>

            <?php if ($dbError !== ''): ?>
                <div class="alert-box red" style="margin-bottom:16px;">
                    <i class="ri-error-warning-fill"></i>
                    <span><?php echo htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <form id="login-form" class="login-form" novalidate>
                <div class="form-group">
                    <label for="login-username">نام کاربری:</label>
                    <div class="input-icon-wrap">
                        <i class="ri-user-3-line"></i>
                        <input type="text" id="login-username" class="clean-input login-input" placeholder="نام کاربری را وارد کنید" autocomplete="username" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="login-password">رمز عبور:</label>
                    <div class="input-icon-wrap">
                        <i class="ri-lock-2-line"></i>
                        <input type="password" id="login-password" class="clean-input login-input" placeholder="رمز عبور را وارد کنید" autocomplete="current-password" required>
                        <button type="button" class="toggle-pass-btn" id="btn-toggle-login-pass" title="نمایش یا مخفی کردن رمز">
                            <i class="ri-eye-line" id="login-pass-eye"></i>
                        </button>
                    </div>
                </div>

                <div id="login-error-msg" class="alert-box red hidden"></div>

                <button type="submit" id="btn-login-submit" class="btn-action blue full-width btn-lg">
                    <i class="ri-login-box-line"></i>
                    <span>ورود به سامانه</span>
                </button>
            </form>

            <div class="login-footer-hint">
                <span>نسخه <span id="login-version-text"><?php echo $verLabel; ?></span></span>
                <span>•</span>
                <span id="login-live-clock">--:--:--</span>
            </div>
        </div>
    </div>

    <!-- ==================== محیط اصلی سامانه ==================== -->
    <div id="main-app-layout" class="app-layout <?php echo $currentUser ? '' : 'hidden'; ?>">
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-header">
                <div class="brand-box">
                    <span class="brand-icon"><i class="ri-scales-3-fill"></i></span>
                    <h1 id="brand-name"><?php echo $pageTitle; ?></h1>
                </div>
                <button type="button" class="icon-btn mobile-close" id="btn-close-sidebar" aria-label="بستن منو">
                    <i class="ri-close-line"></i>
                </button>
            </div>

            <div class="user-card-sidebar">
                <div class="user-avatar" id="sidebar-avatar">ک</div>
                <div class="user-info">
                    <h3 id="current-user-name">---</h3>
                    <span id="current-user-role">---</span>
                </div>
            </div>

            <nav class="nav-menu" id="sidebar-nav">
                <button type="button" class="nav-item hidden" data-view="planner">
                    <i class="ri-flask-line"></i>
                    <span>فرمولاسیون و سفارش تولید</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="operator">
                    <i class="ri-checkbox-circle-line"></i>
                    <span>تایید تولید و موجودی</span>
                    <span class="count-badge hidden" id="nav-pending-badge">۰</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="warehouse">
                    <i class="ri-store-2-line"></i>
                    <span>مدیریت انبار و کالاها</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="reports">
                    <i class="ri-file-list-3-line"></i>
                    <span>گزارشات و چاپ</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="audit">
                    <i class="ri-history-line"></i>
                    <span>کاردکس و لاگ فعالیت‌ها</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="users">
                    <i class="ri-group-line"></i>
                    <span>مدیریت کاربران</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="settings">
                    <i class="ri-settings-3-line"></i>
                    <span>تنظیمات سامانه</span>
                </button>

                <button type="button" class="nav-item hidden" data-view="updates">
                    <i class="ri-refresh-line"></i>
                    <span>بروزرسانی سامانه</span>
                </button>
            </nav>

            <div class="sidebar-footer">
                <button type="button" class="btn-action red full-width" id="btn-logout-sidebar">
                    <i class="ri-logout-box-r-line"></i>
                    <span>خروج از سامانه</span>
                </button>
            </div>
        </aside>

        <main class="main-wrapper">
            <header class="top-header">
                <div class="header-right">
                    <button type="button" class="icon-btn menu-toggle" id="btn-open-sidebar" aria-label="باز کردن منو">
                        <i class="ri-menu-3-line"></i>
                    </button>
                    <h2 id="current-view-title" class="page-main-title">داشبورد</h2>
                </div>

                <div class="header-left">
                    <div class="datetime-group">
                        <div class="dt-chip" title="تاریخ امروز شمسی">
                            <i class="ri-calendar-event-line"></i>
                            <span id="header-live-date">---</span>
                        </div>
                        <div class="dt-chip" title="ساعت زنده">
                            <i class="ri-time-line"></i>
                            <span id="header-live-clock">--:--:--</span>
                        </div>
                    </div>

                    <button type="button" class="icon-btn" id="btn-refresh-all" title="بروزرسانی اطلاعات از سرور">
                        <i class="ri-refresh-line"></i>
                    </button>
                    <button type="button" class="icon-btn" id="btn-toggle-theme" title="تغییر حالت شب و روز">
                        <i class="ri-moon-line" id="theme-icon"></i>
                    </button>
                </div>
            </header>

            <!-- ==================== کارت کنترل قفل سراسری (منحصراً برای سازنده سامانه) ==================== -->
            <div id="creator-system-lock-card" class="content-card creator-lock-card hidden" style="margin-bottom:22px;">
                <div class="card-header-clean" style="margin-bottom:12px;">
                    <div>
                        <h3><i class="ri-lock-password-line"></i> کنترل توقف و قفل سراسری سامانه مشتری</h3>
                        <span class="card-sub">این پنل فقط با حساب سازنده نمایش داده می‌شود و وضعیت قفل در دیتابیس برای تمام کاربران اعمال می‌گردد</span>
                    </div>
                    <span class="badge-tag green" id="creator-lock-status-badge">وضعیت سامانه مشتری: آزاد (فعال)</span>
                </div>
                <div style="display:flex;gap:12px;flex-wrap:wrap;">
                    <button type="button" id="btn-lock-customer-system" class="btn-action red btn-lg">
                        <i class="ri-lock-2-line"></i> توقف و قفل کردن کل سامانه مشتری
                    </button>
                    <button type="button" id="btn-unlock-customer-system" class="btn-action green btn-lg hidden">
                        <i class="ri-lock-unlock-line"></i> رفع قفل و فعال‌سازی مجدد سامانه مشتری
                    </button>
                </div>
            </div>

            <!-- ==================== ۱. نمای سفارش‌دهنده / جیره‌نویس (۳ باکس عمودی) ==================== -->
            <section id="view-planner" class="view-section">
                <div class="three-col-grid">
                    <!-- باکس اول: لیست اقلام انبار -->
                    <div class="col-card">
                        <div class="col-card-header blue-top">
                            <h3><i class="ri-checkbox-multiple-line"></i> ۱. انتخاب اقلام انبار</h3>
                            <p>روی هر ماده اولیه کلیک کنید تا به فرمول امروز اضافه شود</p>
                        </div>
                        <div class="col-card-body" id="planner-products-list">
                            <div class="empty-hint">در حال بارگذاری...</div>
                        </div>
                    </div>

                    <!-- باکس دوم: موجودی لحظه‌ای انبار -->
                    <div class="col-card">
                        <div class="col-card-header teal-top">
                            <h3><i class="ri-archive-drawer-line"></i> ۲. موجودی لحظه‌ای انبار</h3>
                            <p>موجودی زنده (کیلوگرم) — موارد کمبود با رنگ قرمز مشخص می‌شوند</p>
                        </div>
                        <div class="col-card-body" id="planner-stock-list">
                            <div class="empty-hint">در حال بارگذاری...</div>
                        </div>
                    </div>

                    <!-- باکس سوم: فرمولاسیون / رسیپی امروز -->
                    <div class="col-card">
                        <div class="col-card-header green-top">
                            <h3><i class="ri-scales-3-line"></i> ۳. فرمولاسیون (رسیپی) امروز</h3>
                            <p>وزن مصرفی هر قلم انتخاب‌شده را به کیلوگرم وارد کنید</p>
                        </div>
                        <div class="col-card-body">
                            <div class="form-group">
                                <label for="planner-batch-title">عنوان فرمول (اختیاری):</label>
                                <input type="text" id="planner-batch-title" class="clean-input" placeholder="مثلاً: جیره شیری نوبت صبح">
                            </div>

                            <div id="planner-recipe-items" class="recipe-items-list">
                                <div class="empty-hint">هنوز هیچ قلمی از باکس اول انتخاب نشده است.</div>
                            </div>

                            <!-- محاسبات زنده -->
                            <div class="live-calc-panel">
                                <div class="calc-row">
                                    <span>جمع کل مواد ورودی:</span>
                                    <strong id="calc-total-input">۰ کیلوگرم</strong>
                                </div>
                                <div class="calc-row">
                                    <span>افت تولید (<b id="calc-waste-pct">۲</b>٪):</span>
                                    <strong id="calc-waste-kg" class="text-orange">۰ کیلوگرم</strong>
                                </div>
                                <div class="calc-row highlight-row">
                                    <span>وزن خالص خروجی نهایی:</span>
                                    <strong id="calc-net-output" class="text-green">۰ کیلوگرم</strong>
                                </div>
                            </div>

                            <!-- پیام هوشمند بررسی موجودی -->
                            <div id="planner-validation-box" class="validation-summary-box hidden"></div>

                            <div class="form-group" style="margin-top:14px;">
                                <label for="planner-batch-notes">توضیحات برای اپراتور (اختیاری):</label>
                                <input type="text" id="planner-batch-notes" class="clean-input" placeholder="توضیح کوتاه برای خط تولید...">
                            </div>

                            <button type="button" id="btn-submit-batch" class="btn-action green full-width btn-xl" disabled>
                                <i class="ri-check-double-line"></i>
                                <span>ثبت نهایی فرمول و ارسال به خط تولید</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- فرمول‌های ثبت‌شده امروز -->
                <div class="content-card" style="margin-top:22px;">
                    <div class="card-header-clean">
                        <div>
                            <h3>فرمول‌های ثبت‌شده اخیر</h3>
                            <span class="card-sub">پیگیری وضعیت اجرا توسط خط تولید</span>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>کد فرمول</th>
                                    <th>عنوان</th>
                                    <th>تاریخ ثبت</th>
                                    <th>ورودی کل</th>
                                    <th>خروجی خالص</th>
                                    <th>وضعیت</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="planner-recent-batches-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ==================== ۲. نمای اپراتور تولید (۳ باکس + تایید اجرا) ==================== -->
            <section id="view-operator" class="view-section">
                <div class="three-col-grid">
                    <!-- باکس ۱: لیست اقلام انبار -->
                    <div class="col-card">
                        <div class="col-card-header blue-top">
                            <h3><i class="ri-list-check-2"></i> ۱. لیست محصولات انبار</h3>
                            <p>اقلام فعال موجود در سامانه</p>
                        </div>
                        <div class="col-card-body" id="operator-products-list"></div>
                    </div>

                    <!-- باکس ۲: موجودی لحظه‌ای انبار -->
                    <div class="col-card">
                        <div class="col-card-header teal-top">
                            <h3><i class="ri-archive-drawer-line"></i> ۲. موجودی لحظه‌ای انبار</h3>
                            <p>مقادیر واقعی پس از آخرین تراکنش‌ها</p>
                        </div>
                        <div class="col-card-body" id="operator-stock-list"></div>
                    </div>

                    <!-- باکس ۳: فرمول‌های در انتظار اجرا -->
                    <div class="col-card">
                        <div class="col-card-header green-top">
                            <h3><i class="ri-play-circle-line"></i> ۳. فرمول ثبت‌شده برای تولید</h3>
                            <p>فرمول‌های در انتظار اجرا را بررسی و تایید کنید</p>
                        </div>
                        <div class="col-card-body">
                            <div id="operator-pending-tabs" class="pending-tabs-row"></div>
                            <div id="operator-selected-batch-box">
                                <div class="empty-hint">در حال حاضر فرمولی در انتظار اجرا نیست.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ==================== ۳. نمای مدیریت انبار و محصولات ==================== -->
            <section id="view-warehouse" class="view-section">
                <div class="two-col-grid">
                    <!-- کارت ورود بار / کسر دستی -->
                    <div class="content-card" id="card-stock-adjust">
                        <div class="card-header-clean">
                            <div>
                                <h3><i class="ri-arrow-up-down-line"></i> ورود بار جدید یا کسر دستی از انبار</h3>
                                <span class="card-sub">تمامی تغییرات در کاردکس انبار با نام شما ثبت می‌شوند</span>
                            </div>
                        </div>

                        <div class="mode-toggle-row">
                            <button type="button" class="mode-btn active-in" id="btn-mode-in" data-dir="in">
                                <i class="ri-add-circle-line"></i> ورود بار جدید (+)
                            </button>
                            <button type="button" class="mode-btn" id="btn-mode-out" data-dir="out_manual">
                                <i class="ri-indeterminate-circle-line"></i> کسر دستی / ضایعات (-)
                            </button>
                        </div>

                        <form id="stock-adjust-form">
                            <input type="hidden" id="adjust-direction" value="in">
                            <div class="form-group">
                                <label for="adjust-product-id">انتخاب کالا / ماده اولیه:</label>
                                <select id="adjust-product-id" class="clean-input" required></select>
                            </div>
                            <div class="form-group">
                                <label for="adjust-amount">مقدار (کیلوگرم):</label>
                                <input type="number" step="0.01" min="0.01" id="adjust-amount" class="clean-input big-number-input" placeholder="مثلاً: 2500" required>
                            </div>
                            <div class="form-group">
                                <label for="adjust-note">توضیحات (شماره بارنامه، علت ضایعات و...):</label>
                                <input type="text" id="adjust-note" class="clean-input" placeholder="مثلاً: ورود کامیون جو از انبار مرکزی" required>
                            </div>
                            <button type="submit" id="btn-adjust-submit" class="btn-action green full-width btn-lg">
                                <i class="ri-save-3-line"></i> ثبت در انبار و کاردکس
                            </button>
                        </form>
                    </div>

                    <!-- کارت تعریف محصول جدید -->
                    <div class="content-card" id="card-product-create">
                        <div class="card-header-clean">
                            <div>
                                <h3><i class="ri-add-box-line"></i> تعریف ماده اولیه / محصول جدید</h3>
                                <span class="card-sub">افزودن کالای جدید به انبار</span>
                            </div>
                        </div>

                        <form id="product-create-form">
                            <div class="form-group">
                                <label for="prod-name">نام کالا / ماده اولیه:</label>
                                <input type="text" id="prod-name" class="clean-input" placeholder="مثلاً: سبوس گندم" required>
                            </div>
                            <div class="form-row-2">
                                <div class="form-group">
                                    <label for="prod-unit">واحد اندازه‌گیری:</label>
                                    <input type="text" id="prod-unit" class="clean-input" value="کیلوگرم" required>
                                </div>
                                <div class="form-group">
                                    <label for="prod-initial-stock">موجودی اولیه:</label>
                                    <input type="number" step="0.01" min="0" id="prod-initial-stock" class="clean-input" value="0" required>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="prod-min-stock">حد هشدار کمبود موجودی (رنگ قرمز زیر این عدد):</label>
                                <input type="number" step="0.01" min="0" id="prod-min-stock" class="clean-input" value="500" required>
                            </div>
                            <button type="submit" id="btn-create-product" class="btn-action blue full-width btn-lg">
                                <i class="ri-add-line"></i> ثبت کالای جدید در انبار
                            </button>
                        </form>
                    </div>
                </div>

                <!-- جدول کامل موجودی کالاها -->
                <div class="content-card" style="margin-top:22px;">
                    <div class="card-header-clean">
                        <div>
                            <h3>فهرست کامل کالاهای انبار</h3>
                            <span class="card-sub">مشاهده وضعیت موجودی، حد هشدار و ویرایش مشخصات</span>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>نام کالا</th>
                                    <th>موجودی فعلی</th>
                                    <th>حد هشدار</th>
                                    <th>وضعیت موجودی</th>
                                    <th>آخرین تغییر</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="warehouse-products-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ==================== ۴. نمای گزارشات و تاریخچه تولید ==================== -->
            <section id="view-reports" class="view-section">
                <div class="kpi-quad-grid">
                    <div class="kpi-card">
                        <span>تعداد بچ اجراشده</span>
                        <strong id="rep-executed-count">۰</strong>
                    </div>
                    <div class="kpi-card">
                        <span>جمع کل مواد مصرفی</span>
                        <strong id="rep-total-input">۰ ک‌گ</strong>
                    </div>
                    <div class="kpi-card">
                        <span>جمع افت تولید</span>
                        <strong id="rep-total-waste" class="text-orange">۰ ک‌گ</strong>
                    </div>
                    <div class="kpi-card">
                        <span>جمع خروجی خالص</span>
                        <strong id="rep-total-output" class="text-green">۰ ک‌گ</strong>
                    </div>
                </div>

                <div class="content-card">
                    <div class="filter-bar">
                        <div class="quick-presets">
                            <button type="button" class="preset-btn active" data-preset="today">امروز</button>
                            <button type="button" class="preset-btn" data-preset="yesterday">دیروز</button>
                            <button type="button" class="preset-btn" data-preset="7days">۷ روز اخیر</button>
                            <button type="button" class="preset-btn" data-preset="30days">۳۰ روز اخیر</button>
                            <button type="button" class="preset-btn" data-preset="all">همه روزها</button>
                        </div>

                        <div class="custom-filter-inputs">
                            <input type="text" id="rep-date-from" class="clean-input date-sm-input" placeholder="از تاریخ (مثلاً 1405/09/01)">
                            <input type="text" id="rep-date-to" class="clean-input date-sm-input" placeholder="تا تاریخ (مثلاً 1405/09/30)">
                            <select id="rep-status-filter" class="clean-input status-sm-select">
                                <option value="all">همه وضعیت‌ها</option>
                                <option value="pending">در انتظار اجرا</option>
                                <option value="executed">اجرا شده</option>
                                <option value="cancelled">لغو شده</option>
                            </select>
                            <button type="button" class="btn-action blue" id="btn-apply-report-filter">
                                <i class="ri-search-line"></i> اعمال فیلتر
                            </button>
                            <button type="button" class="btn-action green" id="btn-print-reports-summary">
                                <i class="ri-printer-line"></i> چاپ جدول گزارش
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive" style="margin-top:16px;">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>کد فرمول</th>
                                    <th>عنوان</th>
                                    <th>تاریخ شمسی</th>
                                    <th>ثبت‌کننده</th>
                                    <th>ورودی کل</th>
                                    <th>افت</th>
                                    <th>خروجی خالص</th>
                                    <th>وضعیت</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="reports-batches-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ==================== ۵. نمای کاردکس انبار و لاگ فعالیت‌ها ==================== -->
            <section id="view-audit" class="view-section">
                <div id="cardex-health-banner" class="alert-box green" style="margin-bottom:18px;">
                    <i class="ri-shield-check-line"></i>
                    <span>در حال بررسی تطابق کاردکس انبار...</span>
                </div>

                <div class="content-card" style="margin-bottom:22px;">
                    <div class="card-header-clean">
                        <div>
                            <h3><i class="ri-booklet-line"></i> کاردکس کامل ورود و خروج انبار</h3>
                            <span class="card-sub">تمامی تراکنش‌های مثبت (ورود) و منفی (مصرف تولید / کسر دستی) همراه با نام کاربر و ساعت دقیق</span>
                        </div>
                        <button type="button" class="btn-action blue" id="btn-print-cardex">
                            <i class="ri-printer-line"></i> چاپ کاردکس
                        </button>
                    </div>

                    <div class="custom-filter-inputs" style="margin-bottom:16px;">
                        <select id="audit-product-filter" class="clean-input" style="max-width:220px;">
                            <option value="0">همه کالاها</option>
                        </select>
                        <select id="audit-type-filter" class="clean-input" style="max-width:210px;">
                            <option value="all">همه نوع تراکنش‌ها</option>
                            <option value="in">ورود بار (+)</option>
                            <option value="out_production">مصرف تولید (-)</option>
                            <option value="out_manual">کسر دستی (-)</option>
                            <option value="opening">موجودی اولیه</option>
                        </select>
                        <input type="text" id="audit-date-from" class="clean-input date-sm-input" placeholder="از تاریخ شمسی">
                        <input type="text" id="audit-date-to" class="clean-input date-sm-input" placeholder="تا تاریخ شمسی">
                        <button type="button" class="btn-action blue" id="btn-apply-audit-filter">
                            <i class="ri-filter-3-line"></i> فیلتر کاردکس
                        </button>
                    </div>

                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>تاریخ و ساعت</th>
                                    <th>کالا</th>
                                    <th>نوع تراکنش</th>
                                    <th>موجودی قبل</th>
                                    <th>تغییر (+/-)</th>
                                    <th>موجودی بعد</th>
                                    <th>انجام‌دهنده</th>
                                    <th>توضیحات</th>
                                </tr>
                            </thead>
                            <tbody id="stock-logs-tbody"></tbody>
                        </table>
                    </div>
                </div>

                <div class="content-card">
                    <div class="card-header-clean">
                        <div>
                            <h3><i class="ri-eye-line"></i> لاگ فعالیت‌های سیستم (Audit Log)</h3>
                            <span class="card-sub">گزارش ورود، خروج، ثبت فرمول، تایید تولید، تغییرات کاربران و تنظیمات</span>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>تاریخ و ساعت</th>
                                    <th>کاربر</th>
                                    <th>نوع عملیات</th>
                                    <th>شرح رویداد</th>
                                </tr>
                            </thead>
                            <tbody id="audit-logs-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ==================== ۶. نمای مدیریت کاربران (Admin) ==================== -->
            <section id="view-users" class="view-section">
                <div class="content-card">
                    <div class="card-header-clean">
                        <div>
                            <h3>مدیریت کاربران و سطوح دسترسی</h3>
                            <span class="card-sub">تعریف سفارش‌دهنده، اپراتور انبار و مدیر کل با مجوزهای دقیق</span>
                        </div>
                        <button type="button" class="btn-action green btn-lg" id="btn-open-create-user">
                            <i class="ri-user-add-line"></i> تعریف کاربر جدید
                        </button>
                    </div>
                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>نام کامل</th>
                                    <th>نام کاربری</th>
                                    <th>نقش</th>
                                    <th>وضعیت</th>
                                    <th>دسترسی‌های فعال</th>
                                    <th>عملیات</th>
                                </tr>
                            </thead>
                            <tbody id="users-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ==================== ۷. نمای تنظیمات سامانه ==================== -->
            <section id="view-settings" class="view-section">
                <div class="content-card" style="max-width:680px;">
                    <div class="card-header-clean">
                        <div>
                            <h3>تنظیمات پایه و درصد افت تولید</h3>
                            <span class="card-sub">تغییر درصد افت پیش‌فرض بلافاصله روی فرمول‌های جدید اعمال می‌شود</span>
                        </div>
                    </div>
                    <form id="settings-form">
                        <div class="form-group">
                            <label for="set-company-name">نام کارخانه / دامداری:</label>
                            <input type="text" id="set-company-name" class="clean-input" required>
                        </div>
                        <div class="form-group">
                            <label for="set-waste-percent">درصد پیش‌فرض افت تولید (مثلاً 2 برای ۲٪):</label>
                            <input type="number" step="0.1" min="0" max="50" id="set-waste-percent" class="clean-input big-number-input" required>
                        </div>
                        <button type="submit" class="btn-action green full-width btn-lg" id="btn-save-settings">
                            <i class="ri-save-line"></i> ذخیره تنظیمات
                        </button>
                    </form>
                </div>
            </section>

            <!-- ==================== ۸. نمای بروزرسانی امن سامانه با فایل ZIP ==================== -->
            <section id="view-updates" class="view-section">
                <div class="content-card" style="max-width:820px;margin-bottom:22px;">
                    <div class="card-header-clean">
                        <div>
                            <h3><i class="ri-folder-zip-line"></i> بروزرسانی درون‌برنامه‌ای سامانه (آپلود بسته ZIP)</h3>
                            <span class="card-sub">مخصوص مدیر سامانه با کلید امنیتی — دیتابیس، موجودی انبار و config.php دست‌نخورده باقی می‌مانند</span>
                        </div>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <span class="badge-tag blue" id="update-current-version">نسخه فعلی: <?php echo $verLabel; ?></span>
                            <span class="badge-tag green" id="update-zip-status">ZipArchive آماده</span>
                        </div>
                    </div>

                    <form id="zip-update-form">
                        <div class="update-upload-zone" id="zip-drop-zone">
                            <i class="ri-folder-zip-line"></i>
                            <strong id="selected-zip-name">برای انتخاب فایل بروزرسانی (update.zip) اینجا کلیک کنید</strong>
                            <small>فقط فایل‌های فشرده .zip با حداکثر حجم ۲۵ مگابایت مجاز هستند</small>
                            <input type="file" id="input-update-zip" accept=".zip" class="hidden" required>
                        </div>

                        <div class="form-group" style="margin-top:16px;">
                            <label for="input-update-secret-key">کلید امنیتی بروزرسانی (تعریف‌شده در فایل config.php):</label>
                            <input type="password" id="input-update-secret-key" class="clean-input" placeholder="کلید امنیتی بروزرسانی را وارد کنید" required>
                        </div>

                        <button type="submit" class="btn-action green full-width btn-lg" id="btn-install-zip-update">
                            <i class="ri-install-line"></i> نصب و اعمال واقعی فایل بروزرسانی روی سرور
                        </button>
                    </form>

                    <div id="update-result-box" class="alert-box green hidden" style="margin-top:16px;"></div>
                </div>

                <div class="content-card" style="max-width:820px;">
                    <div class="card-header-clean">
                        <div>
                            <h3>تاریخچه بروزرسانی‌های نصب‌شده روی سرور</h3>
                            <span class="card-sub">گزارش واقعی نصب بسته‌های بروزرسانی ثبت‌شده در دیتابیس</span>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="clean-table">
                            <thead>
                                <tr>
                                    <th>تاریخ و ساعت</th>
                                    <th>انجام‌دهنده</th>
                                    <th>شرح بروزرسانی</th>
                                </tr>
                            </thead>
                            <tbody id="update-history-tbody"></tbody>
                        </table>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <!-- ==================== مودال قفل سراسری سامانه مشتری ==================== -->
    <div id="modal-system-locked" class="modal-backdrop hidden" style="z-index:9999;">
        <div class="modal-card system-lock-card">
            <div class="lock-icon-ring">
                <i class="ri-lock-2-fill"></i>
            </div>
            <h2>سامانه شما قفل شده با پشتیبانی تماس بگیرید</h2>
            <div class="lock-phone-box">
                <i class="ri-phone-call-line"></i>
                <a href="tel:09383717694" id="lock-support-phone-link">09383717694</a>
            </div>
            <p class="lock-desc">
                دسترسی به بخش‌های سامانه تا زمان تماس با پشتیبانی و رفع قفل محدود شده است.
            </p>
            <button type="button" class="btn-action red full-width btn-lg" id="btn-lock-modal-logout">
                <i class="ri-logout-box-r-line"></i> خروج و بازگشت به صفحه ورود
            </button>
        </div>
    </div>

    <!-- ==================== مودال جزئیات و چاپ فرمول ==================== -->
    <div id="modal-batch-detail" class="modal-backdrop hidden">
        <div class="modal-card modal-lg">
            <div class="modal-header">
                <h3 id="modal-batch-title">جزئیات فرمول تولید</h3>
                <button type="button" class="icon-btn" data-close-modal><i class="ri-close-line"></i></button>
            </div>
            <div class="modal-body" id="modal-batch-body"></div>
            <div class="modal-footer">
                <button type="button" class="btn-action blue" id="btn-print-single-batch">
                    <i class="ri-printer-line"></i> چاپ این فرمول
                </button>
                <button type="button" class="btn-soft" data-close-modal>بستن</button>
            </div>
        </div>
    </div>

    <!-- ==================== مودال ویرایش محصول ==================== -->
    <div id="modal-edit-product" class="modal-backdrop hidden">
        <div class="modal-card">
            <div class="modal-header">
                <h3>ویرایش مشخصات کالا</h3>
                <button type="button" class="icon-btn" data-close-modal><i class="ri-close-line"></i></button>
            </div>
            <form id="product-edit-form">
                <input type="hidden" id="edit-prod-id">
                <div class="form-group">
                    <label for="edit-prod-name">نام کالا:</label>
                    <input type="text" id="edit-prod-name" class="clean-input" required>
                </div>
                <div class="form-row-2">
                    <div class="form-group">
                        <label for="edit-prod-unit">واحد:</label>
                        <input type="text" id="edit-prod-unit" class="clean-input" required>
                    </div>
                    <div class="form-group">
                        <label for="edit-prod-min">حد هشدار کمبود:</label>
                        <input type="number" step="0.01" min="0" id="edit-prod-min" class="clean-input" required>
                    </div>
                </div>
                <div class="form-group">
                    <label class="perm-check">
                        <input type="checkbox" id="edit-prod-active" checked>
                        <span>این کالا فعال باشد و در لیست فرمولاسیون نمایش داده شود</span>
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-soft" data-close-modal>انصراف</button>
                    <button type="submit" class="btn-action green">ذخیره تغییرات</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ==================== مودال ساخت و ویرایش کاربر ==================== -->
    <div id="modal-user" class="modal-backdrop hidden">
        <div class="modal-card modal-lg">
            <div class="modal-header">
                <h3 id="modal-user-title">تعریف کاربر جدید</h3>
                <button type="button" class="icon-btn" data-close-modal><i class="ri-close-line"></i></button>
            </div>
            <form id="user-form">
                <input type="hidden" id="user-id" value="">
                <div class="form-row-2">
                    <div class="form-group">
                        <label for="user-fullname">نام و نام خانوادگی:</label>
                        <input type="text" id="user-fullname" class="clean-input" required>
                    </div>
                    <div class="form-group">
                        <label for="user-username">نام کاربری (انگلیسی):</label>
                        <input type="text" id="user-username" class="clean-input" required>
                    </div>
                </div>
                <div class="form-row-2">
                    <div class="form-group">
                        <label for="user-password" id="user-pass-label">رمز عبور (حداقل ۴ کاراکتر):</label>
                        <input type="password" id="user-password" class="clean-input" placeholder="رمز عبور">
                    </div>
                    <div class="form-group">
                        <label for="user-role">نقش اصلی:</label>
                        <select id="user-role" class="clean-input">
                            <option value="planner">سفارش‌دهنده / جیره‌نویس</option>
                            <option value="operator">اپراتور انبار و تولید</option>
                            <option value="admin">مدیر کل</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>مجوزهای دقیق این کاربر:</label>
                    <div class="perms-grid">
                        <label class="perm-check"><input type="checkbox" id="perm-create_batch"> ثبت فرمول و سفارش تولید</label>
                        <label class="perm-check"><input type="checkbox" id="perm-execute_batch"> تایید اجرای تولید و کسر از انبار</label>
                        <label class="perm-check"><input type="checkbox" id="perm-manage_stock"> ورود بار و کسر دستی انبار</label>
                        <label class="perm-check"><input type="checkbox" id="perm-manage_products"> تعریف و ویرایش کالاها</label>
                        <label class="perm-check"><input type="checkbox" id="perm-view_reports"> مشاهده گزارشات و چاپ</label>
                        <label class="perm-check"><input type="checkbox" id="perm-view_audit"> مشاهده کاردکس و لاگ فعالیت‌ها</label>
                        <label class="perm-check"><input type="checkbox" id="perm-manage_settings"> تغییر درصد افت و تنظیمات</label>
                        <label class="perm-check"><input type="checkbox" id="perm-manage_users"> مدیریت کاربران و دسترسی‌ها</label>
                        <label class="perm-check"><input type="checkbox" id="perm-manage_updates"> بروزرسانی سامانه با فایل ZIP</label>
                    </div>
                </div>

                <div class="form-group" id="user-active-group">
                    <label class="perm-check">
                        <input type="checkbox" id="user-is-active" checked>
                        <span>حساب کاربری فعال باشد</span>
                    </label>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn-soft" data-close-modal>انصراف</button>
                    <button type="submit" class="btn-action green btn-lg">ذخیره کاربر</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ناحیه چاپ اختصاصی (فقط هنگام پرینت گزارش با کلاس body.is-printing-report فعال می‌شود) -->
    <div id="print-mount-node"></div>

    <script src="assets/js/app.js?v=<?php echo $verLabel; ?>"></script>
</body>
</html>
