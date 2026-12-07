<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
$pdo = get_db();
$action = $_GET['action'] ?? 'general';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_response(true, 'تنظیمات بارگذاری شد.', ['settings' => get_app_settings($pdo)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'متد درخواست معتبر نیست.', [], 405);
}

verify_csrf_token();
$body = read_json_body();

// کنترل قفل سراسری سامانه مشتری — منحصراً در اختیار حساب سازنده
if ($action === 'toggle_lock') {
    if (empty($user['is_creator'])) {
        json_response(false, 'فقط سازنده سامانه مجاز به تغییر وضعیت قفل سراسری است.', [], 403);
    }

    $lock = !empty($body['locked']) ? '1' : '0';
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            INSERT INTO settings (setting_key, setting_value)
            VALUES ('system_locked', ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([$lock]);

        $msg = ($lock === '1')
            ? 'قفل سراسری سامانه مشتری فعال شد (دسترسی تمام کاربران مشتری مسدود گردید)'
            : 'قفل سراسری سامانه مشتری برداشته شد و دسترسی کاربران آزاد گردید';
        write_audit_log($pdo, null, $user['full_name'], 'system_lock_toggle', $msg);

        $pdo->commit();
        json_response(true, $msg, [
            'settings' => get_app_settings($pdo),
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در تغییر وضعیت قفل سراسری سامانه.', [], 500);
    }
}

require_permission($user, 'manage_settings');

$companyName  = trim((string)($body['company_name'] ?? ''));
$wastePercent = isset($body['default_waste_percent']) ? (float)$body['default_waste_percent'] : -1;

if ($companyName === '') {
    json_response(false, 'نام مجموعه / کارخانه نمی‌تواند خالی باشد.', [], 422);
}
if ($wastePercent < 0 || $wastePercent > 50) {
    json_response(false, 'درصد افت تولید باید عددی بین ۰ تا ۵۰ درصد باشد.', [], 422);
}

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("
        INSERT INTO settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute(['company_name', mb_substr($companyName, 0, 180)]);
    $stmt->execute(['default_waste_percent', (string)round($wastePercent, 2)]);

    write_audit_log(
        $pdo,
        $user['id'],
        $user['full_name'],
        'settings_update',
        sprintf('تغییر تنظیمات سامانه — نام مجموعه: «%s» | درصد افت تولید: %.2f%%', $companyName, $wastePercent)
    );

    $pdo->commit();
    json_response(true, 'تنظیمات با موفقیت در دیتابیس ذخیره شد.', [
        'settings' => get_app_settings($pdo),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(false, 'خطا در ذخیره تنظیمات.', [], 500);
}
