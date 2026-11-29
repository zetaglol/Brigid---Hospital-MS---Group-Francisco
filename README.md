# BRIGID — Hospital Management System (Group Francisco)

BRIGID is a staff-only hospital management system with role-based workspaces, Google Calendar for appointments, and PayPal Sandbox for payments. The Group Francisco SRS lists the full requirements.

**Tech stack:** HTML, Tailwind CSS, vanilla JS, PHP 8.1+ (no framework), MySQL (XAMPP), Postman

## Local Setup

1. Clone the repo into your XAMPP `htdocs` folder (e.g., `C:\xampp\htdocs\Brigid`). You can name the folder whatever you want since paths are relative.
2. Open the XAMPP Control Panel and start **Apache** and **MySQL**.
3. Open `http://localhost/phpmyadmin`, go to **Import**, and run `database/brigid_db.sql` first, followed by `database/seed_dev_passwords.sql`.
   - For an existing BRIGID database, back it up and import `database/migrate_srs.sql` to add the new fields and initialize yearly counters from existing records.
4. Copy `.env.example` and rename it to `.env` in the project root. If you're using XAMPP's default MySQL setup (`root` with no password), you don't need to touch the DB settings. Check our GC or PM for the Google and PayPal API keys.
5. Visit `http://localhost/Brigid/` and sign in with a BRIGID staff account. Use `http://localhost/Brigid/public/setup.html` or `http://localhost/Brigid/api/v1/health` for setup checks.
6. For API testing, all test cases are documented in `docs/API-TESTS.md`. Sebastian maintains the shared Postman collection based on that file.

### Dev Accounts

Password for all test accounts is `Brigid@2026`.

| Email | Role |
| --- | --- |
| `jed@gmail.com` | admin |
| `shanley@gmail.com` | front_desk |
| `reyes@gmail.com` | doctor |
| `ezekiel@gmail.com` | general_staff |
| `vincent@gmail.com` | pharmacist |
| `jiro@gmail.com` | cashier |

## Project Structure

The staff workspace uses the migrated SIA frontend in `public/`. Apache serves the compiled CSS directly. To regenerate it after changing the frontend, run `npm ci` and `npm run build` from `public/`.

Front Desk check-in opens a visit and its invoice. The doctor records the diagnosis and any prescription items before closing the visit. Pharmacy dispenses pending prescriptions before the cashier records cash or starts a PayPal Sandbox payment.

Set each doctor's Google Calendar ID in **Doctors → Edit doctor**. The hospital OAuth token needs permission to edit events on that calendar. Appointments save as **Calendar pending** if Google is unavailable. Front Desk and Admin can retry from the appointment list. Calendar sync and invites should be tested with a dedicated calendar and test guest addresses.

For PayPal Sandbox, the cashier opens the approval link in a separate tab, approves with a sandbox buyer account, then returns to BRIGID to capture and print the receipt. Set `PAYPAL_RETURN_URL` to the full URL of `public/paypal-return.html` when workstations use a LAN address. After a PayPal outage, cash is available whenever BRIGID can rule out an earlier capture.

Export the database from phpMyAdmin daily as specified in NFR-12.

Schedules use Sunday `0` through Saturday `6`. Shift reports use Manila time and the default windows Day 06:00–14:00, Evening 14:00–22:00, and Night 22:00–06:00 the following day.

- `api/index.php` — entry point for all `/api/v1/...` requests
- `api/lib/` — shared utilities (env, db, request/response, auth, rate limiting, router, PayPal)
- `api/routes/` — one route file per module (stick to your assigned module's file)
- `database/` — schema (`brigid_db.sql`, maintained by Ronel) and dev seed data
- `public/` — frontend pages and assets (Jed & Vincent)
- `docs/` — `API-TESTS.md` and QA references (Sebastian)
- `.env.example` — environment variable template

## Adding an Endpoint

Open your module's file inside `api/routes/`. The endpoints you need to build (from SRS 7.3) are listed in the comments at the top.

```php
$router->get('/patients/{id}', function (Request $req) {
    return DB::one('SELECT * FROM patients WHERE id = ?', [$req->id()])
        ?? throw ApiError::notFound('Patient not found.');
}, roles: ['front_desk', 'doctor', 'cashier']);
```

Auth (`401`), role checks (`403`), and rate limiting (`429`) are already handled by the router before your handler runs, so just focus on the module logic.

A few things to keep in mind:
- Returning a value sends a `200` response wrapped as `{"data": ...}`. For `201`, return `Response::created($data)`.
- For errors, throw `ApiError`—for example `ApiError::notFound()`, `ApiError::conflict('...')`, or `ApiError::validation(['email' => 'is required'])`. It automatically formats the response to match the SRS (`{"error":{"code":"NOT_FOUND","message":"Patient not found."}}`).
- Read input using `$req->id()`, `$req->param('orderId')`, `$req->query('search')`, `$req->input('first_name')`, or `$req->require(['first_name', 'last_name'])`. - The logged-in user is available in `$req->user` (`id`, `full_name`, `email`, `role`, plus `doctor_id` or `staff_profile_id` if applicable).
- Use `DB::one`, `DB::all`, `DB::run`, and `DB::insert` with `?` placeholders for all queries (NFR-08). If an action writes to more than one table, wrap it in `DB::transaction(function () { ... })`.
- Payment routes should pass `bucket: 'payment'` so they're rate-limited to 10 req/min instead of the default 120.

### Error Codes

| Status | Code | Meaning |
| --- | --- | --- |
| 400 | `VALIDATION_ERROR`, `INVALID_JSON`, `INVALID_ID` | Bad or missing input |
| 401 | `UNAUTHENTICATED`, `INVALID_CREDENTIALS` | Not logged in or wrong credentials |
| 403 | `FORBIDDEN`, `ACCOUNT_INACTIVE` | Insufficient role or deactivated account |
| 404 | `NOT_FOUND` | Route or record doesn't exist |
| 405 | `METHOD_NOT_ALLOWED` | Wrong HTTP method |
| 409 | `CONFLICT` | Duplicate entry or record is still referenced |
| 429 | `RATE_LIMITED` | Rate limit hit (check `Retry-After` header) |
| 500 | `INTERNAL_ERROR`, `DATABASE_ERROR`, `PAYPAL_ERROR`, `PAYPAL_NOT_CONFIGURED` | Server error (details only shown when `APP_DEBUG=true`) |

## Git & Team Workflow

- No direct pushes to `main`—everything goes through pull requests. Ezekiel reviews API PRs, Jed reviews frontend screens.
- Use one branch per feature (e.g., `feat/patients-api`, `feat/booking-screen`).
- Start commit messages with the FR number (e.g., `FR-03: register patient`).
- Never commit your `.env` file.
