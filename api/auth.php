<?php
require_once dirname(__DIR__) . '/includes/auth.php';

start_secure_session();
$action = $_GET['action'] ?? '';

if ($action === 'me') {
    $user = get_authenticated_user();
    if (!$user) {
        json_response(false, 'کاربر وارد نشده است.', [
            'authenticated' => false,
            'csrf_token'    => get_csrf_token(),
        ], 200);
    }
    $pdo = get_db();
    $settings = get_app_settings($pdo);
    $isLockedForUser = !empty($settings['system_locked']) && empty($user['is_creator']);

    json_response(true, 'نشست فعال است.', [
        'authenticated' => true,
        'user'          => $user,
        'settings'      => $settings,
        'system_locked' => $isLockedForUser,
        'support_phone' => defined('SUPPORT_PHONE') ? SUPPORT_PHONE : '09383717694',
        'csrf_token'    => get_csrf_token(),
        'today_jalali'  => format_jalali_date(date('Y-m-d')),
        'today_mysql'   => date('Y-m-d'),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'متد درخواست معتبر نیست.', [], 405);
}

verify_csrf_token();

if ($action === 'login') {
    $body = read_json_body();
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');

    if ($username === '' || $password === '') {
        json_response(false, 'لطفاً نام کاربری و رمز عبور را کامل وارد کنید.', [], 422);
    }

    $pdo = get_db();

    // بررسی ورود سازنده سامانه (۱۰۰٪ سمت سرور با password_verify و مخفی از لیست کاربران مشتری)
    if (
        defined('CREATOR_USERNAME') && defined('CREATOR_PASSWORD_HASH')
        && hash_equals(CREATOR_USERNAME, $username)
        && password_verify($password, CREATOR_PASSWORD_HASH)
    ) {
        session_regenerate_id(true);
        $_SESSION['is_creator'] = true;
        $_SESSION['user_id']    = 0;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $creatorName = defined('CREATOR_FULL_NAME') ? CREATOR_FULL_NAME : 'سازنده سامانه';
        write_audit_log($pdo, null, $creatorName, 'creator_login', 'ورود سازنده و پشتیبان فنی به سامانه');

        $safeCreator = get_authenticated_user();
        $settings = get_app_settings($pdo);

        json_response(true, 'خوش آمدید، ' . $creatorName, [
            'user'          => $safeCreator,
            'settings'      => $settings,
            'system_locked' => false,
            'support_phone' => defined('SUPPORT_PHONE') ? SUPPORT_PHONE : '09383717694',
            'csrf_token'    => $_SESSION['csrf_token'],
            'today_jalali'  => format_jalali_date(date('Y-m-d')),
            'today_mysql'   => date('Y-m-d'),
        ]);
    }

    $stmt = $pdo->prepare("SELECT id, full_name, username, password_hash, role, permissions_json, is_active FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        json_response(false, 'نام کاربری یا رمز عبور اشتباه است.', [], 401);
    }

    if ((int)$user['is_active'] !== 1) {
        json_response(false, 'حساب کاربری شما غیرفعال شده است. با مدیر کل تماس بگیرید.', [], 403);
    }

    session_regenerate_id(true);
    $_SESSION['is_creator'] = false;
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    write_audit_log($pdo, (int)$user['id'], $user['full_name'], 'login', 'ورود موفق به سامانه');

    $safeUser = [
        'id'          => (int)$user['id'],
        'full_name'   => $user['full_name'],
        'username'    => $user['username'],
        'role'        => $user['role'],
        'is_creator'  => false,
        'is_active'   => true,
        'permissions' => normalize_permissions($user['role'], $user['permissions_json']),
    ];
    $settings = get_app_settings($pdo);
    $isLocked = !empty($settings['system_locked']);

    json_response(true, 'خوش آمدید، ' . $user['full_name'], [
        'user'          => $safeUser,
        'settings'      => $settings,
        'system_locked' => $isLocked,
        'support_phone' => defined('SUPPORT_PHONE') ? SUPPORT_PHONE : '09383717694',
        'csrf_token'    => $_SESSION['csrf_token'],
        'today_jalali'  => format_jalali_date(date('Y-m-d')),
        'today_mysql'   => date('Y-m-d'),
    ]);
}

if ($action === 'logout') {
    $user = get_authenticated_user();
    if ($user) {
        $pdo = get_db();
        write_audit_log($pdo, $user['id'], $user['full_name'], 'logout', 'خروج از سامانه');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    json_response(true, 'با موفقیت از سامانه خارج شدید.');
}

json_response(false, 'عملیات درخواستی معتبر نیست.', [], 400);
