<?php

/**
 * Billing and PayPal (FR-29 to FR-33)
 * Owner: Ronel (cash), Ezekiel (PayPal). Code by Jed and Ezekiel
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md sections 5 and 12
 *   GET    /api/v1/invoices?status=unpaid            Unpaid invoices  [Cashier]
 *   GET    /api/v1/invoices/{id}                     One invoice with its lines  [Cashier]
 *   POST   /api/v1/invoices/{id}/items               Add a lab or other charge  [Cashier]
 *   POST   /api/v1/invoices/{id}/payments            Record a cash payment (bucket: payment)  [Cashier]
 *   POST   /api/v1/invoices/{id}/paypal-orders       Start a PayPal payment (bucket: payment)  [Cashier]
 *   POST   /api/v1/paypal-orders/{orderId}/captures  Confirm the PayPal payment (bucket: payment)  [Cashier]
 *   GET    /api/v1/invoices/{id}/receipt             Printable receipt, payer masked  [Cashier]
 *
 * The invoice itself is made at check-in (FR-29), see checkInAppointment() in appointments.php
 * Only the invoice no. and amount go to PayPal, never patient details (RA 10173)
 */

// PayPal part (Ezekiel)

// Admin only, just checks if the PayPal keys work. No money moves
$router->get('/paypal/test', function (Request $req) {
    paypalToken();
    logApiCall('paypal', 'test_connection', null, 200, true);
    return ['paypal' => 'connected', 'mode' => 'sandbox'];
}, roles: ['admin']);

// Every payment route starts here. FOR UPDATE locks the invoice row until the transaction ends,
// so 2 cashiers clicking at the same time cant both pay it
function payableInvoice($id)
{
    $invoice = DB::one('SELECT * FROM invoices WHERE id = ? FOR UPDATE', [$id]);
    if (!$invoice) {
        throw ApiError::notFound('Invoice not found.');
    }
    if ($invoice['status'] !== 'unpaid') {
        throw ApiError::conflict('This invoice is already ' . $invoice['status'] . '.');
    }
    $visit = DB::one('SELECT status FROM visits WHERE id = ?', [$invoice['visit_id']]);
    if ($visit['status'] === 'open') {
        throw ApiError::conflict('Close the visit before recording payment.');
    }
    if (DB::one("SELECT id FROM prescriptions WHERE visit_id = ? AND status = 'pending'", [$invoice['visit_id']])) {
        throw ApiError::conflict('Dispense the pending prescriptions before recording payment.');
    }
    return $invoice;
}

function paypalUnavailable()
{
    return new ApiError(500, 'PAYPAL_ERROR', 'PayPal unavailable: retry or take cash.');
}

// Return the failure to the caller after committing its API log.
function billingResult($result)
{
    if ($result instanceof ApiError) {
        throw $result;
    }
    return $result;
}

function payPalReturnUrl()
{
    $configured = Env::get('PAYPAL_RETURN_URL', '');
    if (filter_var($configured, FILTER_VALIDATE_URL) && in_array(parse_url($configured, PHP_URL_SCHEME), ['http', 'https'], true)) {
        return $configured;
    }
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $base = substr($path, 0, strpos($path, '/api/v1/'));
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
    $authority = 'localhost' . ($port && !in_array($port, [80, 443], true) ? ':' . $port : '');
    return "$scheme://$authority$base/public/paypal-return.html";
}

function readPayPalOrder($id)
{
    [$code, $order] = paypalRequest('GET', '/v2/checkout/orders/' . rawurlencode($id));
    logApiCall('paypal', 'get_order', $id, $code, $code === 200, $code === 200 ? null : paypalErrorName($order));
    return [$code, $order];
}

