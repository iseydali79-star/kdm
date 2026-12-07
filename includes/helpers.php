<?php

// در صورت غیرفعال بودن افزونه mbstring روی هاست، جایگزین ساده برای توابع مورد نیاز
if (!function_exists('mb_substr')) {
    function mb_substr(string $str, int $start, ?int $length = null, ?string $encoding = null): string {
        $chars = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return implode('', $length === null ? array_slice($chars, $start) : array_slice($chars, $start, $length));
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $str, ?string $encoding = null): int {
        $chars = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY);
        return $chars ? count($chars) : 0;
    }
}

function json_response(bool $success, string $message, array $data = [], int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
    ], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        json_response(false, 'ساختار داده ارسالی (JSON) معتبر نیست.', [], 400);
    }
    return $decoded;
}

function default_permissions_for_role(string $role): array {
    switch ($role) {
        case 'creator':
        case 'admin':
            return [
                'create_batch'    => true,
                'execute_batch'   => true,
                'manage_stock'    => true,
                'manage_products' => true,
                'view_reports'    => true,
                'view_audit'      => true,
                'manage_settings' => true,
                'manage_users'    => true,
                'manage_updates'  => true,
            ];
        case 'planner':
            return [
                'create_batch'    => true,
                'execute_batch'   => false,
                'manage_stock'    => false,
                'manage_products' => false,
                'view_reports'    => true,
                'view_audit'      => false,
                'manage_settings' => false,
                'manage_users'    => false,
                'manage_updates'  => false,
            ];
        case 'operator':
        default:
            return [
                'create_batch'    => false,
                'execute_batch'   => true,
                'manage_stock'    => true,
                'manage_products' => true,
                'view_reports'    => true,
                'view_audit'      => false,
                'manage_settings' => false,
                'manage_users'    => false,
                'manage_updates'  => false,
            ];
    }
}

function normalize_permissions(string $role, $rawJsonOrArray): array {
    $defaults = default_permissions_for_role($role);
    $parsed = is_array($rawJsonOrArray)
        ? $rawJsonOrArray
        : (is_string($rawJsonOrArray) ? json_decode($rawJsonOrArray, true) : []);
    if (!is_array($parsed)) {
        $parsed = [];
    }
    $out = [];
    foreach ($defaults as $key => $defVal) {
        $out[$key] = array_key_exists($key, $parsed) ? (bool)$parsed[$key] : $defVal;
    }
    return $out;
}

function gregorian_to_jalali(int $gy, int $gm, int $gd): array {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return [$jy, $jm, $jd];
}

function jalali_to_gregorian(int $jy, int $jm, int $jd): array {
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $days--;
        $gy += 100 * intdiv($days, 36524);
        $days %= 36524;
        if ($days >= 365) {
            $days++;
        }
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    $gd = $days + 1;
    $isLeap = (($gy % 4 === 0 && $gy % 100 !== 0) || ($gy % 400 === 0));
    $sal_a = [0, 31, $isLeap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    $gm = 1;
    for ($i = 1; $i <= 12; $i++) {
        if ($gd <= $sal_a[$i]) {
            $gm = $i;
            break;
        }
        $gd -= $sal_a[$i];
    }
    return [$gy, $gm, $gd];
}

function format_jalali_date(?string $mysqlDate): string {
    if (!$mysqlDate) return '---';
    $datePart = substr($mysqlDate, 0, 10);
    $parts = explode('-', $datePart);
    if (count($parts) !== 3) return $mysqlDate;
    [$jy, $jm, $jd] = gregorian_to_jalali((int)$parts[0], (int)$parts[1], (int)$parts[2]);
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

function format_jalali_datetime(?string $mysqlDateTime): string {
    if (!$mysqlDateTime) return '---';
    $jDate = format_jalali_date($mysqlDateTime);
    $timePart = strlen($mysqlDateTime) >= 16 ? substr($mysqlDateTime, 11, 5) : '';
    return $timePart ? ($jDate . ' - ' . $timePart) : $jDate;
}

function parse_jalali_to_mysql_date(?string $jStr): ?string {
    if (!$jStr) return null;
    $clean = str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','-'], ['0','1','2','3','4','5','6','7','8','9','/'], trim($jStr));
    $parts = explode('/', $clean);
    if (count($parts) !== 3) return null;
    $jy = (int)$parts[0];
    $jm = (int)$parts[1];
    $jd = (int)$parts[2];
    if ($jy < 1300 || $jy > 1500 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) return null;
    [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

function write_audit_log(PDO $pdo, ?int $userId, string $userName, string $actionType, string $description): void {
    $dbUserId = ($userId !== null && $userId > 0) ? $userId : null;
    $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, user_name, action_type, description) VALUES (?, ?, ?, ?)");
    $stmt->execute([$dbUserId, $userName, $actionType, mb_substr($description, 0, 495)]);
}

function get_actor_db_user_id(PDO $pdo, array $user): int {
    if (!empty($user['id']) && (int)$user['id'] > 0) {
        return (int)$user['id'];
    }
    $id = (int)$pdo->query("SELECT id FROM users ORDER BY id ASC LIMIT 1")->fetchColumn();
    return $id > 0 ? $id : 1;
}

function get_app_settings(PDO $pdo): array {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    $rows = $stmt->fetchAll();
    $map = [
        'company_name'          => 'سامانه مدیریت تولید و انبار خوراک دام',
        'default_waste_percent' => 2.0,
        'system_locked'         => false,
        'app_version'           => defined('APP_VERSION') ? APP_VERSION : '1.1.0',
    ];
    foreach ($rows as $r) {
        if ($r['setting_key'] === 'default_waste_percent') {
            $map['default_waste_percent'] = (float)$r['setting_value'];
        } elseif ($r['setting_key'] === 'system_locked') {
            $map['system_locked'] = ($r['setting_value'] === '1' || $r['setting_value'] === 'true');
        } else {
            $map[$r['setting_key']] = $r['setting_value'];
        }
    }
    return $map;
}
