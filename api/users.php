<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
require_permission($user, 'manage_users');
$pdo = get_db();
$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $rows = $pdo->query("SELECT id, full_name, username, role, permissions_json, is_active, created_at FROM users ORDER BY id ASC")->fetchAll();
    foreach ($rows as &$r) {
        $r['id']             = (int)$r['id'];
        $r['is_active']      = (int)$r['is_active'] === 1;
        $r['permissions']    = normalize_permissions($r['role'], $r['permissions_json']);
        $r['created_jalali'] = format_jalali_datetime($r['created_at']);
        unset($r['permissions_json']);
    }
    unset($r);
    json_response(true, 'لیست کاربران بارگذاری شد.', ['users' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'متد درخواست معتبر نیست.', [], 405);
}
verify_csrf_token();
$body = read_json_body();

if ($action === 'create') {
    $fullName = trim((string)($body['full_name'] ?? ''));
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    $role     = (string)($body['role'] ?? 'operator');
    $permsIn  = $body['permissions'] ?? [];

    if ($fullName === '' || $username === '' || strlen($password) < 4) {
        json_response(false, 'نام کامل، نام کاربری و رمز عبور (حداقل ۴ کاراکتر) الزامی است.', [], 422);
    }
    if (defined('CREATOR_USERNAME') && strcasecmp($username, CREATOR_USERNAME) === 0) {
        json_response(false, 'این نام کاربری رزرو شده است و قابل استفاده نیست.', [], 422);
    }
    if (!in_array($role, ['admin', 'planner', 'operator'], true)) {
        json_response(false, 'نقش کاربری انتخاب‌شده معتبر نیست.', [], 422);
    }

    $perms = normalize_permissions($role, $permsIn);
    $hash = password_hash($password, PASSWORD_DEFAULT);

    try {
        $pdo->beginTransaction();
        $dup = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $dup->execute([$username]);
        if ($dup->fetch()) {
            $pdo->rollBack();
            json_response(false, 'این نام کاربری قبلاً استفاده شده است.', [], 409);
        }

        $ins = $pdo->prepare("
            INSERT INTO users (full_name, username, password_hash, role, permissions_json, is_active)
            VALUES (?, ?, ?, ?, ?, 1)
        ");
        $ins->execute([$fullName, $username, $hash, $role, json_encode($perms, JSON_UNESCAPED_UNICODE)]);
        $newId = (int)$pdo->lastInsertId();

        write_audit_log($pdo, $user['id'], $user['full_name'], 'user_create', "ایجاد کاربر جدید «{$fullName}» ({$username}) با نقش {$role}");

        $pdo->commit();
        json_response(true, "کاربر «{$fullName}» با موفقیت ساخته شد.", ['user_id' => $newId], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ایجاد کاربر جدید.', [], 500);
    }
}

if ($action === 'update') {
    $targetId = (int)($body['id'] ?? 0);
    $fullName = trim((string)($body['full_name'] ?? ''));
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    $role     = (string)($body['role'] ?? 'operator');
    $isActive = isset($body['is_active']) ? ((bool)$body['is_active'] ? 1 : 0) : 1;
    $permsIn  = $body['permissions'] ?? [];

    if ($targetId <= 0 || $fullName === '' || $username === '') {
        json_response(false, 'اطلاعات ویرایش کاربر ناقص است.', [], 422);
    }
    if (defined('CREATOR_USERNAME') && strcasecmp($username, CREATOR_USERNAME) === 0) {
        json_response(false, 'این نام کاربری رزرو شده است و قابل استفاده نیست.', [], 422);
    }
    if (!in_array($role, ['admin', 'planner', 'operator'], true)) {
        json_response(false, 'نقش کاربری معتبر نیست.', [], 422);
    }
    if ($password !== '' && strlen($password) < 4) {
        json_response(false, 'رمز عبور جدید باید حداقل ۴ کاراکتر باشد.', [], 422);
    }
    if ($targetId === $user['id'] && $isActive === 0) {
        json_response(false, 'نمی‌توانید حساب کاربری فعالِ خودتان را غیرفعال کنید.', [], 422);
    }

    $perms = normalize_permissions($role, $permsIn);

    try {
        $pdo->beginTransaction();

        // جلوگیری از حذف آخرین مدیر فعال
        if ($role !== 'admin' || $isActive === 0) {
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?");
            $cntStmt->execute([$targetId]);
            if ((int)$cntStmt->fetchColumn() === 0) {
                $pdo->rollBack();
                json_response(false, 'حداقل یک مدیر کل فعال باید در سامانه باقی بماند.', [], 422);
            }
        }

        $dup = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1");
        $dup->execute([$username, $targetId]);
        if ($dup->fetch()) {
            $pdo->rollBack();
            json_response(false, 'نام کاربری تکراری است.', [], 409);
        }

        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE users SET full_name = ?, username = ?, password_hash = ?, role = ?, permissions_json = ?, is_active = ? WHERE id = ?");
            $upd->execute([$fullName, $username, $hash, $role, json_encode($perms, JSON_UNESCAPED_UNICODE), $isActive, $targetId]);
        } else {
            $upd = $pdo->prepare("UPDATE users SET full_name = ?, username = ?, role = ?, permissions_json = ?, is_active = ? WHERE id = ?");
            $upd->execute([$fullName, $username, $role, json_encode($perms, JSON_UNESCAPED_UNICODE), $isActive, $targetId]);
        }

        write_audit_log($pdo, $user['id'], $user['full_name'], 'user_update', "ویرایش کاربر «{$fullName}» ({$username}) — نقش: {$role} — وضعیت: " . ($isActive ? 'فعال' : 'غیرفعال'));

        $pdo->commit();
        json_response(true, "اطلاعات و دسترسی‌های «{$fullName}» بروزرسانی شد.");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ویرایش اطلاعات کاربر.', [], 500);
    }
}

json_response(false, 'عملیات درخواستی معتبر نیست.', [], 400);
