<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
// نصب بسته ZIP یعنی نوشتن فایل (و کد PHP) روی هاست؛ فقط حساب سازنده سامانه مجاز است
if (empty($user['is_creator'])) {
    json_response(false, 'بروزرسانی سامانه فقط توسط سازنده و پشتیبان سامانه انجام می‌شود.', [], 403);
}
$pdo = get_db();
$action = $_GET['action'] ?? 'history';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'history') {
    $settings = get_app_settings($pdo);
    $stmt = $pdo->query("SELECT id, user_name, description, created_at FROM audit_logs WHERE action_type = 'system_update' ORDER BY id DESC LIMIT 30");
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['id']             = (int)$r['id'];
        $r['created_jalali'] = format_jalali_datetime($r['created_at']);
    }
    unset($r);

    json_response(true, 'تاریخچه بروزرسانی‌ها بارگذاری شد.', [
        'app_version'         => $settings['app_version'] ?? APP_VERSION,
        'zip_extension_ready' => class_exists('ZipArchive'),
        'history'             => $rows,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $action !== 'install') {
    json_response(false, 'درخواست نامعتبر است.', [], 405);
}

verify_csrf_token();

if (!class_exists('ZipArchive')) {
    json_response(false, 'افزونه ZipArchive روی PHP این هاست فعال نیست. لطفاً از پشتیبانی هاست فعال‌سازی php-zip را درخواست کنید.', [], 500);
}

$providedKey = trim((string)($_POST['update_key'] ?? ''));
if (!defined('UPDATE_SECRET_KEY') || UPDATE_SECRET_KEY === '' || $providedKey === '' || !hash_equals(UPDATE_SECRET_KEY, $providedKey)) {
    json_response(false, 'کلید امنیتی بروزرسانی اشتباه است یا وارد نشده است.', [], 403);
}

if (empty($_FILES['update_zip']) || !is_array($_FILES['update_zip'])) {
    json_response(false, 'فایل بروزرسانی (.zip) انتخاب نشده است.', [], 422);
}

$file = $_FILES['update_zip'];
if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json_response(false, 'خطا در آپلود فایل بروزرسانی روی سرور (کد خطا: ' . (int)($file['error'] ?? -1) . ').', [], 422);
}

$origName = (string)($file['name'] ?? '');
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
if ($ext !== 'zip') {
    json_response(false, 'فقط فایل‌های فشرده با پسوند .zip مجاز هستند.', [], 422);
}

$maxBytes = 25 * 1024 * 1024; // 25MB
if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
    json_response(false, 'حجم فایل ZIP نامعتبر است یا بیش از ۲۵ مگابایت می‌باشد.', [], 422);
}

$zip = new ZipArchive();
$openResult = $zip->open($file['tmp_name']);
if ($openResult !== true) {
    json_response(false, 'فایل ZIP سالم نیست یا قابل باز کردن نمی‌باشد.', [], 422);
}

// فایل‌های حساس که هرگز نباید توسط بسته بروزرسانی بازنویسی شوند
$protectedPaths = [
    'config.php',
    '.htaccess',
    'includes/.htaccess',
    'database.sql',
];

$safeEntries = [];
$detectedVersion = '';

for ($i = 0; $i < $zip->numFiles; $i++) {
    $stat = $zip->statIndex($i);
    if (!$stat || !isset($stat['name'])) {
        continue;
    }
    $entryName = str_replace('\\', '/', $stat['name']);

    // جلوگیری از حمله Zip-Slip و مسیرهای غیرمجاز
    if (
        strpos($entryName, "\0") !== false
        || strpos($entryName, '../') !== false
        || strpos($entryName, '/..') !== false
        || $entryName === '..'
        || substr($entryName, 0, 1) === '/'
        || preg_match('/^[a-zA-Z]:/', $entryName)
    ) {
        $zip->close();
        json_response(false, 'فایل ZIP حاوی مسیر غیرایمن است و عملیات متوقف شد.', [], 400);
    }

    // نادیده گرفتن دایرکتوری‌ها
    if (substr($entryName, -1) === '/') {
        continue;
    }

    $lowerEntry = strtolower($entryName);
    if (in_array($lowerEntry, $protectedPaths, true)) {
        continue;
    }

    // خواندن نسخه جدید در صورت وجود فایل version.txt در بسته
    if ($lowerEntry === 'version.txt') {
        $vRaw = trim((string)$zip->getFromIndex($i));
        if ($vRaw !== '' && preg_match('/^[0-9]+(\.[0-9]+){1,2}$/', $vRaw)) {
            $detectedVersion = $vRaw;
        }
    }

    $safeEntries[] = [
        'index' => $i,
        'path'  => $entryName,
    ];
}

if (empty($safeEntries)) {
    $zip->close();
    json_response(false, 'هیچ فایل قابل نصبی داخل بسته ZIP یافت نشد.', [], 422);
}

$rootDir = dirname(__DIR__);
$extractedCount = 0;

foreach ($safeEntries as $item) {
    $targetPath = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $item['path']);
    $targetDir = dirname($targetPath);
    if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
        $zip->close();
        json_response(false, 'عدم دسترسی نوشتن برای ساخت پوشه روی هاست: ' . $item['path'], [], 500);
    }

    $stream = $zip->getStream($item['path']);
    if ($stream === false) {
        $zip->close();
        json_response(false, 'خطا در استخراج فایل از بسته ZIP: ' . $item['path'], [], 500);
    }
    $content = stream_get_contents($stream);
    fclose($stream);

    if ($content === false || @file_put_contents($targetPath, $content) === false) {
        $zip->close();
        json_response(false, 'خطا در نوشتن فایل روی هاست (مجوز Write را بررسی کنید): ' . $item['path'], [], 500);
    }
    $extractedCount++;
}

$zip->close();

// محاسبه و ثبت نسخه جدید در دیتابیس
$settings = get_app_settings($pdo);
$currentVer = $settings['app_version'] ?? APP_VERSION;
if ($detectedVersion !== '') {
    $newVersion = $detectedVersion;
} else {
    $parts = explode('.', $currentVer);
    if (count($parts) >= 2) {
        $parts[count($parts) - 1] = (string)((int)$parts[count($parts) - 1] + 1);
        $newVersion = implode('.', $parts);
    } else {
        $newVersion = '1.1.1';
    }
}

try {
    $pdo->beginTransaction();
    $upd = $pdo->prepare("
        INSERT INTO settings (setting_key, setting_value)
        VALUES ('app_version', ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $upd->execute([$newVersion]);

    write_audit_log(
        $pdo,
        $user['id'],
        $user['full_name'],
        'system_update',
        sprintf('نصب موفق بسته بروزرسانی «%s» — استخراج %d فایل و ارتقا به نسخه %s', $origName, $extractedCount, $newVersion)
    );
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

json_response(true, sprintf('بروزرسانی با موفقیت روی سرور انجام شد (%d فایل جایگزین گردید — نسخه %s). صفحه را یک‌بار رفرش کنید.', $extractedCount, $newVersion), [
    'extracted_count' => $extractedCount,
    'new_version'     => $newVersion,
]);
