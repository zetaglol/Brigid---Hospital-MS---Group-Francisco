<?php

/**
 * Pharmacy (FR-24 to FR-28)
 * Owner: after Thursday. Planned: second half.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/medicines?low_stock=1                List medicines, low-stock filter  [Pharmacist, Doctor]
 *   POST   /api/v1/medicines                            Add a medicine  [Pharmacist]
 *   PATCH  /api/v1/medicines/{id}                       Edit a medicine  [Pharmacist]
 *   POST   /api/v1/medicines/{id}/stock-movements       Record a delivery batch or correction  [Pharmacist]
 *   GET    /api/v1/medicine-batches?expiring_within=30  Batches expiring soon  [Pharmacist]
 *   GET    /api/v1/prescriptions?status=pending         Prescriptions to dispense  [Pharmacist]
 *   PATCH  /api/v1/prescriptions/{id}/status            Dispense; adds medicine lines to the invoice  [Pharmacist]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

function workspacePharmacyBatch(Request $req): array
{
    return [
        workspaceText($req, 'batch', 40),
        workspaceInt($req, 'stock', 0, 2147483647),
        workspaceDate($req, 'expiry'),
    ];
}

$router->post('/medicine-batches', function (Request $req) {
    [$batch, $stock, $expiry] = workspacePharmacyBatch($req);
    $medicineId = $req->input('medicineId');
    if ($medicineId !== null && $medicineId !== '') {
        $medicineId = workspaceInt($req, 'medicineId', 1, 4294967295);
        $medicine = null;
    } else {
        $name = workspaceText($req, 'name', 100);
        $dosageForm = workspaceText($req, 'dosageForm', 40);
        $strength = workspaceText($req, 'strength', 40);
        $unitPrice = $req->input('unitPrice');
        if ((!is_string($unitPrice) && !is_int($unitPrice) && !is_float($unitPrice)) ||
            !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $unitPrice)) {
            throw ApiError::validation(['unitPrice' => 'Enter a price with at most two decimal places.']);
        }
        $reorderLevel = workspaceInt($req, 'reorderLevel', 0, 4294967295);
        $medicine = [$name, $dosageForm, $strength, $unitPrice, $reorderLevel];
    }
    $id = DB::transaction(function () use ($req, $medicine, $medicineId, $batch, $stock, $expiry) {
        if ($medicine !== null) {
            $medicineId = DB::insert(
                'INSERT INTO medicines (name, dosage_form, strength, unit_price, reorder_level) VALUES (?, ?, ?, ?, ?)',
                $medicine
            );
        } elseif (!DB::one('SELECT id FROM medicines WHERE id = ? AND is_active = 1', [$medicineId])) {
            throw ApiError::validation(['medicineId' => 'Choose an active medicine.']);
        }
        $id = DB::insert(
            'INSERT INTO medicine_batches (medicine_id, batch_no, qty_on_hand, expiry_date, received_at)
             VALUES (?, ?, ?, ?, CURRENT_DATE)',
            [$medicineId, $batch, $stock, $expiry]
        );
        if ($stock > 0) {
            DB::insert(
                "INSERT INTO stock_movements (batch_id, user_id, change_qty, reason) VALUES (?, ?, ?, 'delivery')",
                [$id, $req->user['id'], $stock]
            );
        }
        return $id;
    });
    Response::created(['id' => $id]);
}, roles: ['admin', 'pharmacist']);

$router->patch('/medicine-batches/{id}', function (Request $req) {
    $id = $req->id();
    [$batch, $stock, $expiry] = workspacePharmacyBatch($req);
    return DB::transaction(function () use ($req, $id, $batch, $stock, $expiry) {
        $current = DB::one('SELECT qty_on_hand FROM medicine_batches WHERE id = ? FOR UPDATE', [$id]);
        if (!$current) {
            throw ApiError::notFound('Medicine batch not found.');
        }
        DB::run('UPDATE medicine_batches SET batch_no = ?, qty_on_hand = ?, expiry_date = ? WHERE id = ?',
            [$batch, $stock, $expiry, $id]);
        $difference = $stock - (int) $current['qty_on_hand'];
        if ($difference !== 0) {
            DB::insert(
                "INSERT INTO stock_movements (batch_id, user_id, change_qty, reason) VALUES (?, ?, ?, 'correction')",
                [$id, $req->user['id'], $difference]
            );
        }
        return ['id' => $id];
    });
}, roles: ['admin', 'pharmacist']);

$router->post('/prescriptions/{id}/dispense', function (Request $req) {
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
        if (DB::one("SELECT id FROM payments WHERE invoice_id = ? AND method = 'paypal' AND status = 'created'",
            [$invoice['id']])) {
            throw ApiError::conflict('This invoice has an open PayPal order.');
        }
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
}, roles: ['admin', 'pharmacist']);

