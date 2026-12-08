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
   | `doctor_email` | `reyes@gmail.com` |
   | `staff_email` | `ezekiel@gmail.com` |
   | `pharmacist_email` | `vincent@gmail.com` |
   | `next_monday` | leave blank, the collection pre-request script fills it |
   | `patient_id`, `appointment_id`, `visit_id`, `prescription_id`, `new_invoice_id`, `medicine_id`, `task_id`, `alert_id`, `user_id` | leave blank, the tests fill these |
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

## Module tests (sections 6 to 14)

Run these top to bottom, they pass ids to each other through the environment. Login lines mean: Logout,
then `POST {{base_url}}/auth/login` with that email + `{{dev_password}}` (same as 2.5)

Seed data these use: doctor id `1` (Dr. Reyes, works Mon/Wed/Fri), department `1`, medicines `1` and `2`,
staff profile `1`. Appointments need a future date the doctor works, so paste this in the **collection's**
Pre-request script once:

```js
const d = new Date();
d.setDate(d.getDate() + ((8 - d.getDay()) % 7 || 7)); // next monday
pm.environment.set('next_monday', d.toISOString().slice(0, 10));
```

If a booking says 409 on a rerun, the slot is already taken from the last run. Change the `time` or re-import the db

## 6. Users (FR-02) -- login as admin

### 6.1 List users
`GET {{base_url}}/users`. Expect **200**, no `password_hash` anywhere

```js
pm.test('Status is 200', () => pm.response.to.have.status(200));
pm.test('No password hash', () => pm.expect(pm.response.text()).to.not.include('password_hash'));
```

### 6.2 Create a cashier account
`POST {{base_url}}/users`

```json
{ "full_name": "QA Test Cashier", "email": "qa.cashier{{$randomInt}}@example.test", "password": "Brigid@2026", "role": "cashier" }
```

Expect **201**

```js
pm.test('Status is 201', () => pm.response.to.have.status(201));
pm.environment.set('user_id', pm.response.json().data.id);
```

### 6.3 Bad inputs
- Same body with `"password": "short"` -- **400**, `details.password`
- Same body with `"role": "nurse"` -- **400**, `details.role`
- Reuse an email that already exists (ex. `jed@gmail.com`) -- **409**

### 6.4 Deactivate, then login as them
`PATCH {{base_url}}/users/{{user_id}}` with `{ "is_active": false }`, expect **200**.
Then login with that account, expect **403** `ACCOUNT_INACTIVE`

### 6.5 Reset password
`PATCH {{base_url}}/users/{{user_id}}` with `{ "is_active": true, "password": "NewPass@2026" }`, expect **200**.
Login with the new password works, the old one gets **401**

### 6.6 Admin cant lock themself out
`PATCH {{base_url}}/users/1` with `{ "is_active": false }` -- **409**

### 6.7 Wrong role
Login as front desk. `GET {{base_url}}/users` -- **403**

## 7. Patients (FR-03 to FR-07) -- login as front desk

### 7.1 Register
`POST {{base_url}}/patients`

```json
{ "first_name": "Qa", "last_name": "Patient", "birthdate": "1999-01-01", "sex": "female",
  "contact_no": "09170000099", "email": "qa.patient@example.test", "allergies": "None" }
```

Expect **201** and a patient no. like `P-2026-00003`

```js
pm.test('Status is 201', () => pm.response.to.have.status(201));
const d = pm.response.json().data;
pm.test('Patient no. format', () => pm.expect(d.patient_no).to.match(/^P-\d{4}-\d{5}$/));
pm.environment.set('patient_id', d.id);
```

### 7.2 Missing fields and bad values
- `{}` -- **400** with `first_name`, `last_name`, `birthdate`, `sex` in details
- `"birthdate": "2999-01-01"` -- **400** (cant be born in the future)
- `"email": "not-an-email"` -- **400**

### 7.3 Search by name and by patient no.
`GET {{base_url}}/patients?search=Qa` then `?search=P-2026` -- both **200** and include the new patient

### 7.4 View one, view a missing one
`GET {{base_url}}/patients/{{patient_id}}` -- **200**. `GET {{base_url}}/patients/99999` -- **404**

