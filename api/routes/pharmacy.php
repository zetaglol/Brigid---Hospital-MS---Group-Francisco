<?php

/**
 * Pharmacy (FR-24 to FR-28)
 * Owner: Vincent (pharmacy screens). Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 11
 *   GET    /api/v1/medicines?low_stock=1                List medicines, low-stock filter  [Pharmacist, Doctor]
 *   POST   /api/v1/medicines                            Add a medicine  [Pharmacist]
 *   PATCH  /api/v1/medicines/{id}                       Edit a medicine  [Pharmacist]
 *   POST   /api/v1/medicines/{id}/stock-movements       Record a delivery batch or correction  [Pharmacist]
 *   GET    /api/v1/medicine-batches?expiring_within=30  Batches expiring soon  [Pharmacist]
 *   GET    /api/v1/prescriptions?status=pending         Prescriptions to dispense  [Pharmacist]
 *   PATCH  /api/v1/prescriptions/{id}/status            Dispense; adds medicine lines to the invoice  [Pharmacist]
 *
 * Stock lives per batch (medicine_batches), every change also writes a stock_movements row so theres
 * a history of who added/removed what. Expired batches dont count as stock
 */

function medicineValues(Request $req)
{
    return [workspaceText($req, 'name', 100), workspaceText($req, 'dosage_form', 40),
        workspaceText($req, 'strength', 40), workspacePrice($req, 'unit_price'),
        workspaceInt($req, 'reorder_level', 0, 4294967295)];
}

// Medicines + their stock = sum of all unexpired batches. FR-26 low stock = stock below reorder_level
function medicineStockQuery()
{
    return 'SELECT m.*, COALESCE(s.stock, 0) AS stock FROM medicines m
        LEFT JOIN (SELECT medicine_id, SUM(qty_on_hand) AS stock FROM medicine_batches
            WHERE expiry_date >= CURRENT_DATE GROUP BY medicine_id) s ON s.medicine_id = m.id';
}