// Before the total changes, check orders where a capture might have been sent (capture_attempted_at).
// Asks PayPal: if it got paid, stop so the cashier captures it. If not, no money moved so close it.
// Without this an old order blocks dispensing forever, and dispensing blocks payment
function settleAttemptedPayPalOrders($invoiceId)
{
    $attempted = DB::all("SELECT id, paypal_order_id FROM payments WHERE invoice_id = ? AND method = 'paypal'
        AND status = 'created' AND capture_attempted_at IS NOT NULL FOR UPDATE", [$invoiceId]);
    foreach ($attempted as $payment) {
        [$code, $order] = readPayPalOrder($payment['paypal_order_id']);
        if ($code === 200 && ($order['status'] ?? null) === 'COMPLETED') {
            return ApiError::conflict('This invoice has a finished PayPal payment. Select PayPal, then Capture payment to record it.');
        }
        if ($code !== 200 && $code !== 404) {
            return paypalUnavailable();
        }
        DB::run("UPDATE payments SET status = 'failed' WHERE id = ?", [$payment['id']]);
    }
    return null;
}

$router->post('/invoices/{id}/paypal-orders', function (Request $req) {
    $result = DB::transaction(function () use ($req) {
        $invoice = payableInvoice($req->id());
        if ($invoice['total_amount'] <= 0) {
            throw ApiError::conflict('This invoice has nothing to pay yet.');
        }
        // If theres already an open PayPal order, reuse it instead of making a 2nd one.
        // Only make a new one if PayPal says the old one is gone or voided
        $open = DB::one("SELECT * FROM payments WHERE invoice_id = ? AND method = 'paypal'
            AND status = 'created' ORDER BY id DESC LIMIT 1", [$invoice['id']]);
        if ($open) {
            [$code, $order] = readPayPalOrder($open['paypal_order_id']);
            if ($code === 404 || ($code === 200 && ($order['status'] ?? null) === 'VOIDED')) {
                DB::run("UPDATE payments SET status = 'failed' WHERE id = ?", [$open['id']]);
                $open = null;
            } elseif ($code !== 200) {
                return paypalUnavailable();
            }
        }
        if (!$open) {
            $returnUrl = payPalReturnUrl();
            [$code, $order] = paypalRequest('POST', '/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => $invoice['invoice_no'],
                    'amount' => ['currency_code' => 'PHP', 'value' => $invoice['total_amount']],
                ]],
                'payment_source' => ['paypal' => ['experience_context' => [
                    'shipping_preference' => 'NO_SHIPPING',
                    'return_url' => $returnUrl,
                    'cancel_url' => $returnUrl,
                ]]],
            ]);
            // 201 normally, but with payment_source PayPal answers 200 + PAYER_ACTION_REQUIRED
            $created = in_array($code, [200, 201], true) && !empty($order['id']);
            logApiCall('paypal', 'create_order', $invoice['invoice_no'], $code, $created,
                $created ? null : paypalErrorName($order));
            if (!$created) {
                return paypalUnavailable();
            }
            DB::insert("INSERT INTO payments (invoice_id, received_by, method, amount, status, paypal_order_id)
                VALUES (?, ?, 'paypal', ?, 'created', ?)",
                [$invoice['id'], $req->user['id'], $invoice['total_amount'], $order['id']]);
        }
        $approveUrl = null;
        foreach ($order['links'] ?? [] as $link) {
            if (in_array($link['rel'], ['approve', 'payer-action'], true)) {
                $approveUrl = $link['href'];
                break;
            }
        }
        return ['order_id' => $order['id'], 'status' => $order['status'] ?? 'CREATED', 'amount' => $invoice['total_amount'],
            'currency' => 'PHP', 'approve_url' => $approveUrl];
    });
    Response::created(billingResult($result));
}, roles: ['cashier'], bucket: 'payment');

// Saves a finished capture. Checks PayPal really charged the same amount in PHP before marking it paid,
// and only keeps the masked payer email (ex. sb***@personal.example.com)
function savePayPalCapture($payment, $invoice, $order)
{
    $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? [];
    if (($capture['status'] ?? null) !== 'COMPLETED' || empty($capture['id']) ||
        ($capture['amount']['currency_code'] ?? null) !== 'PHP' ||
        (string) ($capture['amount']['value'] ?? '') !== (string) $invoice['total_amount']) {
        return ApiError::conflict('Verify the PayPal capture before continuing.');
    }
    $payer = maskEmail($order['payer']['email_address'] ?? '');
    DB::run("UPDATE payments SET status = 'completed', paypal_capture_id = ?, payer_masked = ? WHERE id = ?",
        [$capture['id'], $payer, $payment['id']]);
    DB::run("UPDATE payments SET status = 'failed' WHERE invoice_id = ? AND status = 'created'", [$invoice['id']]);
    DB::run("UPDATE invoices SET status = 'paid', paid_at = NOW() WHERE id = ?", [$invoice['id']]);
    $updated = DB::one('SELECT id, invoice_no, total_amount, status, paid_at FROM invoices WHERE id = ?', [$invoice['id']]);
    return ['capture_id' => $capture['id'], 'amount' => $invoice['total_amount'], 'payer' => $payer, 'invoice' => $updated];
}

