<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

function start_secure_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function get_csrf_token(): string {
    start_secure_session();
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(): void {
    start_secure_session();
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!$sessionToken || !$headerToken || !hash_equals($sessionToken, $headerToken)) {
        json_response(false, 'نشست امنیتی منقضی شده یا توکن CSRF نامعتبر است. لطفاً صفحه را رفرش کنید.', [], 403);
    }
}

function get_authenticated_user(): ?array {
    start_secure_session();

    if (!empty($_SESSION['is_creator']) && $_SESSION['is_creator'] === true) {
        return [
            'id'          => 0,
            'full_name'   => defined('CREATOR_FULL_NAME') ? CREATOR_FULL_NAME : 'سازنده سامانه',
            'username'    => defined('CREATOR_USERNAME') ? CREATOR_USERNAME : 'mohsen',
            'role'        => 'creator',
            'is_creator'  => true,
            'is_active'   => true,
            'permissions' => default_permissions_for_role('creator'),
        ];
    }

    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $pdo = get_db();
    $stmt = $pdo->prepare("SELECT id, full_name, username, role, permissions_json, is_active FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || (int)$user['is_active'] !== 1) {
        $_SESSION = [];
        return null;
    }
    $user['id']          = (int)$user['id'];
    $user['is_creator']  = false;
    $user['is_active']   = (bool)$user['is_active'];
    $user['permissions'] = normalize_permissions($user['role'], $user['permissions_json']);
    unset($user['permissions_json']);
    return $user;
}

function require_auth(): array {
    $user = get_authenticated_user();
    if (!$user) {
        json_response(false, 'لطفاً ابتدا وارد حساب کاربری خود شوید.', ['auth_required' => true], 401);
    }

    // اعمال قفل سراسری سمت سرور برای تمام کاربران غیر از سازنده
    if (empty($user['is_creator'])) {
        $pdo = get_db();
        $settings = get_app_settings($pdo);
        if (!empty($settings['system_locked'])) {
            json_response(false, 'سامانه شما قفل شده با پشتیبانی تماس بگیرید', [
                'system_locked' => true,
                'support_phone' => defined('SUPPORT_PHONE') ? SUPPORT_PHONE : '09383717694',
            ], 423);
        }
    }

    return $user;
}

function user_has_permission(array $user, string $perm): bool {
    if (!empty($user['is_creator']) || $user['role'] === 'admin') {
        return true;
    }
    return !empty($user['permissions'][$perm]);
}

function require_permission(array $user, string $perm): void {
    if (!user_has_permission($user, $perm)) {
        json_response(false, 'شما مجوز انجام این عملیات را ندارید.', [], 403);
    }
}
