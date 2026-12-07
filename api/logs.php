<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
require_permission($user, 'view_audit');
$pdo = get_db();

$productId = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
$type      = $_GET['type'] ?? 'all';
$dateFrom  = $_GET['date_from'] ?? '';
$dateTo    = $_GET['date_to'] ?? '';

if ($dateFrom !== '' && strpos($dateFrom, '/') !== false) {
    $dateFrom = parse_jalali_to_mysql_date($dateFrom) ?? '';
}
if ($dateTo !== '' && strpos($dateTo, '/') !== false) {
    $dateTo = parse_jalali_to_mysql_date($dateTo) ?? '';
}

$where = [];
$params = [];

if ($productId > 0) {
    $where[] = "sl.product_id = ?";
    $params[] = $productId;
}
if (in_array($type, ['opening', 'in', 'out_manual', 'out_production'], true)) {
    $where[] = "sl.change_type = ?";
    $params[] = $type;
}
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = "DATE(sl.created_at) >= ?";
    $params[] = $dateFrom;
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = "DATE(sl.created_at) <= ?";
    $params[] = $dateTo;
}

$sql = "
    SELECT
        sl.*,
        p.name AS product_name,
        p.unit AS product_unit,
        u.full_name AS user_name,
        u.role AS user_role,
        b.batch_code,
        b.title AS batch_title
    FROM stock_logs sl
    INNER JOIN products p ON p.id = sl.product_id
    INNER JOIN users u ON u.id = sl.user_id
    LEFT JOIN production_batches b ON b.id = sl.batch_id
";
if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY sl.id DESC LIMIT 300";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$stockLogs = $stmt->fetchAll();

foreach ($stockLogs as &$row) {
    $row['id']             = (int)$row['id'];
    $row['product_id']     = (int)$row['product_id'];
    $row['change_amount']  = (float)$row['change_amount'];
    $row['balance_before'] = (float)$row['balance_before'];
    $row['balance_after']  = (float)$row['balance_after'];
    $row['created_jalali'] = format_jalali_datetime($row['created_at']);
}
unset($row);

// لاگ فعالیت‌های عمومی سامانه
$auditStmt = $pdo->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 150");
$auditLogs = $auditStmt->fetchAll();
foreach ($auditLogs as &$al) {
    $al['id']             = (int)$al['id'];
    $al['created_jalali'] = format_jalali_datetime($al['created_at']);
}
unset($al);

// بررسی تطابق کاردکس با موجودی فعلی انبار
$reconcileRows = $pdo->query("
    SELECT
        p.id, p.name, p.current_stock,
        COALESCE(SUM(sl.change_amount), 0) AS ledger_sum
    FROM products p
    LEFT JOIN stock_logs sl ON sl.product_id = p.id
    GROUP BY p.id, p.name, p.current_stock
")->fetchAll();

$mismatches = [];
foreach ($reconcileRows as $rr) {
    $diff = round((float)$rr['current_stock'] - (float)$rr['ledger_sum'], 2);
    if (abs($diff) > 0.01) {
        $mismatches[] = [
            'product_id'    => (int)$rr['id'],
            'name'          => $rr['name'],
            'current_stock' => (float)$rr['current_stock'],
            'ledger_sum'    => (float)$rr['ledger_sum'],
            'diff'          => $diff,
        ];
    }
}

json_response(true, 'گزارش کاردکس و لاگ فعالیت‌ها بارگذاری شد.', [
    'stock_logs'   => $stockLogs,
    'audit_logs'   => $auditLogs,
    'cardex_ok'    => empty($mismatches),
    'mismatches'   => $mismatches,
]);