$router->post('/paypal-orders/{orderId}/captures', function (Request $req) {
    $orderId = $req->param('orderId');
    $payment = DB::one("SELECT * FROM payments WHERE paypal_order_id = ? AND method = 'paypal'", [$orderId]);
    if (!$payment) {
        throw ApiError::notFound('No BRIGID payment has this PayPal order id.');
    }
    if ($payment['status'] === 'completed') {
        throw ApiError::conflict('This PayPal payment was already captured.');
    }
    // Capture is done in 2 steps so nobody gets charged twice (SRS 7.2):
    // step 1 asks PayPal for the order status and saves capture_attempted_at before we try to charge,
    // step 2 sends the capture with a PayPal-Request-Id, so if it times out and gets retried PayPal
    // treats it as the same request
    $ready = DB::transaction(function () use ($orderId, $payment) {
        $invoice = payableInvoice($payment['invoice_id']);
        $current = DB::one('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$payment['id']]);
        if ($current['status'] !== 'created' || $invoice['total_amount'] !== $current['amount']) {
            throw ApiError::conflict('This PayPal order is closed or the amount changed.');
        }
        [$code, $order] = readPayPalOrder($orderId);
        if ($code !== 200) {
            return paypalUnavailable();
        }
        if (($order['status'] ?? null) === 'COMPLETED') {
            return savePayPalCapture($current, $invoice, $order);
        }
        if (($order['status'] ?? null) !== 'APPROVED') {
            return ApiError::conflict('The payer has not approved this payment yet.');
        }
        DB::run('UPDATE payments SET capture_attempted_at = COALESCE(capture_attempted_at, NOW()) WHERE id = ?',
            [$current['id']]);
        return true;
    });
    if (billingResult($ready) !== true) {
        return $ready;
    }
    return billingResult(DB::transaction(function () use ($payment, $orderId) {
        $invoice = payableInvoice($payment['invoice_id']);
        $current = DB::one('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$payment['id']]);
        if ($current['status'] !== 'created') {
            throw ApiError::conflict('This PayPal order is closed.');
        }
        [$code, $order] = paypalRequest('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture',
            null, substr(hash('sha256', 'capture:' . $orderId), 0, 38));
        $completed = in_array($code, [200, 201], true) && ($order['status'] ?? null) === 'COMPLETED';
        $issue = $completed ? null : paypalErrorName($order);
        logApiCall('paypal', 'capture_order', $orderId, $code, $completed, $issue);
        if ($code === 422 && $issue === 'INSTRUMENT_DECLINED') {
            DB::run("UPDATE payments SET status = 'failed' WHERE id = ?", [$current['id']]);
        }
        return $completed ? savePayPalCapture($current, $invoice, $order) : paypalUnavailable();
    }));
}, roles: ['cashier'], bucket: 'payment');

function maskEmail($email)
{
    $at = strpos($email, '@');
    return $at === false ? null : mb_strcut(substr($email, 0, min(2, $at)) . '***' . substr($email, $at), 0, 60);
}

$router->post('/invoices/{id}/payments', function (Request $req) {
    return billingResult(DB::transaction(function () use ($req) {
        $id = $req->id();
        $invoice = payableInvoice($id);
        // NFR-11 cash still works if PayPal failed. But if a PayPal capture was already tried,
        // ask PayPal first: if it actually went through we save that instead of charging cash on top
        $attempts = DB::all("SELECT * FROM payments WHERE invoice_id = ? AND method = 'paypal'
            AND status = 'created' AND capture_attempted_at IS NOT NULL", [$id]);
        foreach ($attempts as $attempt) {
            [$code, $order] = readPayPalOrder($attempt['paypal_order_id']);
            if ($code === 200 && ($order['status'] ?? null) === 'COMPLETED') {
                $capture = savePayPalCapture($attempt, $invoice, $order);
                return is_array($capture) ? ['payment_method' => 'paypal'] + $capture : $capture;
            }
            if ($code !== 404 && !($code === 200 && in_array($order['status'] ?? null, ['CREATED', 'VOIDED'], true))) {
                return ApiError::conflict('Verify the previous PayPal capture before accepting cash.');
            }
        }
        DB::run("UPDATE payments SET status = 'failed' WHERE invoice_id = ? AND method = 'paypal' AND status = 'created'", [$id]);
        $payment = DB::insert("INSERT INTO payments (invoice_id, received_by, method, amount, status)
            VALUES (?, ?, 'cash', ?, 'completed')", [$id, $req->user['id'], $invoice['total_amount']]);
        DB::run("UPDATE invoices SET status = 'paid', paid_at = NOW() WHERE id = ?", [$id]);
        return ['id' => $id, 'payment_id' => $payment, 'payment_method' => 'cash'];
    }));
}, roles: ['cashier'], bucket: 'payment');

function invoiceDetail($id)
{
    $invoice = DB::one("SELECT i.*, CONCAT_WS(' ', p.first_name, p.last_name) AS patient FROM invoices i
        JOIN patients p ON p.id = i.patient_id WHERE i.id = ?", [$id]);
    if (!$invoice) {
        throw ApiError::notFound('Invoice not found.');
    }
    $invoice['items'] = DB::all('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id', [$id]);
    return $invoice;
}

$router->get('/invoices', function (Request $req) {
    $status = workspaceQueryChoice($req, 'status', ['unpaid', 'paid', 'void']);
    return DB::all("SELECT i.*, CONCAT_WS(' ', p.first_name, p.last_name) AS patient FROM invoices i
        JOIN patients p ON p.id = i.patient_id WHERE (? IS NULL OR i.status = ?) ORDER BY i.created_at DESC, i.id DESC",
        [$status, $status]);
}, roles: ['cashier']);

$router->get('/invoices/{id}', function (Request $req) {
    return invoiceDetail($req->id());
}, roles: ['cashier']);

$router->post('/invoices/{id}/items', function (Request $req) {
    $id = $req->id();
    $type = workspaceChoice($req, 'item_type', ['lab', 'other']);
    $description = workspaceText($req, 'description', 255);
    $req->body += ['quantity' => 1];
    $quantity = workspaceInt($req, 'quantity', 1, 100000);
    $price = workspacePrice($req, 'unit_price');
    $item = DB::transaction(function () use ($id, $type, $description, $quantity, $price) {
        $invoice = DB::one('SELECT status, total_amount FROM invoices WHERE id = ? FOR UPDATE', [$id]);
        if (!$invoice) {
            throw ApiError::notFound('Invoice not found.');
        }
        if ($invoice['status'] !== 'unpaid') {
            throw ApiError::conflict('Only unpaid invoices can be changed.');
        }
        $blocked = settleAttemptedPayPalOrders($id);
        if ($blocked) {
            return $blocked;
        }
        if ($price * $quantity + $invoice['total_amount'] > 99999999.99) {
            throw ApiError::validation(['unit_price' => 'The invoice total would be out of range.']);
        }
        // Total changed, so any open PayPal order has the old amount. Close it, cashier starts a new one
        DB::run("UPDATE payments SET status = 'failed' WHERE invoice_id = ? AND status = 'created'", [$id]);
        $item = DB::insert('INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
            VALUES (?, ?, ?, ?, ?, CAST(? AS DECIMAL(10,2)) * ?)',
            [$id, $type, $description, $quantity, $price, $price, $quantity]);
        DB::run('UPDATE invoices SET total_amount = total_amount + (SELECT line_total FROM invoice_items WHERE id = ?)
            WHERE id = ?', [$item, $id]);
        return $item;
    });
    Response::created(['id' => billingResult($item)]);
}, roles: ['cashier']);

$router->get('/invoices/{id}/receipt', function (Request $req) {
    $invoice = invoiceDetail($req->id());
    if ($invoice['status'] !== 'paid') {
        throw ApiError::conflict('A receipt is available after payment.');
    }
    $invoice['payment'] = DB::one("SELECT method, amount, payer_masked, created_at FROM payments
        WHERE invoice_id = ? AND status = 'completed' ORDER BY id DESC LIMIT 1", [$invoice['id']]);
    return $invoice;
}, roles: ['cashier']);
