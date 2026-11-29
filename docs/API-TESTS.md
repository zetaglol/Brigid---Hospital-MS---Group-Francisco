# BRIGID API tests (Postman)

For Sebastian (QA). Each test has the method, URL, body, expected status and a test script you can paste in
**Scripts > Post-response**. Arrange the collection however you want

## Setup

1. Make an **environment** named `BRIGID local` with these:

   | Variable | Value |
   | --- | --- |
   | `base_url` | `http://localhost/Brigid/api/v1` |
   | `dev_password` | `Brigid@2026` |
   | `admin_email` | `jed@gmail.com` |
   | `cashier_email` | `jiro@gmail.com` |
   | `front_desk_email` | `shanley@gmail.com` |
   | `invoice_id` | ID of a test invoice with a closed visit and no pending prescriptions |
   | `invoice_total` | Total of that invoice in decimal format (for example, `500.00`) |
   | `order_id` | leave blank, 5.2 fills this |

2. Login uses a cookie (`BRIGIDSESSID`). Postman saves cookies for `localhost` on its own so every request
   after logging in runs as that user. To switch users just **Logout** then login again
3. POST requests with a body use **Body > raw > JSON** (sets `Content-Type: application/json` for you)
4. Paste this in the **collection's** Post-response script once, it checks the SRS format on every request:

```js
const body = pm.response.json();
if (pm.response.code >= 400) {
    pm.test('Error uses the SRS format', () => {
        pm.expect(body).to.have.property('error');
        pm.expect(body.error).to.include.keys('code', 'message');
    });
} else {
    pm.test('Success is wrapped in data', () => pm.expect(body).to.have.property('data'));
}
```

## 1. Setup check

### 1.1 Health
`GET {{base_url}}/health`, no login. Expect **200**

```js
pm.test('Status is 200', () => pm.response.to.have.status(200));
pm.test('Database connected', () => pm.expect(pm.response.json().data.database).to.eql('connected'));
pm.test('No keys in the response', () => pm.expect(pm.response.text()).to.not.match(/secret|token/i));
```

## 2. Login (FR-01)

### 2.1 Me before login
`GET {{base_url}}/auth/me`. Expect **401** `UNAUTHENTICATED`

```js
pm.test('Status is 401', () => pm.response.to.have.status(401));
pm.test('Code is UNAUTHENTICATED', () => pm.expect(pm.response.json().error.code).to.eql('UNAUTHENTICATED'));
```

### 2.2 Login with no password
`POST {{base_url}}/auth/login`

```json
{ "email": "{{admin_email}}" }
```

Expect **400** `VALIDATION_ERROR` with `details.password`

```js
pm.test('Status is 400', () => pm.response.to.have.status(400));
pm.test('Says password is required', () => pm.expect(pm.response.json().error.details).to.have.property('password'));
```

### 2.3 Login with broken JSON
`POST {{base_url}}/auth/login`, raw JSON body is just `{bad`. Expect **400** `INVALID_JSON`

```js
pm.test('Status is 400', () => pm.response.to.have.status(400));
pm.test('Code is INVALID_JSON', () => pm.expect(pm.response.json().error.code).to.eql('INVALID_JSON'));
```

### 2.4 Login with wrong password
`POST {{base_url}}/auth/login`

```json
{ "email": "{{admin_email}}", "password": "wrong" }
```

Expect **401** `INVALID_CREDENTIALS`

```js
pm.test('Status is 401', () => pm.response.to.have.status(401));
pm.test('Code is INVALID_CREDENTIALS', () => pm.expect(pm.response.json().error.code).to.eql('INVALID_CREDENTIALS'));
```

### 2.5 Login as admin
`POST {{base_url}}/auth/login`

```json
{ "email": "{{admin_email}}", "password": "{{dev_password}}" }
```

Expect **200**. Try it with caps too (`JED@gmail.com`), should still work

```js
pm.test('Status is 200', () => pm.response.to.have.status(200));
pm.test('Role is admin', () => pm.expect(pm.response.json().data.user.role).to.eql('admin'));
pm.test('No password hash', () => pm.expect(pm.response.text()).to.not.include('password_hash'));
```

### 2.6 Me as admin
`GET {{base_url}}/auth/me`. Expect **200** plus the rate limit headers

