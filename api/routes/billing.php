<?php

/**
 * Billing and PayPal (FR-29 to FR-33)
 * Owner: Ronel (cash, Thu); Ezekiel (PayPal, Thu). Planned: Thu, Dec 3.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/invoices?status=unpaid            Unpaid invoices  [Cashier]
 *   GET    /api/v1/invoices/{id}                     One invoice with its lines  [Cashier]
 *   POST   /api/v1/invoices/{id}/items               Add a lab or other charge  [Cashier]
 *   POST   /api/v1/invoices/{id}/payments            Record a cash payment (bucket: payment)  [Cashier]
 *   POST   /api/v1/invoices/{id}/paypal-orders       Start a PayPal payment (bucket: payment)  [Cashier]
 *   POST   /api/v1/paypal-orders/{orderId}/captures  Confirm the PayPal payment (bucket: payment)  [Cashier]
 *   GET    /api/v1/invoices/{id}/receipt             Printable receipt, payer masked (after Thursday)  [Cashier]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

// PayPal part (Ezekiel)

// Admin only, just checks if the PayPal keys work. No money moves
$router->get('/paypal/test', function (Request $req) {
    paypalToken();
    logApiCall('paypal', 'test_connection', null, 200, true);
    return ['paypal' => 'connected', 'mode' => Env::get('PAYPAL_MODE', 'sandbox')];
}, roles: ['admin']);

// FR-31 -- makes a PayPal order for the invoice total, payer approves it with the PayPal button (or approve_url)
$router->post('/invoices/{id}/paypal-orders', function (Request $req) {
    $invoice = DB::one('SELECT * FROM invoices WHERE id = ?', [$req->id()]);
    if (!$invoice) {
        throw ApiError::notFound('Invoice not found.');
    }
    if ($invoice['status'] != 'unpaid') {
        throw ApiError::conflict('This invoice is already ' . $invoice['status'] . '.');
    }
    if ($invoice['total_amount'] <= 0) {
        throw ApiError::conflict('This invoice has nothing to pay yet.');
    }

    // Only the invoice no. goes to PayPal, no patient info (RA 10173)
    $currency = Env::get('PAYPAL_CURRENCY', 'PHP');
    list($status, $order) = paypalRequest('POST', '/v2/checkout/orders', [
        'intent' => 'CAPTURE',
        'purchase_units' => [[
            'reference_id' => $invoice['invoice_no'],
            'description' => 'BRIGID hospital bill ' . $invoice['invoice_no'],
            'amount' => ['currency_code' => $currency, 'value' => $invoice['total_amount']],
        ]],
    ]);

    if ($status != 201) {
        logApiCall('paypal', 'create_order', $invoice['invoice_no'], $status, false, paypalErrorName($order));
        throw new ApiError(500, 'PAYPAL_ERROR', 'PayPal could not start the payment. The invoice stays unpaid, try again or take cash.');
    }
    logApiCall('paypal', 'create_order', $order['id'], $status, true);

    $approveUrl = null;
    foreach ($order['links'] as $link) {
        if ($link['rel'] == 'approve' || $link['rel'] == 'payer-action') {
            $approveUrl = $link['href'];
        }
    }

    DB::insert('INSERT INTO payments (invoice_id, received_by, method, amount, status, paypal_order_id)
                VALUES (?, ?, ?, ?, ?, ?)',
        [$invoice['id'], $req->user['id'], 'paypal', $invoice['total_amount'], 'created', $order['id']]);

    Response::created([
        'order_id' => $order['id'],
        'status' => $order['status'],
        'amount' => $invoice['total_amount'],
        'currency' => $currency,
        'approve_url' => $approveUrl,
    ]);
}, roles: ['cashier'], bucket: 'payment');

// FR-32 -- after the payer approves, capture it and mark the invoice paid
$router->post('/paypal-orders/{orderId}/captures', function (Request $req) {
    $orderId = $req->param('orderId');
    $payment = DB::one("SELECT * FROM payments WHERE paypal_order_id = ? AND method = 'paypal'", [$orderId]);
    if (!$payment) {
        throw ApiError::notFound('No BRIGID payment has this PayPal order id.');
    }
    if ($payment['status'] == 'completed') {
        throw ApiError::conflict('This PayPal payment was already captured.');
    }

    list($status, $result) = paypalRequest('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture');

    if ($status == 422 && paypalErrorName($result) == 'ORDER_NOT_APPROVED') {
        throw ApiError::conflict('The payer has not approved this payment yet.');
    }
    if ($status != 201 || $result['status'] != 'COMPLETED') {
        logApiCall('paypal', 'capture_order', $orderId, $status, false, paypalErrorName($result));
        throw new ApiError(500, 'PAYPAL_ERROR', 'PayPal could not finish the payment. The invoice stays unpaid, try again or take cash.');
    }
    logApiCall('paypal', 'capture_order', $orderId, $status, true);

    $capture = $result['purchase_units'][0]['payments']['captures'][0];
    $paid = $capture['amount']['value'];
    $payer = maskEmail($result['payer']['email_address'] ?? '');

    DB::transaction(function () use ($payment, $capture, $paid, $payer) {
        DB::run("UPDATE payments SET status = 'completed', amount = ?, paypal_capture_id = ?, payer_masked = ? WHERE id = ?",
            [$paid, $capture['id'], $payer, $payment['id']]);
        // Only mark paid if it covers the total (charges might get added after the order was made)
        DB::run("UPDATE invoices SET status = 'paid', paid_at = NOW() WHERE id = ? AND status = 'unpaid' AND total_amount <= ?",
            [$payment['invoice_id'], $paid]);
    });

    $invoice = DB::one('SELECT id, invoice_no, total_amount, status, paid_at FROM invoices WHERE id = ?', [$payment['invoice_id']]);
    return ['capture_id' => $capture['id'], 'amount' => $paid, 'payer' => $payer, 'invoice' => $invoice];
}, roles: ['cashier'], bucket: 'payment');

// juan.delacruz@example.com -> ju***@example.com, used on receipts (FR-33)
function maskEmail($email)
{
    $at = strpos($email, '@');
    if ($at === false) {
        return null;
    }
    return substr($email, 0, min(2, $at)) . '***' . substr($email, $at);
}

$router->post('/invoices/{id}/payments', function (Request $req) {
    $id = $req->id();
    return DB::transaction(function () use ($req, $id) {
        $invoice = DB::one('SELECT total_amount, status, visit_id FROM invoices WHERE id = ? FOR UPDATE', [$id]);
        if (!$invoice) {
            throw ApiError::notFound('Invoice not found.');
        }
        if ($invoice['status'] !== 'unpaid') {
            throw ApiError::conflict('Only unpaid invoices can accept a payment.');
        }
        $visit = DB::one('SELECT status FROM visits WHERE id = ?', [$invoice['visit_id']]);
        if ($visit['status'] === 'open') {
            throw ApiError::conflict('Close the visit before recording payment.');
        }
        if (DB::one("SELECT id FROM prescriptions WHERE visit_id = ? AND status = 'pending'", [$invoice['visit_id']])) {
            throw ApiError::conflict('Dispense the pending prescriptions before recording payment.');
        }
        if (DB::one("SELECT id FROM payments WHERE invoice_id = ? AND status = 'created' AND method = 'paypal'", [$id])) {
            throw ApiError::conflict('This invoice has an open PayPal order.');
        }
        DB::insert("INSERT INTO payments (invoice_id, received_by, method, amount, status)
            VALUES (?, ?, 'cash', ?, 'completed')", [$id, $req->user['id'], $invoice['total_amount']]);
        DB::run("UPDATE invoices SET status = 'paid', paid_at = NOW() WHERE id = ?", [$id]);
        return ['id' => $id];
    });
}, roles: ['admin', 'cashier'], bucket: 'payment');
