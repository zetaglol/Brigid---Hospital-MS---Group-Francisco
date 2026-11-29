# BRIGID — Hospital Management System (Group Francisco)

Staff-only hospital management system covering 7 modules and 38 functional requirements (see our SRS for the full specs). Uses Google Calendar for appointment scheduling and PayPal Sandbox for payments.

**Tech stack:** HTML, Tailwind CSS, vanilla JS, PHP 8.1+ (no framework), MySQL (XAMPP), Postman

## Local Setup

1. Clone the repo into your XAMPP `htdocs` folder (e.g., `C:\xampp\htdocs\Brigid`). You can name the folder whatever you want since paths are relative.
2. Open the XAMPP Control Panel and start **Apache** and **MySQL**.
3. Open `http://localhost/phpmyadmin`, go to **Import**, and run `database/brigid_db.sql` first, followed by `database/seed_dev_passwords.sql`.
   - If you need to do a fresh re-import later, drop the existing `brigid_db` first (*Operations -> Drop the database*).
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

Check-in opens the visit and creates its invoice. Close the visit and dispense any pending prescriptions before recording a cash payment. The workspace displays calendar sync status. Google Calendar sync and the PayPal checkout screen are outside the current workspace flow.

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
