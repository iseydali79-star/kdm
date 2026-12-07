<?php
require_once dirname(__DIR__) . '/includes/auth.php';

$user = require_auth();
$pdo = get_db();
$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $status   = $_GET['status'] ?? 'all';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo   = $_GET['date_to'] ?? '';
    $preset   = $_GET['preset'] ?? '';

    if ($preset === 'today') {
        $dateFrom = date('Y-m-d');
        $dateTo   = date('Y-m-d');
    } elseif ($preset === 'yesterday') {
        $d = date('Y-m-d', strtotime('-1 day'));
        $dateFrom = $d;
        $dateTo   = $d;
    } elseif ($preset === '7days') {
        $dateFrom = date('Y-m-d', strtotime('-6 days'));
        $dateTo   = date('Y-m-d');
    } elseif ($preset === '30days') {
        $dateFrom = date('Y-m-d', strtotime('-29 days'));
        $dateTo   = date('Y-m-d');
    }

    // پشتیبانی از تاریخ شمسی یا میلادی در ورودی فیلتر
    if ($dateFrom !== '' && strpos($dateFrom, '/') !== false) {
        $dateFrom = parse_jalali_to_mysql_date($dateFrom) ?? '';
    }
    if ($dateTo !== '' && strpos($dateTo, '/') !== false) {
        $dateTo = parse_jalali_to_mysql_date($dateTo) ?? '';
    }

    $where = [];
    $params = [];

    if (in_array($status, ['pending', 'executed', 'cancelled'], true)) {
        $where[] = "b.status = ?";
        $params[] = $status;
    }
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = "b.batch_date >= ?";
        $params[] = $dateFrom;
    }
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = "b.batch_date <= ?";
        $params[] = $dateTo;
    }

    $sql = "
        SELECT
            b.*,
            u1.full_name AS created_by_name,
            u2.full_name AS executed_by_name,
            u3.full_name AS cancelled_by_name
        FROM production_batches b
        LEFT JOIN users u1 ON u1.id = b.created_by
        LEFT JOIN users u2 ON u2.id = b.executed_by
        LEFT JOIN users u3 ON u3.id = b.cancelled_by
    ";
    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $sql .= " ORDER BY b.id DESC LIMIT 200";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $batches = $stmt->fetchAll();

    $batchIds = array_column($batches, 'id');
    $itemsByBatch = [];
    if (!empty($batchIds)) {
        $placeholders = implode(',', array_fill(0, count($batchIds), '?'));
        $itemStmt = $pdo->prepare("
            SELECT bi.*, p.current_stock AS live_stock, p.unit
            FROM batch_items bi
            LEFT JOIN products p ON p.id = bi.product_id
            WHERE bi.batch_id IN ($placeholders)
            ORDER BY bi.id ASC
        ");
        $itemStmt->execute($batchIds);
        foreach ($itemStmt->fetchAll() as $it) {
            $bid = (int)$it['batch_id'];
            $itemsByBatch[$bid][] = [
                'id'           => (int)$it['id'],
                'product_id'   => (int)$it['product_id'],
                'product_name' => $it['product_name_snapshot'],
                'quantity_kg'  => (float)$it['quantity_kg'],
                'live_stock'   => $it['live_stock'] !== null ? (float)$it['live_stock'] : 0.0,
                'unit'         => $it['unit'] ?? 'کیلوگرم',
            ];
        }
    }

    $summary = [
        'total_batches'    => 0,
        'pending_count'    => 0,
        'executed_count'   => 0,
        'cancelled_count'  => 0,
        'executed_input'   => 0.0,
        'executed_waste'   => 0.0,
        'executed_net_out' => 0.0,
    ];

    foreach ($batches as &$b) {
        $bid = (int)$b['id'];
        $b['id']               = $bid;
        $b['total_input_kg']   = (float)$b['total_input_kg'];
        $b['waste_percent']    = (float)$b['waste_percent'];
        $b['waste_kg']         = (float)$b['waste_kg'];
        $b['net_output_kg']    = (float)$b['net_output_kg'];
        $b['batch_date_jalali']= format_jalali_date($b['batch_date']);
        $b['created_jalali']   = format_jalali_datetime($b['created_at']);
        $b['executed_jalali']  = format_jalali_datetime($b['executed_at']);
        $b['cancelled_jalali'] = format_jalali_datetime($b['cancelled_at']);
        $b['items']            = $itemsByBatch[$bid] ?? [];

        $summary['total_batches']++;
        if ($b['status'] === 'pending') {
            $summary['pending_count']++;
        } elseif ($b['status'] === 'executed') {
            $summary['executed_count']++;
            $summary['executed_input']   += $b['total_input_kg'];
            $summary['executed_waste']   += $b['waste_kg'];
            $summary['executed_net_out'] += $b['net_output_kg'];
        } elseif ($b['status'] === 'cancelled') {
            $summary['cancelled_count']++;
        }
    }
    unset($b);

    json_response(true, 'لیست فرمول‌ها و بچ‌های تولید بارگذاری شد.', [
        'batches' => $batches,
        'summary' => $summary,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(false, 'متد درخواست معتبر نیست.', [], 405);
}
verify_csrf_token();
$body = read_json_body();

if ($action === 'create') {
    require_permission($user, 'create_batch');

    $title = trim((string)($body['title'] ?? ''));
    $notes = trim((string)($body['notes'] ?? ''));
    $items = $body['items'] ?? [];

    if (!is_array($items) || count($items) === 0) {
        json_response(false, 'حداقل یک ماده اولیه باید انتخاب و وزن آن وارد شود.', [], 422);
    }

    // تجمیع اقلام در صورت تکرار product_id و اعتبارسنجی وزن‌ها
    $cleanMap = [];
    foreach ($items as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $qty = isset($it['quantity_kg']) ? round((float)$it['quantity_kg'], 2) : 0.0;
        if ($pid <= 0 || $qty <= 0) {
            json_response(false, 'وزن همه اقلام انتخاب‌شده باید عددی مثبت و بزرگ‌تر از صفر باشد.', [], 422);
        }
        $cleanMap[$pid] = round(($cleanMap[$pid] ?? 0.0) + $qty, 2);
    }

    try {
        $pdo->beginTransaction();

        $settings = get_app_settings($pdo);
        $wastePercent = max(0.0, min(50.0, (float)$settings['default_waste_percent']));

        $pids = array_keys($cleanMap);
        $placeholders = implode(',', array_fill(0, count($pids), '?'));
        $stmtProd = $pdo->prepare("SELECT id, name, unit, current_stock, is_active FROM products WHERE id IN ($placeholders)");
        $stmtProd->execute($pids);
        $prodRows = [];
        foreach ($stmtProd->fetchAll() as $pr) {
            $prodRows[(int)$pr['id']] = $pr;
        }

        $shortages = [];
        $totalInput = 0.0;
        $validatedItems = [];

        foreach ($cleanMap as $pid => $qty) {
            if (!isset($prodRows[$pid]) || (int)$prodRows[$pid]['is_active'] !== 1) {
                $pdo->rollBack();
                json_response(false, 'یکی از محصولات انتخاب‌شده در انبار فعال نیست یا وجود ندارد.', [], 422);
            }
            $stock = (float)$prodRows[$pid]['current_stock'];
            if ($qty > $stock) {
                $diff = round($qty - $stock, 2);
                $shortages[] = sprintf('«%s» (کسری: %.2f %s)', $prodRows[$pid]['name'], $diff, $prodRows[$pid]['unit']);
            }
            $totalInput += $qty;
            $validatedItems[] = [
                'product_id'   => $pid,
                'product_name' => $prodRows[$pid]['name'],
                'quantity_kg'  => $qty,
            ];
        }

        if (!empty($shortages)) {
            $pdo->rollBack();
            json_response(false, 'موجودی انبار کافی نیست! اقلام دارای کسری: ' . implode(' ، ', $shortages), [], 422);
        }

        $totalInput = round($totalInput, 2);
        $wasteKg    = round($totalInput * ($wastePercent / 100.0), 2);
        $netOutput  = round($totalInput - $wasteKg, 2);

        $todayMySQL = date('Y-m-d');
        $todayJalali = format_jalali_date($todayMySQL);
        if ($title === '') {
            $title = 'فرمول تولید روز ' . $todayJalali;
        }

        $countTodayStmt = $pdo->prepare("SELECT COUNT(*) FROM production_batches WHERE batch_date = ?");
        $countTodayStmt->execute([$todayMySQL]);
        $seq = ((int)$countTodayStmt->fetchColumn()) + 1;
        $batchCode = 'B-' . str_replace('/', '', $todayJalali) . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT) . '-' . random_int(10, 99);

        $insBatch = $pdo->prepare("
            INSERT INTO production_batches
                (batch_code, title, batch_date, total_input_kg, waste_percent, waste_kg, net_output_kg, status, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)
        ");
        $insBatch->execute([
            $batchCode,
            mb_substr($title, 0, 175),
            $todayMySQL,
            $totalInput,
            $wastePercent,
            $wasteKg,
            $netOutput,
            $notes !== '' ? mb_substr($notes, 0, 495) : null,
            get_actor_db_user_id($pdo, $user),
        ]);
        $batchId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare("
            INSERT INTO batch_items (batch_id, product_id, product_name_snapshot, quantity_kg)
            VALUES (?, ?, ?, ?)
        ");
        foreach ($validatedItems as $vi) {
            $insItem->execute([$batchId, $vi['product_id'], $vi['product_name'], $vi['quantity_kg']]);
        }

        write_audit_log(
            $pdo,
            $user['id'],
            $user['full_name'],
            'batch_create',
            sprintf('ثبت فرمول جدید «%s» (کد %s) — ورودی: %.2f کیلوگرم | افت %.2f%% (%.2f ک‌گ) | خروجی خالص: %.2f کیلوگرم', $title, $batchCode, $totalInput, $wastePercent, $wasteKg, $netOutput)
        );

        $pdo->commit();
        json_response(true, "فرمول «{$title}» با موفقیت ثبت و به خط تولید ارسال شد.", [
            'batch_id'   => $batchId,
            'batch_code' => $batchCode,
        ], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در ثبت نهایی فرمول در دیتابیس.', [], 500);
    }
}

if ($action === 'execute') {
    require_permission($user, 'execute_batch');

    $batchId = (int)($body['batch_id'] ?? 0);
    if ($batchId <= 0) {
        json_response(false, 'شناسه فرمول معتبر نیست.', [], 422);
    }

    try {
        $pdo->beginTransaction();

        // قفل ردیف فرمول برای جلوگیری از اجرای همزمان دوبل
        $stmtB = $pdo->prepare("SELECT * FROM production_batches WHERE id = ? FOR UPDATE");
        $stmtB->execute([$batchId]);
        $batch = $stmtB->fetch();

        if (!$batch) {
            $pdo->rollBack();
            json_response(false, 'فرمول مورد نظر یافت نشد.', [], 404);
        }
        if ($batch['status'] !== 'pending') {
            $pdo->rollBack();
            json_response(false, 'این فرمول قبلاً اجرا یا لغو شده است و امکان اجرای مجدد ندارد.', [], 409);
        }

        $stmtItems = $pdo->prepare("SELECT product_id, product_name_snapshot, quantity_kg FROM batch_items WHERE batch_id = ? ORDER BY id ASC");
        $stmtItems->execute([$batchId]);
        $items = $stmtItems->fetchAll();

        if (empty($items)) {
            $pdo->rollBack();
            json_response(false, 'هیچ قلمی برای این فرمول ثبت نشده است.', [], 422);
        }

        // قفل کردن تمام کالاهای درگیر و بررسی موجودی لحظه‌ای
        $lockedProducts = [];
        $shortages = [];
        $stmtLockP = $pdo->prepare("SELECT id, name, unit, current_stock FROM products WHERE id = ? FOR UPDATE");

        foreach ($items as $it) {
            $pid = (int)$it['product_id'];
            $qty = (float)$it['quantity_kg'];
            $stmtLockP->execute([$pid]);
            $prod = $stmtLockP->fetch();
            if (!$prod) {
                $pdo->rollBack();
                json_response(false, "کالای «{$it['product_name_snapshot']}» در انبار یافت نشد.", [], 422);
            }
            $before = (float)$prod['current_stock'];
            if ($qty > $before) {
                $diff = round($qty - $before, 2);
                $shortages[] = sprintf('«%s» (موجودی: %.2f، نیاز: %.2f، کسری: %.2f %s)', $prod['name'], $before, $qty, $diff, $prod['unit']);
            }
            $lockedProducts[$pid] = $prod;
        }

        if (!empty($shortages)) {
            $pdo->rollBack();
            json_response(false, 'امکان تایید اجرا نیست؛ موجودی انبار کافی نیست: ' . implode(' ، ', $shortages), [], 422);
        }

        // کسر قطعی موجودی + ثبت کاردکس انبار برای تک‌تک اقلام
        $updProd = $pdo->prepare("UPDATE products SET current_stock = ? WHERE id = ?");
        $insLog  = $pdo->prepare("
            INSERT INTO stock_logs (product_id, change_type, change_amount, balance_before, balance_after, batch_id, note, user_id)
            VALUES (?, 'out_production', ?, ?, ?, ?, ?, ?)
        ");

        foreach ($items as $it) {
            $pid    = (int)$it['product_id'];
            $qty    = round((float)$it['quantity_kg'], 2);
            $before = (float)$lockedProducts[$pid]['current_stock'];
            $after  = round($before - $qty, 2);

            $updProd->execute([$after, $pid]);
            $insLog->execute([
                $pid,
                -$qty,
                $before,
                $after,
                $batchId,
                'مصرف تولید بابت ' . $batch['title'] . ' (' . $batch['batch_code'] . ')',
                get_actor_db_user_id($pdo, $user),
            ]);
            // بروزرسانی آرایه محلی برای اطمینان
            $lockedProducts[$pid]['current_stock'] = $after;
        }

        $updBatch = $pdo->prepare("
            UPDATE production_batches
            SET status = 'executed', executed_by = ?, executed_at = NOW()
            WHERE id = ?
        ");
        $updBatch->execute([get_actor_db_user_id($pdo, $user), $batchId]);

        write_audit_log(
            $pdo,
            $user['id'],
            $user['full_name'],
            'batch_execute',
            sprintf('تایید اجرای تولید «%s» (%s) و کسر قطعی %.2f کیلوگرم مواد اولیه از انبار (خروجی خالص: %.2f ک‌گ)', $batch['title'], $batch['batch_code'], (float)$batch['total_input_kg'], (float)$batch['net_output_kg'])
        );

        $pdo->commit();
        json_response(true, "تولید «{$batch['title']}» تایید و مقادیر با موفقیت از انبار کسر شدند.");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در تایید اجرا و کسر موجودی از انبار.', [], 500);
    }
}

if ($action === 'cancel') {
    if (!user_has_permission($user, 'create_batch') && !user_has_permission($user, 'execute_batch')) {
        json_response(false, 'شما مجوز لغو فرمول را ندارید.', [], 403);
    }
    $batchId = (int)($body['batch_id'] ?? 0);
    if ($batchId <= 0) {
        json_response(false, 'شناسه فرمول معتبر نیست.', [], 422);
    }

    try {
        $pdo->beginTransaction();
        $stmtB = $pdo->prepare("SELECT id, title, batch_code, status FROM production_batches WHERE id = ? FOR UPDATE");
        $stmtB->execute([$batchId]);
        $batch = $stmtB->fetch();
        if (!$batch) {
            $pdo->rollBack();
            json_response(false, 'فرمول یافت نشد.', [], 404);
        }
        if ($batch['status'] !== 'pending') {
            $pdo->rollBack();
            json_response(false, 'فقط فرمول‌های «در انتظار اجرا» قابل لغو هستند.', [], 409);
        }

        $upd = $pdo->prepare("UPDATE production_batches SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW() WHERE id = ?");
        $upd->execute([get_actor_db_user_id($pdo, $user), $batchId]);

        write_audit_log($pdo, $user['id'], $user['full_name'], 'batch_cancel', "لغو فرمول «{$batch['title']}» ({$batch['batch_code']})");

        $pdo->commit();
        json_response(true, "فرمول «{$batch['title']}» لغو شد.");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, 'خطا در لغو فرمول.', [], 500);
    }
}

json_response(false, 'عملیات درخواستی معتبر نیست.', [], 400);