```js
pm.test('Status is 200', () => pm.response.to.have.status(200));
pm.test('Has rate limit headers', () => {
    pm.response.to.have.header('X-RateLimit-Limit');
    pm.response.to.have.header('X-RateLimit-Remaining');
});
```

### 2.7 Wrong method
`DELETE {{base_url}}/auth/me`. Expect **405** with an `Allow` header

```js
pm.test('Status is 405', () => pm.response.to.have.status(405));
pm.test('Has Allow header', () => pm.response.to.have.header('Allow'));
```

### 2.8 Endpoint that doesnt exist
`GET {{base_url}}/does-not-exist`. Expect **404** `NOT_FOUND`

```js
pm.test('Status is 404', () => pm.response.to.have.status(404));
```

### 2.9 Logout then me again
`POST {{base_url}}/auth/logout`, expect **200** `{"data":{"logged_out":true}}`.
Then `GET {{base_url}}/auth/me` again, expect **401**

```js
// put this on the logout request
pm.test('Status is 200', () => pm.response.to.have.status(200));
pm.test('Logged out', () => pm.expect(pm.response.json().data.logged_out).to.eql(true));
```

## 3. Roles (403)

### 3.1 Front desk cant start a PayPal payment
Login as `{{front_desk_email}}` (same body as 2.5) then
`POST {{base_url}}/invoices/{{invoice_id}}/paypal-orders`, no body. Expect **403** `FORBIDDEN`

```js
pm.test('Status is 403', () => pm.response.to.have.status(403));
pm.test('Code is FORBIDDEN', () => pm.expect(pm.response.json().error.code).to.eql('FORBIDDEN'));
```

### 3.2 Cashier cant run the PayPal connection test
Login as `{{cashier_email}}`. `GET {{base_url}}/paypal/test`, expect **403** (admin only)

## 4. Rate limit (NFR-07)

If you ran these in the last minute, wait 1 min first so the count resets

### 4.1 General limit, 120/min
Login as anyone. Collection Runner on `GET {{base_url}}/auth/me`, **121 iterations, 0 ms delay**.
Expect 120 x **200** then **429** `RATE_LIMITED` with `Retry-After`

```js
pm.test('200 or 429', () => pm.expect(pm.response.code).to.be.oneOf([200, 429]));
if (pm.response.code === 429) {
    pm.test('Has Retry-After', () => pm.response.to.have.header('Retry-After'));
}
```

### 4.2 Payment limit, 10/min
Login as cashier. Runner on `POST {{base_url}}/invoices/999/paypal-orders` (invoice that doesnt exist so
no PayPal order gets made), **11 iterations**. Expect 10 x **404** then **429**

```js
pm.test('404 or 429', () => pm.expect(pm.response.code).to.be.oneOf([404, 429]));
```

### 4.3 Logout still works while rate limited
Right after 4.1 run `POST {{base_url}}/auth/logout`. Expect **200**

## 5. PayPal Sandbox (FR-31, FR-32)

No real money here. You need a **sandbox Personal (buyer) account** to approve, its in developer.paypal.com >
Testing Tools > Sandbox Accounts -- or just ask Ezekiel for one. The invoice has to be **unpaid**, so after a
full run re-import the db (or use another unpaid invoice) before running it again

### 5.1 PayPal connection (admin)
Login as admin. `GET {{base_url}}/paypal/test`, expect **200** `{"paypal":"connected","mode":"sandbox"}`.
No money moves. If you get `PAYPAL_NOT_CONFIGURED` the keys in `.env` are missing

### 5.2 Start a PayPal payment (cashier)

Use a disposable unpaid test invoice. If using the seeded invoice, close its visit and dispense its pending prescription first, then read its updated total from `GET /invoices/{id}`.

Login as cashier. `POST {{base_url}}/invoices/{{invoice_id}}/paypal-orders`, no body. Expect **201**

```js
pm.test('Status is 201', () => pm.response.to.have.status(201));
const d = pm.response.json().data;
pm.test('Has an order id', () => pm.expect(d.order_id).to.be.a('string'));
pm.test('Amount is the invoice total', () => pm.expect(d.amount).to.eql(pm.environment.get('invoice_total')));
pm.environment.set('order_id', d.order_id);
console.log('Approve here: ' + d.approve_url);
```

