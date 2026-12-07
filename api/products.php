<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
$pdo = get_db();
$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $includeInactive = isset($_GET['all']) && $_GET['all'] === '1';
    $sql = "SELECT id, name, unit, current_stock, min_stock, is_active, created_at, updated_at FROM products";
    if (!$includeInactive) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY is_active DESC, id ASC";
    $rows = $pdo->query($sql)->fetchAll();

    foreach ($rows as &$r) {
        $r['id']            = (int)$r['id'];
        $r['current_stock'] = (float)$r['current_stock'];
        $r['min_stock']     = (float)$r['min_stock'];
        $r['is_active']     = (int)$r['is_active'] === 1;
        $r['is_low']        = $r['current_stock'] <= $r['min_stock'];
        $r['updated_jalali']= format_jalali_datetime($r['updated_at']);
    }
    unset($r);

    json_response(true, 'لیست محصولات بارگذاری شد.', ['products' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'متد درخواست معتبر نیست.', [], 405);
}
verify_csrf_token();
$body = read_json_body();

if ($action === 'create') {
    require_permission($user, 'manage_products');

    $name = trim((string)($body['name'] ?? ''));
    $unit = trim((string)($body['unit'] ?? 'کیلوگرم'));
    if ($unit === '') $unit = 'کیلوگرم';
    $initialStock = isset($body['initial_stock']) ? (float)$body['initial_stock'] : 0.0;
    $minStock     = isset($body['min_stock']) ? (float)$body['min_stock'] : 500.0;

    if ($name === '' || mb_strlen($name) < 2) {
        json_response(false, 'لطفاً نام ماده اولیه / محصول را صحیح وارد کنید.', [], 422);
    }
    if ($initialStock < 0 || $minStock < 0) {
        json_response(false, 'موجودی اولیه و حد هشدار نمی‌توانند منفی باشند.', [], 422);
    }

    try {
        $pdo->beginTransaction();

        $check = $pdo->prepare("SELECT id FROM products WHERE name = ? LIMIT 1");
        $check->execute([$name]);
        if ($check->fetch()) {
            $pdo->rollBack();
            json_response(false, 'محصولی با این نام قبلاً در انبار ثبت شده است.', [], 409);
        }

        $ins = $pdo->prepare("
            INSERT INTO products (name, unit, current_stock, min_stock, is_active, created_by)
            VALUES (?, ?, ?, ?, 1, ?)
        ");
        $ins->execute([$name, $unit, $initialStock, $minStock, $user['id'] > 0 ? $user['id'] : null]);
        $productId = (int)$pdo->lastInsertId();

        if ($initialStock > 0) {
            $log = $pdo->prepare("
                INSERT INTO stock_logs (product_id, change_type, change_amount, balance_before, balance_after, batch_id, note, user_id)
                VALUES (?, 'opening', ?, 0.00, ?, NULL, 'موجودی اولیه هنگام تعریف محصول', ?)
            ");
            $log->execute([$productId, $initialStock, $initialStock, get_actor_db_user_id($pdo, $user)]);
        }

        write_audit_log(
            $pdo,
            $user['id'],
            $user['full_name'],
            'product_create',
            sprintf('تعریف محصول جدید «%s» با موجودی اولیه %.2f %s و حد هشدار %.2f', $name, $initialStock, $unit, $minStock)
        );

        $pdo->commit();
        json_response(true, "محصول «{$name}» با موفقیت ثبت شد.", ['product_id' => $productId], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ثبت محصول جدید در دیتابیس.', [], 500);
    }
}

if ($action === 'update') {
    require_permission($user, 'manage_products');

    $id       = (int)($body['id'] ?? 0);
    $name     = trim((string)($body['name'] ?? ''));
    $unit     = trim((string)($body['unit'] ?? 'کیلوگرم'));
    $minStock = isset($body['min_stock']) ? (float)$body['min_stock'] : 500.0;
    $isActive = isset($body['is_active']) ? ((bool)$body['is_active'] ? 1 : 0) : 1;

    if ($id <= 0 || $name === '' || $minStock < 0) {
        json_response(false, 'اطلاعات ویرایش محصول ناقص یا نامعتبر است.', [], 422);
    }
    if ($unit === '') $unit = 'کیلوگرم';

    try {
        $pdo->beginTransaction();

        $dup = $pdo->prepare("SELECT id FROM products WHERE name = ? AND id <> ? LIMIT 1");
        $dup->execute([$name, $id]);
        if ($dup->fetch()) {
            $pdo->rollBack();
            json_response(false, 'محصول دیگری با این نام وجود دارد.', [], 409);
        }

        $upd = $pdo->prepare("UPDATE products SET name = ?, unit = ?, min_stock = ?, is_active = ? WHERE id = ?");
        $upd->execute([$name, $unit, $minStock, $isActive, $id]);

        write_audit_log(
            $pdo,
            $user['id'],
            $user['full_name'],
            'product_update',
            sprintf('ویرایش مشخصات محصول #%d («%s» — حد هشدار: %.2f — وضعیت: %s)', $id, $name, $minStock, $isActive ? 'فعال' : 'غیرفعال')
        );

        $pdo->commit();
        json_response(true, 'مشخصات محصول با موفقیت بروزرسانی شد.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ویرایش مشخصات محصول.', [], 500);
    }
}

if ($action === 'adjust_stock') {
    require_permission($user, 'manage_stock');

    $productId = (int)($body['product_id'] ?? 0);
    $direction = (string)($body['direction'] ?? ''); // 'in' or 'out_manual'
    $amount    = isset($body['amount']) ? (float)$body['amount'] : 0.0;
    $note      = trim((string)($body['note'] ?? ''));

    if ($productId <= 0) {
        json_response(false, 'لطفاً محصول مورد نظر را انتخاب کنید.', [], 422);
    }
    if (!in_array($direction, ['in', 'out_manual'], true)) {
        json_response(false, 'نوع عملیات انبار معتبر نیست.', [], 422);
    }
    if ($amount <= 0) {
        json_response(false, 'مقدار وزن باید بزرگ‌تر از صفر باشد.', [], 422);
    }
    if ($note === '') {
        json_response(false, 'لطفاً توضیح کوتاه برای ثبت در کاردکس انبار وارد کنید.', [], 422);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT id, name, unit, current_stock FROM products WHERE id = ? FOR UPDATE");
        $stmt->execute([$productId]);
        $prod = $stmt->fetch();

        if (!$prod) {
            $pdo->rollBack();
            json_response(false, 'محصول انتخاب‌شده در انبار یافت نشد.', [], 404);
        }

        $before = (float)$prod['current_stock'];
        $signedChange = ($direction === 'in') ? $amount : -$amount;
        $after = round($before + $signedChange, 2);

        if ($after < 0) {
            $pdo->rollBack();
            json_response(false, sprintf(
                'موجودی «%s» کافی نیست! موجودی فعلی %.2f %s است و نمی‌توان %.2f %s کسر کرد.',
                $prod['name'], $before, $prod['unit'], $amount, $prod['unit']
            ), [], 422);
        }

        $upd = $pdo->prepare("UPDATE products SET current_stock = ? WHERE id = ?");
        $upd->execute([$after, $productId]);

        $log = $pdo->prepare("
            INSERT INTO stock_logs (product_id, change_type, change_amount, balance_before, balance_after, batch_id, note, user_id)
            VALUES (?, ?, ?, ?, ?, NULL, ?, ?)
        ");
        $log->execute([$productId, $direction, $signedChange, $before, $after, mb_substr($note, 0, 250), get_actor_db_user_id($pdo, $user)]);

        $actionLabel = ($direction === 'in') ? 'ورود بار به انبار' : 'کسر دستی از انبار';
        write_audit_log(
            $pdo,
            $user['id'],
            $user['full_name'],
            $direction === 'in' ? 'stock_in' : 'stock_out_manual',
            sprintf('%s برای «%s»: %.2f %s (قبل: %.2f ← بعد: %.2f) | توضیح: %s', $actionLabel, $prod['name'], $amount, $prod['unit'], $before, $after, $note)
        );

        $pdo->commit();
        json_response(true, sprintf('%s برای «%s» با موفقیت ثبت شد. موجودی جدید: %.2f %s', $actionLabel, $prod['name'], $after, $prod['unit']), [
            'product_id'    => $productId,
            'balance_after' => $after,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ثبت تراکنش انبار.', [], 500);
    }
}

json_response(false, 'عملیات درخواستی معتبر نیست.', [], 400);
