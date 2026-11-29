# BRIGID - Hospital Management System by Group Francisco

Hospital management system for one hospital, staff only. 7 modules, 38 FRs, uses Google Calendar for
appointments and PayPal Sandbox for payments. Full details are in our SRS

**Stack:** HTML, Tailwind CSS, vanilla JS · PHP 8.1+ (no framework) · MySQL on XAMPP · Postman

## Setup

1. **Clone it into htdocs.** ex. `C:\xampp\htdocs\Brigid`. Folder name doesnt matter, links are relative
2. **Start XAMPP.** Turn on **Apache** and **MySQL** in the Control Panel
3. **Import the database.** Go to <http://localhost/phpmyadmin> > **Import**, import `database/brigid_db.sql`
   first then `database/seed_dev_passwords.sql`.
   If you need to re-import, drop the old `brigid_db` first (Operations > Drop the database)
4. **Make your `.env`.** Copy `.env.example` and rename the copy to `.env` (same folder).
   If your MySQL is still the default (root, no password) you dont need to change anything yet.
   Google and PayPal keys, check PM/GC
5. **Check if it works.** Open <http://localhost/Brigid/>, every row should say OK, found or connected.
   You can also open <http://localhost/Brigid/api/v1/health>
6. **Postman.** Test cases are in `docs/API-TESTS.md`, Sebastian makes the shared collection from that

**Sample logins** (password is `Brigid@2026` for all, test data only):

| Email | Role |
| --- | --- |
| jed@gmail.com | admin |
| shanley@gmail.com | front_desk |
| reyes@gmail.com | doctor |
| ezekiel@gmail.com | general_staff |
| vincent@gmail.com | pharmacist |
| jiro@gmail.com | cashier |

## Folders

```
api/
  index.php        all /api/v1/... requests go here
  lib/             shared stuff: env, db, response, request, auth, ratelimit, router, paypal
  routes/          1 file per module -- only add endpoints in YOUR module's file
database/          brigid_db.sql (Ronel), seed_dev_passwords.sql
public/            front end (Jed and Vincent)
docs/              API-TESTS.md, Postman test cases for QA (Sebastian)
.env.example       copy this to .env, all keys say SECRET CODE here
```

## Writing an endpoint

Open your module's file in `api/routes/`, the endpoints you need to make (from SRS 7.3) are listed on top. Example:

```php
$router->get('/patients/{id}', function (Request $req) {
    return DB::one('SELECT * FROM patients WHERE id = ?', [$req->id()])
        ?? throw ApiError::notFound('Patient not found.');
}, roles: ['front_desk', 'doctor', 'cashier']);
```

The router already checks login (401), role (403) and rate limit (429) before your function runs,
so you only write the actual module stuff.

- **Return something** and it gets sent as `{"data": ...}` with 200. For 201 use `Response::created($data)`
- **Throw `ApiError`** when something's wrong, ex. `ApiError::notFound()`, `ApiError::conflict('...')`,
  `ApiError::validation(['email' => 'is required'])`. It comes out in the SRS format
  `{"error":{"code":"NOT_FOUND","message":"Patient not found."}}`
- **Getting input:** `$req->id()`, `$req->param('orderId')`, `$req->query('search')`,
  `$req->input('first_name')`, `$req->require(['first_name', 'last_name'])`
- **Who's logged in:** `$req->user` has `id`, `full_name`, `email`, `role`, and `doctor_id` or
  `staff_profile_id` if they have one
- **Database:** `DB::one`, `DB::all`, `DB::run`, `DB::insert`. Always use `?` placeholders (NFR-08).
  If one action saves to more than 1 table, wrap it in `DB::transaction(function () { ... })`
- **Payment endpoints** need `bucket: 'payment'` (10 requests/min instead of 120)

| Status | Code | When |
| --- | --- | --- |
| 400 | VALIDATION_ERROR, INVALID_JSON, INVALID_ID | Bad input |
| 401 | UNAUTHENTICATED, INVALID_CREDENTIALS | Not logged in or wrong login |
| 403 | FORBIDDEN, ACCOUNT_INACTIVE | Wrong role or deactivated account |
| 404 | NOT_FOUND | Endpoint or record doesnt exist |
| 405 | METHOD_NOT_ALLOWED | Wrong method (GET/POST etc.) |
| 409 | CONFLICT | Duplicate, or other records still use it |
| 429 | RATE_LIMITED | Too many requests this minute, check Retry-After |
| 500 | INTERNAL_ERROR, DATABASE_ERROR, PAYPAL_ERROR, PAYPAL_NOT_CONFIGURED | Server side problem (details only show if APP_DEBUG=true) |

## Team rules

- `main` only changes thru pull requests. Ezekiel checks API code, Jed checks screens
- 1 branch per feature ex. `feat/patients-api`, `feat/booking-screen`
- Commit messages start with the FR ex. `FR-03: register patient`
- Never commit `.env`. Keys are sent privately, not in the gc