### 5.3 Capture before approving
`POST {{base_url}}/paypal-orders/{{order_id}}/captures`, no body. Expect **409** "The payer has not approved this payment yet."

```js
pm.test('Status is 409', () => pm.response.to.have.status(409));
```

### 5.4 Approve as the buyer (browser)
Open the `approve_url` from 5.2 (its in the Postman Console). Login with the **sandbox buyer** account and
click **Pay** / **Complete Purchase**. It goes to an example.com page after, thats normal just close it

### 5.5 Capture after approving
`POST {{base_url}}/paypal-orders/{{order_id}}/captures`. Expect **200**, invoice is `paid` and payer is masked

```js
pm.test('Status is 200', () => pm.response.to.have.status(200));
const d = pm.response.json().data;
pm.test('Invoice is paid', () => pm.expect(d.invoice.status).to.eql('paid'));
pm.test('Payer email is masked', () => pm.expect(d.payer).to.include('***'));
```

### 5.6 Capture the same order twice
Run 5.5 again. Expect **409** "This PayPal payment was already captured."

### 5.7 Paying an invoice thats already paid
Run 5.2 again. Expect **409** "This invoice is already paid."

### 5.8 Bad and unknown ids
- `POST {{base_url}}/invoices/abc/paypal-orders` -- **400** `INVALID_ID`
- `POST {{base_url}}/invoices/999/paypal-orders` -- **404** "Invoice not found."
- `POST {{base_url}}/paypal-orders/NOPE123/captures` -- **404**

### 5.9 Check the db (phpMyAdmin)
- `payments`: 1 row, method `paypal`, status `completed`, `paypal_capture_id` has a value, `payer_masked` looks like `sb***@personal.example.com`
- `invoices` id 1: status `paid`, `paid_at` has a value
- `api_logs`: `create_order` and `capture_order` rows with `success = 1`. No keys or tokens anywhere

## Adding tests for new endpoints

Once a module's endpoints are done (list is on top of each `api/routes/*.php` file), add a section here with
the normal case (200/201), missing field (400), wrong role (403), not found (404) and duplicate (409) if it applies

## 6. Cross-module acceptance checks

Use a disposable test database and test-only Calendar guests. Reset the session between role changes.

| Role | Check | Expected |
| --- | --- | --- |
| Admin | `GET /users`, create and deactivate a disposable account | The password hash is absent. The deactivated account receives 403 at login. |
| Front Desk | Register a patient, search by name and number, archive and restore via `PATCH /patients/{id}` | A new `P-YYYY-NNNNN` is assigned. Archive and restore preserve the same record. |
| Front Desk | Load `GET /doctors/{id}/slots?date=YYYY-MM-DD`, book a free slot, then try to book the same slot again | The first request creates an appointment. A conflict returns 409. A time outside the schedule returns 400. |
| Front Desk | Cancel a booked appointment without a reason, then with a reason | The first request returns 400. The second saves the reason and frees the slot. |
| Front Desk | Send `POST /visits` twice for the same booked appointment | Both responses identify the same visit and consultation invoice. |
| Doctor | Write a prescription with two items and close the visit with diagnosis | The diagnosis appears in patient history and Pharmacy sees both items. |
| General Staff | Clock in, change availability, update an assigned task through all three statuses, clock out | The current shift and task status are saved. Another staff member's task is inaccessible. |
| Pharmacist | Deliver a batch, correct stock, then dispense through `PATCH /prescriptions/{id}/status` | Stock movements are recorded. Dispensing uses the earliest unexpired batch and adds invoice lines once. |
| Cashier | Add a lab charge, record cash, and open the receipt | The invoice becomes paid. The receipt includes the charges and total. Repeating payment returns 409. |
| Front Desk and another role | Send an emergency alert, allow the other browser session to acknowledge, and resolve as sender | The banner appears within 5 seconds. The sender sees who acknowledged and when. |
| Admin | Open dashboard and request a duty roster and shift report | Dashboard shows all four SRS counts. Roster groups staff by position. The shift report includes attendance, completed tasks and alerts. |

For Google Calendar, repeat booking, rescheduling and cancellation on a dedicated test calendar. Check the event title, guest, Manila times and removal. With Google credentials unavailable, booking should still succeed and the appointment should show **Calendar pending**. Restore credentials and retry using `POST /appointments/{id}/calendar-syncs`.