### 7.5 Update contact
`PATCH {{base_url}}/patients/{{patient_id}}` with `{ "contact_no": "09179999999", "address": "Binan, Laguna" }` -- **200**

### 7.6 Archive then restore (FR-07)
`PATCH {{base_url}}/patients/{{patient_id}}` with `{ "is_archived": true }` -- **200**, then same with `false` -- **200**.
The record stays the same id, nothing gets deleted

### 7.7 Roles
- Cashier `GET {{base_url}}/patients/{{patient_id}}` -- **200** (cashier can view)
- Cashier `POST {{base_url}}/patients` -- **403**
- Pharmacist `GET {{base_url}}/patients?search=Qa` -- **403**

## 8. Doctors and departments (FR-13 to FR-17)

### 8.1 Lists (any role)
`GET {{base_url}}/departments` and `GET {{base_url}}/doctors?department_id=1` -- both **200**.
`GET {{base_url}}/doctors?duty_status=on_duty` -- **200**, only on duty doctors

### 8.2 Weekly schedule (admin)
`PUT {{base_url}}/doctors/1/schedule`

```json
{ "day_of_week": 1, "start_time": "08:00", "end_time": "12:00", "slot_minutes": 30 }
```

Expect **200**. Days are `0` = Sunday to `6` = Saturday. `"day_of_week": 7` -- **400**.
`"start_time": "13:00", "end_time": "12:00"` -- **400**

### 8.3 Duty status
- Admin `PATCH {{base_url}}/doctors/1/duty-status` with `{ "duty_status": "on_duty" }` -- **200**
- `{ "duty_status": "sleeping" }` -- **400**
- Login as doctor, same request on their own id `1` -- **200**. Front desk -- **403**

### 8.4 Edit doctor, assign department (admin)
`PATCH {{base_url}}/doctors/1` with `{ "specialty": "General Medicine", "department_id": 1 }` -- **200**

### 8.5 Workload report (FR-17, admin)
`GET {{base_url}}/reports/doctor-workload?from=2026-12-01&to=2026-12-31` -- **200**, each row has
`patients_today` and `patients_in_range`

## 9. Appointments (FR-08 to FR-12) -- login as front desk

### 9.1 Free slots
`GET {{base_url}}/doctors/1/slots?date={{next_monday}}` -- **200**, a list of `start_at` / `end_at`

### 9.2 Book
`POST {{base_url}}/appointments`

```json
{ "patient_id": {{patient_id}}, "doctor_id": 1, "date": "{{next_monday}}", "time": "09:00" }
```

Expect **201** and an appointment no. like `A-2026-00003`. `calendar_sync` is `synced` if Google works,
`pending` if not, both are ok here (section 9.7 covers Google)

```js
pm.test('Status is 201', () => pm.response.to.have.status(201));
const d = pm.response.json().data;
pm.test('Appointment no. format', () => pm.expect(d.appointment_no).to.match(/^A-\d{4}-\d{5}$/));
pm.environment.set('appointment_id', d.id);
```

### 9.3 Blocked bookings (FR-10)
- Same request again -- **409** (slot taken)
- `"time": "18:00"` -- **400** "Doctor is not available at that time."
- A past date -- **400**
- Doctor set to `off_duty` first (8.3 with `"off"`) then book -- **400**. Set it back to `on_duty` after

### 9.4 Reschedule (FR-12)
`PATCH {{base_url}}/appointments/{{appointment_id}}` with `{ "date": "{{next_monday}}", "time": "10:00" }` -- **200**

### 9.5 Cancel needs a reason (FR-11)
Book another one at `11:00` first, then
- `PATCH {{base_url}}/appointments/{id}/status` with `{ "status": "cancelled" }` -- **400**, `details.cancel_reason`
- with `{ "status": "cancelled", "cancel_reason": "Patient asked" }` -- **200**. The 11:00 slot shows up in 9.1 again

### 9.6 List
`GET {{base_url}}/appointments?date={{next_monday}}` -- **200**. Login as doctor, same request only shows
their own appointments

### 9.7 Google Calendar (needs working Google keys and a test calendar on the doctor)
- After 9.2 the event shows on the doctor's calendar with title like `BRIGID A-2026-00003, ...`, Manila time,
  the patient email as guest and **no diagnosis**