$router->get('/medicines', function (Request $req) {
    $low = workspaceQueryChoice($req, 'low_stock', ['0', '1'], '0');
    return DB::all(medicineStockQuery() . " WHERE m.is_active = 1
        AND (? = '0' OR COALESCE(s.stock, 0) < m.reorder_level) ORDER BY m.name, m.id", [$low]);
}, roles: ['pharmacist', 'doctor']);

$router->post('/medicines', function (Request $req) {
    $req->body += ['reorder_level' => 0];
    Response::created(['id' => DB::insert('INSERT INTO medicines (name, dosage_form, strength, unit_price, reorder_level)
        VALUES (?, ?, ?, ?, ?)', medicineValues($req))]);
}, roles: ['pharmacist']);

$router->patch('/medicines/{id}', function (Request $req) {
    $id = $req->id();
    return DB::transaction(function () use ($req, $id) {
        $medicine = DB::one('SELECT * FROM medicines WHERE id = ? FOR UPDATE', [$id]);
        if (!$medicine) {
            throw ApiError::notFound('Medicine not found.');
        }
        $req->body += $medicine;
        $active = $req->input('is_active');
        if (!in_array($active, [true, false, 0, 1, '0', '1'], true)) {
            throw ApiError::validation(['is_active' => 'Enter true or false.']);
        }
        DB::run('UPDATE medicines SET name = ?, dosage_form = ?, strength = ?, unit_price = ?, reorder_level = ?,
            is_active = ? WHERE id = ?', array_merge(medicineValues($req), [(int) $active, $id]));
        return ['id' => $id];
    });
}, roles: ['pharmacist']);

// FR-25 delivery = new batch with a positive qty. correction = +/- on an existing batch (ex. broken bottle -1),
// cant go below 0
$router->post('/medicines/{id}/stock-movements', function (Request $req) {
    $medicine = $req->id();
    $reason = workspaceChoice($req, 'reason', ['delivery', 'correction']);
    $delta = workspaceInt($req, 'change_qty', $reason === 'delivery' ? 1 : -2147483647, 2147483647);
    if ($delta === 0) {
        throw ApiError::validation(['change_qty' => 'Enter a nonzero change in stock.']);
    }
    $result = DB::transaction(function () use ($req, $medicine, $reason, $delta) {
        if (!DB::one('SELECT id FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE', [$medicine])) {
            throw ApiError::notFound('Active medicine not found.');
        }
        if ($reason === 'delivery') {
            $batch = DB::insert('INSERT INTO medicine_batches (medicine_id, batch_no, qty_on_hand, expiry_date, received_at)
                VALUES (?, ?, ?, ?, CURRENT_DATE)', [$medicine, workspaceText($req, 'batch_no', 40), $delta,
                workspaceDate($req, 'expiry_date')]);
        } else {
            $batch = workspaceInt($req, 'batch_id', 1, 4294967295);
            $row = DB::one('SELECT qty_on_hand FROM medicine_batches WHERE id = ? AND medicine_id = ? FOR UPDATE',
                [$batch, $medicine]);
            if (!$row) {
                throw ApiError::notFound('Batch not found for this medicine.');
            }
            $quantity = $row['qty_on_hand'] + $delta;
            if ($quantity < 0 || $quantity > 4294967295) {
                throw ApiError::validation(['change_qty' => 'The resulting stock is out of range.']);
            }
            DB::run('UPDATE medicine_batches SET qty_on_hand = ? WHERE id = ?', [$quantity, $batch]);
        }
        $id = DB::insert('INSERT INTO stock_movements (batch_id, user_id, change_qty, reason) VALUES (?, ?, ?, ?)',
            [$batch, $req->user['id'], $delta, $reason]);
        return ['id' => $id, 'batch_id' => $batch];
    });
    Response::created($result);
}, roles: ['pharmacist']);

$router->get('/medicine-batches', function (Request $req) {
    $days = workspaceQueryInt($req, 'expiring_within', 0, 3650);
    $end = $days === null ? null : date('Y-m-d', strtotime("+$days days"));
    return DB::all('SELECT b.*, m.name AS medicine FROM medicine_batches b JOIN medicines m ON m.id = b.medicine_id
        WHERE m.is_active = 1 AND (? IS NULL OR (b.qty_on_hand > 0 AND b.expiry_date BETWEEN CURRENT_DATE AND ?))
        ORDER BY b.expiry_date, b.id', [$end, $end]);
}, roles: ['pharmacist']);

$router->get('/prescriptions', function (Request $req) {
    $status = workspaceQueryChoice($req, 'status', ['pending', 'dispensed', 'cancelled']);
    $rows = DB::all("SELECT r.*, CONCAT_WS(' ', p.first_name, p.last_name) AS patient
        FROM prescriptions r JOIN visits v ON v.id = r.visit_id JOIN patients p ON p.id = v.patient_id
        WHERE (? IS NULL OR r.status = ?) ORDER BY r.created_at DESC, r.id DESC", [$status, $status]);
    foreach ($rows as &$row) {
        $row['items'] = DB::all('SELECT i.*, m.name AS medicine FROM prescription_items i
            JOIN medicines m ON m.id = i.medicine_id WHERE i.prescription_id = ? ORDER BY i.id', [$row['id']]);
    }
    return $rows;
}, roles: ['pharmacist']);

// FR-27 dispense. For each medicine: take from the batch that expires first, then the next one, until the
// qty is covered (not enough stock = 409, nothing changes since its all 1 transaction).
// Then each medicine becomes a line on the visit's invoice. Already dispensed = just returns ok, no double lines
$router->patch('/prescriptions/{id}/status', function (Request $req) {
    workspaceChoice($req, 'status', ['dispensed']);
    $id = $req->id();
    $userId = $req->user['id'];
    return DB::transaction(function () use ($id, $userId) {
        $prescription = DB::one('SELECT visit_id, status FROM prescriptions WHERE id = ? FOR UPDATE', [$id]);
        if (!$prescription) {
            throw ApiError::notFound('Prescription not found.');
        }
        if ($prescription['status'] === 'dispensed') {
            return ['id' => $id];
        }
        if ($prescription['status'] !== 'pending') {
            throw ApiError::conflict('This prescription is unavailable for dispensing.');
        }
        $invoice = DB::one('SELECT id, status FROM invoices WHERE visit_id = ? FOR UPDATE', [$prescription['visit_id']]);
        if (!$invoice || $invoice['status'] !== 'unpaid') {
            throw ApiError::conflict('This visit needs an unpaid invoice before dispensing.');
        }
        if (DB::one("SELECT id FROM payments WHERE invoice_id = ? AND method = 'paypal' AND status = 'created' AND capture_attempted_at IS NOT NULL",
            [$invoice['id']])) {
            throw ApiError::conflict('This invoice has an open PayPal order.');
        }
        // Adding medicine changes the total, so an open PayPal order (old amount) gets closed
        DB::run("UPDATE payments SET status = 'failed' WHERE invoice_id = ? AND status = 'created'", [$invoice['id']]);
        $items = DB::all(
            'SELECT i.id, i.medicine_id, i.quantity, m.name, m.unit_price
             FROM prescription_items i JOIN medicines m ON m.id = i.medicine_id
             WHERE i.prescription_id = ? ORDER BY i.medicine_id, i.id',
            [$id]
        );
        if (!$items) {
            throw ApiError::conflict('This prescription contains no items.');
        }
        foreach ($items as $item) {
            $remaining = (int) $item['quantity'];
            $batches = DB::all(
                'SELECT id, qty_on_hand FROM medicine_batches WHERE medicine_id = ?
                 AND qty_on_hand > 0 AND expiry_date >= CURRENT_DATE
                 ORDER BY expiry_date, id FOR UPDATE',
                [$item['medicine_id']]
            );
            foreach ($batches as $batch) {
                if ($remaining === 0) {
                    break;
                }
                $quantity = min($remaining, (int) $batch['qty_on_hand']);
                DB::run('UPDATE medicine_batches SET qty_on_hand = qty_on_hand - ? WHERE id = ?', [$quantity, $batch['id']]);
                DB::insert(
                    "INSERT INTO stock_movements (batch_id, prescription_id, user_id, change_qty, reason)
                     VALUES (?, ?, ?, ?, 'dispense')",
                    [$batch['id'], $id, $userId, -$quantity]
                );
                $remaining -= $quantity;
            }
            if ($remaining > 0) {
                throw ApiError::conflict('Insufficient unexpired stock for ' . $item['name'] . '.');
            }
            DB::insert(
                "INSERT INTO invoice_items (invoice_id, prescription_item_id, item_type, description,
                                            quantity, unit_price, line_total)
                 VALUES (?, ?, 'medicine', ?, ?, ?, CAST(? AS DECIMAL(10, 2)) * ?)",
                [$invoice['id'], $item['id'], $item['name'], $item['quantity'], $item['unit_price'],
                 $item['unit_price'], $item['quantity']]
            );
        }
        DB::run(
            'UPDATE invoices SET total_amount = total_amount + (
                SELECT SUM(l.line_total) FROM invoice_items l
                JOIN prescription_items i ON i.id = l.prescription_item_id
                WHERE l.invoice_id = ? AND i.prescription_id = ?
             ) WHERE id = ?',
            [$invoice['id'], $id, $invoice['id']]
        );
        DB::run(
            "UPDATE prescriptions SET status = 'dispensed', dispensed_by = ?, dispensed_at = NOW() WHERE id = ?",
            [$userId, $id]
        );
        return ['id' => $id];
    });
}, roles: ['pharmacist']);