- After 9.4 the event moved, after 9.5 the cancelled one is gone
- With Google keys removed from `.env`, booking still gives **201** with `calendar_sync: pending`. Put the keys
  back then `POST {{base_url}}/appointments/{{appointment_id}}/calendar-syncs` -- **200** with `synced`

## 10. Visits (FR-18, FR-29)

### 10.1 Check-in opens the visit and invoice (front desk)
`POST {{base_url}}/visits` with `{ "appointment_id": {{appointment_id}} }` -- **201**, has `visit_id` and `invoice_id`.
Run it again -- still **201** with the same ids (no double invoice)

```js
pm.test('Status is 201', () => pm.response.to.have.status(201));
const d = pm.response.json().data;
pm.environment.set('visit_id', d.visit_id);
pm.environment.set('new_invoice_id', d.invoice_id);
```

### 10.2 Prescription with 2 medicines (doctor)
Login as doctor. `POST {{base_url}}/visits/{{visit_id}}/prescriptions`

```json
{ "items": [
  { "medicine_id": 1, "quantity": 2, "instructions": "1 tab after meals" },
  { "medicine_id": 2, "quantity": 1, "instructions": "once a day" }
] }
```

Expect **201**. `{ "items": [] }` -- **400**

### 10.3 Close the visit with a diagnosis
- `PATCH {{base_url}}/visits/{{visit_id}}` with `{ "status": "closed" }` -- **400** (diagnosis needed to close)
- `{ "status": "closed", "diagnosis": "Common cold", "notes": "Rest 3 days" }` -- **200**
- Same again -- **409** (already closed)
- Front desk `GET {{base_url}}/patients/{{patient_id}}/history` -- **200**, shows the diagnosis

### 10.4 Roles
Front desk `PATCH {{base_url}}/visits/{{visit_id}}` -- **403**. Doctor `POST {{base_url}}/visits` -- **403**

## 11. Pharmacy (FR-24 to FR-28) -- login as pharmacist

### 11.1 Add a medicine
`POST {{base_url}}/medicines`

```json
{ "name": "QA Paracetamol", "dosage_form": "Tablet", "strength": "500 mg", "unit_price": 3.50, "reorder_level": 20 }
```

Expect **201**, save `medicine_id`. Missing `name` -- **400**

### 11.2 Edit it
`PATCH {{base_url}}/medicines/{{medicine_id}}` with `{ "unit_price": 4.00 }` -- **200**

### 11.3 Stock delivery and correction (FR-25)
- `POST {{base_url}}/medicines/{{medicine_id}}/stock-movements` with
  `{ "reason": "delivery", "batch_no": "QA-B1", "change_qty": 100, "expiry_date": "2027-12-31" }` -- **201**, has `batch_id`
- `{ "reason": "correction", "batch_id": <batch_id>, "change_qty": -5 }` -- **201**
- `{ "reason": "delivery", "batch_no": "QA-B2", "change_qty": -5, "expiry_date": "2027-12-31" }` -- **400** (delivery cant be negative)

### 11.4 Low stock and expiring (FR-26, FR-28)
`GET {{base_url}}/medicines?low_stock=1` and `GET {{base_url}}/medicine-batches?expiring_within=30` -- both **200**

### 11.5 Dispense (FR-27)
`GET {{base_url}}/prescriptions?status=pending` -- **200**, find the one for `{{visit_id}}` and save its id as
`prescription_id`. Then `PATCH {{base_url}}/prescriptions/{{prescription_id}}/status` with `{ "status": "dispensed" }` -- **200**.
Run it again -- **200**, but the invoice lines only get added once (check 12.2)

### 11.6 Roles
Doctor `GET {{base_url}}/medicines` -- **200**. Doctor `POST {{base_url}}/medicines` -- **403**. Cashier `GET {{base_url}}/prescriptions` -- **403**

## 12. Billing, cash (FR-29, FR-30, FR-32, FR-33) -- login as cashier

### 12.1 Unpaid list
`GET {{base_url}}/invoices?status=unpaid` -- **200**, has `{{new_invoice_id}}`

### 12.2 Invoice detail
`GET {{base_url}}/invoices/{{new_invoice_id}}` -- **200**. Lines are the consultation fee + 2 medicine lines from 11.5
(not 4), and `total_amount` is the sum

### 12.3 Add a lab charge (FR-30)
`POST {{base_url}}/invoices/{{new_invoice_id}}/items` with
`{ "item_type": "lab", "description": "CBC", "quantity": 1, "unit_price": 250 }` -- **201**, total goes up by 250.
`"item_type": "medicine"` -- **400** (only lab or other here)

### 12.4 Cash payment (FR-32)
`POST {{base_url}}/invoices/{{new_invoice_id}}/payments`, no body -- **200**, invoice is paid. Again -- **409** "already paid"

### 12.5 Receipt (FR-33)
`GET {{base_url}}/invoices/{{new_invoice_id}}/receipt` -- **200** with the lines and total. On an unpaid invoice -- **409**

### 12.6 Pay before the visit is done
Pay an invoice whose visit is still open or has a pending prescription -- **409** with a message saying what to do first

## 13. Staff (FR-19 to FR-23)

### 13.1 Clock in and out (general staff)
Login as general staff. `POST {{base_url}}/shifts`, no body -- **201** (or **409** "already clocked in" if the seed shift is open,
clock out first). Save the id, then `PATCH {{base_url}}/shifts/{id}` -- **200**. Clock out again -- **409**

### 13.2 Availability (FR-22)
`PATCH {{base_url}}/staff/1/availability` with `{ "availability": "on_break" }` -- **200**. `"sleeping"` -- **400**.
Their own profile only: another staff member's id -- **403** or **404**

### 13.3 Assign a task (FR-20, admin)
Login as admin. `POST {{base_url}}/tasks` with
`{ "assigned_to": 1, "title": "QA restock", "location": "Ward 1", "due_at": "{{next_monday}} 10:00:00" }` -- **201**, save `task_id`

### 13.4 Task status (FR-21, general staff)
Login as general staff. `GET {{base_url}}/tasks?assigned_to=me` -- **200**, has the task.
`PATCH {{base_url}}/tasks/{{task_id}}/status` with `in_progress` then `done` -- both **200**. `"finished"` -- **400**

### 13.5 Duty roster (FR-23, admin)
`GET {{base_url}}/staff?date=2026-12-08` -- **200**, grouped into `nurse`, `janitor`, `clerk`

## 14. Alerts, reports, dashboard (FR-34 to FR-38)

### 14.1 Emergency alert (FR-34, any role)
Login as front desk. `POST {{base_url}}/alerts`

```json
{ "alert_type": "emergency", "code": "Code Blue", "room": "ER-2", "patient_id": {{patient_id}} }
```

Expect **201**, save `alert_id`. Emergency without `room` -- **400**

### 14.2 Delivery notice (FR-35)
`{ "alert_type": "delivery", "message": "Meds arrived", "department_ids": [1] }`
- as front desk -- **403**
- as pharmacist or admin -- **201**

### 14.3 Active alerts and acknowledge (FR-36)
Login as doctor. `GET {{base_url}}/alerts?status=active` -- **200**, has `{{alert_id}}`.
`POST {{base_url}}/alerts/{{alert_id}}/acknowledgements` -- **200**.
Login as front desk (the sender), `GET {{base_url}}/alerts?status=active` shows who acknowledged and when

### 14.4 Resolve
- Cashier `PATCH {{base_url}}/alerts/{{alert_id}}` with `{ "status": "resolved" }` -- **403** (not the sender)
- Front desk (sender) same request -- **200**. Admin can resolve anyone's

### 14.5 Shift report and dashboard (FR-37, FR-38, admin)
- `GET {{base_url}}/reports/shift?date=2026-12-08&shift=day` -- **200** with staff on duty, tasks done, alerts.
  `shift=lunch` -- **400**
- `GET {{base_url}}/dashboard` -- **200** with `appointments_today`, `unpaid_invoices`, `low_stock_medicines`, `active_alerts`
- Front desk `GET {{base_url}}/dashboard` -- **403**

## 15. Cross-module acceptance checks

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
