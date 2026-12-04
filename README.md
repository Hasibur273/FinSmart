# FinSmart — Smart Digital Banking & Financial Analytics Platform

FinSmart is a full-stack PHP & MySQL digital banking web application featuring role-based Customer and Administrator portals, atomic P2P transfers, fraud monitoring, savings goals, monthly budgets, scheduled transfers, smart loans, support tickets, and security audit logging.

---

## Features

### Customer Portal
- **Dashboard & Analytics**: Account balances, 6-month cashflow overview, category spending insights, and low-balance alerts.
- **Accounts Management**: Open Checking (`0.50% APY`), High-Yield Savings (`4.25% APY`), or Business (`1.50% APY`) accounts and adjust daily transfer limits.
- **Deposits, Withdrawals & Bills**: Atomic balance updates with reference numbers, digital receipts ([receipts/view.php](receipts/view.php)), and CSV statement exports ([transactions/export_csv.php](transactions/export_csv.php)).
- **Instant P2P Transfers**: Live recipient account verification ([transactions/lookup_account.php](transactions/lookup_account.php)), daily transfer limits, row-level locking (`FOR UPDATE`), and automated fraud risk evaluation.
- **Savings Goals & Monthly Budgets**: Create savings milestones and track category spending limits (`Food`, `Bills`, `Education`, `Shopping`, `Others`).
- **Scheduled Standing Orders**: Set one-time, daily, weekly, monthly, or yearly transfers.
- **Smart Loans**: Estimate EMI and apply for Personal, Home, Auto, Education, or Business loans; make repayments once approved.
- **Profile, Security & Support**: Update KYC details, change passwords, review personal security activity, view notifications, and submit support tickets.

### Administrator Portal
- **Operations Dashboard**: System-wide deposits, transaction volume, pending customer/account approvals, manual admin deposits, and fraud alert management.
- **User & Account Management**: Approve/reject customer registrations, suspend/activate users, adjust account balances, and freeze/close accounts.
- **Transaction & Loan Underwriting**: Review/reverse flagged transactions and approve/disburse or reject loan applications.
- **Cron Operations & Audit Trail**: Trigger scheduled transfers and monthly interest accrual from the admin UI or CLI, and inspect system `audit_logs`.
- **Support Inbox**: Respond to and resolve customer support tickets.

---

## Technologies Used

- **Backend**: PHP 8+ (strict types, PDO with prepared statements & `ERRMODE_EXCEPTION`, Bcrypt password hashing, CSRF protection)
- **Database**: MySQL 8.0+ / MariaDB 10.4+ (`InnoDB`, `utf8mb4`)
- **Frontend**: HTML5, CSS3, Bootstrap 5.3, Bootstrap Icons 1.11, Chart.js, Vanilla JavaScript
- **Local Server Stack**: XAMPP (Apache + MariaDB/MySQL + PHP)

---

## XAMPP Installation & Setup

### 1. Place Project in `htdocs`
Clone or copy the repository into your XAMPP `htdocs` directory so the folder path is:
```text
C:\xampp\htdocs\FinSmart
```
*(If placed directly in a custom web root, [config/config.php](config/config.php) auto-detects `BASE_URL`.)*

### 2. Start Apache & MySQL
1. Open the **XAMPP Control Panel**.
2. Start **Apache** and **MySQL** (port `3306`).

### 3. Verify Database Configuration
Default local XAMPP credentials are configured in [config/config.php](config/config.php):
- **Host**: `localhost`
- **Port**: `3306`
- **Database**: `finsmart_db`
- **Username**: `root`
- **Password**: *(empty)*

Update those constants in [config/config.php](config/config.php) if your local MySQL server uses a non-empty password or custom port.

---

## Database Import & Migration Instructions

### Option A — Fresh Install via phpMyAdmin (Recommended for Evaluation)
1. Open `http://localhost/phpmyadmin`.
2. Click **Import**, select [database/finsmart.sql](database/finsmart.sql), and execute it.
   - This creates the `finsmart_db` database, all **11 required application tables** (`users`, `accounts`, `transactions`, `savings_goals`, `monthly_budgets`, `scheduled_transfers`, `fraud_alerts`, `notifications`, `loans`, `support_tickets`, `audit_logs`), the `schema_migrations` tracking table, and synthetic demo seed data.
3. Optionally run the idempotent migration runner to record migration checksums in `schema_migrations` (safe to run multiple times without deleting or overwriting data):
   ```powershell
   C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php
   ```

### Option B — Fresh Install or Non-Destructive Upgrade via CLI Migrations
If you want to create missing tables or upgrade an existing database without overwriting user data:
```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php
```
All SQL files in [database/migrations/](database/migrations) use `CREATE TABLE IF NOT EXISTS` and `database/migrate.php` blocks destructive `DROP`/`TRUNCATE`/`DELETE` statements.

### Verify Database & Schema Health
Run the CLI verification check:
```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\test_db.php
```
Or sign in as an **Administrator** and visit `http://localhost/FinSmart/test_db.php` in your browser.

---

## Running the Project & Demo Logins

Open the application in your browser:
```text
http://localhost/FinSmart/
```

The sign-in page (`http://localhost/FinSmart/login.php`) includes quick-fill buttons for local evaluation, or you can use these synthetic demo accounts from [database/finsmart.sql](database/finsmart.sql):

| Role | Email | Password | Status |
| :--- | :--- | :--- | :--- |
| **Administrator** | `admin@finsmart.com` | `Admin@123` | Approved / Active |
| **Customer (Alice)** | `alice@finsmart.com` | `Customer@123` | Approved / Active |
| **Customer (Bob)** | `bob@finsmart.com` | `Customer@123` | Approved / Active |
| **Customer (Clara)** | `clara@finsmart.com` | `Customer@123` | Pending Approval |
| **Customer (Devon)** | `devon@finsmart.com` | `Customer@123` | Rejected / Suspended |

### Running Scheduled Background Jobs (Optional)
You can trigger scheduled transfers and monthly interest calculation either from **Admin Portal → Cron Operations** ([admin/reports.php](admin/reports.php)) or via CLI:
```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\cron\process_scheduled_transfers.php
C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\cron\calculate_interest.php
```

---

## REST API Architecture

> [!NOTE]
> **Internal Application API Scope**: FinSmart's `/api/v1/` endpoints form an **internal application REST API** built to power the FinSmart customer web portal (`customer/*` pages) and local API demonstrations. It does **not** connect to any external bank, card network, or third-party payment gateway; all balances, transfers, loans, and alerts operate on FinSmart's local MySQL (`finsmart_db`) ledger.

### Core Design Principles
- **Resource-Oriented Endpoints**: Versioned JSON endpoints live under [api/v1/](api/v1/) and reuse FinSmart's existing PDO database singleton, business validation, fraud monitoring, notification creation, and audit logging.
- **Standard HTTP Methods**: Endpoints strictly enforce allowed HTTP methods (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`) via `api_require_method()` and `api_dispatch_methods()` in [api/v1/_bootstrap.php](api/v1/_bootstrap.php). Unsupported methods return `405 Method Not Allowed` with an `Allow` response header.
- **Standardized JSON Request & Response Envelope**:
  - Write requests (`POST`, `PUT`, `PATCH`, and optional `DELETE` bodies) accept `Content-Type: application/json` payloads up to 64 KB (`api_parse_json_body()`), returning `400 INVALID_JSON`, `413 PAYLOAD_TOO_LARGE`, or `415 UNSUPPORTED_MEDIA_TYPE` on invalid payloads.
  - All responses emit `Content-Type: application/json; charset=utf-8`, `X-Content-Type-Options: nosniff`, and `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`:
    - **Success**: `{ "success": true, "data": { ... } }` (HTTP `200 OK` or `201 Created`)
    - **Error**: `{ "success": false, "error": { "code": "...", "message": "...", "details": { ... } } }` (HTTP `400`, `401`, `403`, `404`, `405`, `409`, `413`, `415`, `422`, `500`, or `503`)
- **Authentication & Session Handling**:
  - Uses FinSmart's existing **same-origin PHP session cookies** (`session.use_strict_mode=1`, `session.cookie_httponly=1`, `session.use_only_cookies=1` in [config/config.php](config/config.php)) rather than stateless JWT/API keys.
  - Protected endpoints call `api_require_auth()` or `api_require_customer()`, which re-queries `finsmart_db.users` on every request to ensure the user still exists, has `approval_status = 'approved'`, `account_status = 'active'`, and holds the required role (`customer` for customer portal resources).
  - Successful API logins call `session_regenerate_id(true)` to prevent session fixation.
  - After session validation (or updates in `profile.php`), `api_release_session_lock()` calls `session_write_close()` so concurrent `fetch()` requests from the dashboard or portal UI do not block each other on PHP's session file lock.
- **CSRF Protection**:
  - Every state-changing API request (`POST`, `PUT`, `PATCH`, `DELETE`) requires an `X-CSRF-Token` HTTP header validated in constant time (`hash_equals()`) against `$_SESSION['csrf_token']` via `api_require_csrf()`.
  - Clients obtain the token from `GET /api/v1/auth/csrf.php`. Login and logout rotate `$_SESSION['csrf_token']`. Missing or invalid tokens return `403 Forbidden` with error code `CSRF_INVALID`.
- **Shared Transaction Engine & Idempotency**:
  - Monetary write endpoints (`deposit.php`, `withdraw.php`, `transfer.php`, `bill-payment.php`) use [api/v1/transactions/_common.php](api/v1/transactions/_common.php) to delegate directly to `finsmart_execute_transaction()` in [includes/transaction_engine.php](includes/transaction_engine.php), ensuring identical InnoDB `FOR UPDATE` row-level locking, daily transfer limit checks, low-balance alerts, fraud evaluation, and audit logs as traditional PHP form submissions.
  - Monetary `POST` endpoints support an optional `Idempotency-Key` header (`8–128` chars matching `[A-Za-z0-9._-]`). Replaying the exact same request within 24 hours returns `200 OK` with `"idempotent_replay": true`; reusing the same key with different parameters returns `409 IDEMPOTENCY_CONFLICT`.
- **Internal Helper Protection**: [api/v1/_bootstrap.php](api/v1/_bootstrap.php) and [api/v1/transactions/_common.php](api/v1/transactions/_common.php) are blocked from direct HTTP access via `.htaccess` rules and explicit `403 FORBIDDEN` PHP guards.

---

## API Endpoints Reference (`api/v1/`)

All endpoints are served relative to `http://localhost/FinSmart/api/v1/`.

The `api/v1/` directory contains **24 files** in total: **20 HTTP-callable REST endpoints** (4 public/guest endpoints, 2 session-authenticated endpoints for any role, and 14 customer-session endpoints), **2 protected internal PHP helpers** (`_bootstrap.php` and `transactions/_common.php`), and **2 `.htaccess` access-control files**.

### 1. Discovery & Authentication
| Endpoint | Methods | Auth | CSRF Required | Description & Query/Body Notes |
| :--- | :--- | :--- | :--- | :--- |
| `/api/v1/index.php` | `GET` | Public | No | Returns API metadata (`name`, `version`, `authentication`, `authenticated`, `currency`) and core discovery endpoint list. |
| `/api/v1/auth/csrf.php` | `GET` | Public / Session | No | Returns `{ csrf_token, header_name: "X-CSRF-Token" }` for the current PHP session. |
| `/api/v1/auth/login.php` | `POST` | Public | Yes | Authenticates an approved, active user (`customer` or `admin`) with JSON `{ email, password }`, regenerates session ID, rotates CSRF token, and writes an audit log. |
| `/api/v1/auth/register.php` | `POST` | Guest Only | Yes | Registers a new customer (`approval_status = 'pending'`) and creates an initial frozen/pending account (`checking`, `savings`, or `business`). Returns `409 ALREADY_AUTHENTICATED` if already signed in. |
| `/api/v1/auth/me.php` | `GET` | Authenticated (`customer` or `admin`) | No | Returns the sanitized profile of the currently signed-in user. |
| `/api/v1/auth/logout.php` | `POST` | Authenticated (`customer` or `admin`) | Yes | Logs out the active session, destroys session data, and rotates the CSRF token. |

### 2. Customer Banking Resources & Analytics
| Endpoint | Methods | Auth | CSRF Required | Description & Query/Body Notes |
| :--- | :--- | :--- | :--- | :--- |
| `/api/v1/dashboard.php` | `GET` | Customer Session | No | Aggregated dashboard payload: account balances, low-balance alerts, monthly inflow/outflow, 6-month cashflow trend, expense breakdown, budget guard summary, savings goals summary, active scheduled transfer count, unread notifications count, and recent transactions. Optional `?expense_month=YYYY-MM`. |
| `/api/v1/accounts.php` | `GET` | Customer Session | No | Lists owned bank accounts and balance summary. Optional filters: `?account_id=<id>` (or `?id=<id>`), `?status=active\|frozen\|closed`, `?account_type=checking\|savings\|business`. |
| `/api/v1/transactions.php` | `GET` | Customer Session | No | Paginated transaction ledger for the authenticated customer. Optional filters: `?page=`, `?per_page=` (`1–50`, default `15`), `?account_id=`, `?type=deposit\|transfer\|received`, `?status=completed\|pending\|failed\|reversed`, `?category=Food\|Bills\|Education\|Shopping\|Others`, `?q=`, `?date_from=YYYY-MM-DD`, `?date_to=YYYY-MM-DD`. |

### 3. Customer Financial Transactions (Atomic + Idempotent)
| Endpoint | Methods | Auth | CSRF Required | Description & Request Fields |
| :--- | :--- | :--- | :--- | :--- |
| `/api/v1/transactions/deposit.php` | `POST` | Customer Session | Yes (`Idempotency-Key` supported) | Credits an owned active/approved account. Body: `{ account_id, amount, category?, description? }`. |
| `/api/v1/transactions/withdraw.php` | `POST` | Customer Session | Yes (`Idempotency-Key` supported) | Debits an owned active/approved account (`transaction_type = 'transfer'` in ledger). Body: `{ account_id, amount, category?, description? }`. |
| `/api/v1/transactions/transfer.php` | `POST` | Customer Session | Yes (`Idempotency-Key` supported) | Atomic P2P transfer with deadlock-safe row locking, daily transfer limit enforcement, low-balance alerts, and fraud risk evaluation. Body: `{ from_account_id, to_account_number, amount, category?, description? }`. |
| `/api/v1/transactions/bill-payment.php` | `POST` | Customer Session | Yes (`Idempotency-Key` supported) | Processes a utility/service bill payment from an owned active/approved account. Body: `{ account_id, biller_name, amount, category?, description? }`. |

### 4. Customer Portal Modules
| Endpoint | Methods | Auth | CSRF Required | Description & Supported Actions |
| :--- | :--- | :--- | :--- | :--- |
| `/api/v1/goals.php` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` | Customer Session | Write methods | Manage savings goals (`?id=<id>` for single get/update/delete). `PATCH` supports `action: "add_savings"` (incrementing `current_amount`) or partial field edits. |
| `/api/v1/budgets.php` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` | Customer Session | Write methods | Manage monthly category budgets (`Food`, `Bills`, `Education`, `Shopping`, `Others`). Supports `?month=YYYY-MM` and `?id=<id>`. `POST` upserts by `(user_id, category, budget_month)`. |
| `/api/v1/scheduled-transfers.php` | `GET`, `POST`, `PATCH`, `DELETE` | Customer Session | Write methods | List (`?status=all\|active\|paused\|completed\|cancelled\|failed` or `?id=`), create (`once`, `daily`, `weekly`, `monthly`, `yearly`), pause/resume/cancel (`PATCH` with `{ status }`), and delete non-active (`cancelled`/`failed`/`completed`) records (`DELETE`). |
| `/api/v1/loans.php` | `GET`, `POST` | Customer Session | `POST` | List owned loans + `LOAN_RATES` or fetch `?id=<id>`; submit a new `pending` loan application (`POST` blocks customer-supplied `status`/`reviewed_by`/`reviewed_at`). |
| `/api/v1/notifications.php` | `GET`, `PATCH` | Customer Session | `PATCH` | List notifications (`?limit=`, `?unread_only=1\|true`, or `?id=`) and mark one (`?id=`) or all (`{ "mark_all": true }`) as read. |
| `/api/v1/profile.php` | `GET`, `PUT`, `PATCH` | Customer Session | `PUT`, `PATCH` | Read and update safe KYC fields (`full_name`, `phone`, `address`, `date_of_birth`, `national_id`; returns masked `national_id_masked`). Blocks privileged fields (`role`, `approval_status`, `account_status`, `email`, `password_hash`). |
| `/api/v1/support.php` | `GET`, `POST`, `PATCH` | Customer Session | `POST`, `PATCH` | List/view own tickets (`?id=`), create a support ticket (`POST`), and edit `subject`/`message` on `open` tickets (`PATCH`; blocks `status`, `admin_reply`, `user_id`). |

> [!NOTE]
> **PHP-Handled Workflows**: Password changes ([customer/profile.php](customer/profile.php)), loan repayments and account-funded goal contributions ([transactions/process.php](transactions/process.php)), live recipient lookup ([transactions/lookup_account.php](transactions/lookup_account.php)), CSV exports ([transactions/export_csv.php](transactions/export_csv.php)), printable receipts ([receipts/view.php](receipts/view.php)), and all Administrator Portal actions ([admin/](admin/)) continue to run via standard PHP endpoints.

---

## Sample JSON Requests & Responses

### 1. Login (`POST /api/v1/auth/login.php`)

**Headers**:
```http
Content-Type: application/json
Accept: application/json
X-CSRF-Token: <token from GET /api/v1/auth/csrf.php>
```

**Request Body**:
```json
{
  "email": "alice@finsmart.com",
  "password": "Customer@123"
}
```

**Response (`200 OK`)**:
```json
{
  "success": true,
  "data": {
    "user": {
      "id": 2,
      "full_name": "Alice Johnson",
      "email": "alice@finsmart.com",
      "role": "customer",
      "approval_status": "approved",
      "account_status": "active",
      "last_login_at": "2026-12-04 18:30:00"
    }
  }
}
```

### 2. Deposit (`POST /api/v1/transactions/deposit.php`)

**Headers**:
```http
Content-Type: application/json
Accept: application/json
X-CSRF-Token: <session csrf token>
Idempotency-Key: fs-dep-20261204-0001
```

**Request Body**:
```json
{
  "account_id": 1,
  "amount": 500.00,
  "category": "Others",
  "description": "API Demo Deposit"
}
```

**Response (`201 Created`)**:
```json
{
  "success": true,
  "data": {
    "action": "deposit",
    "reference_no": "TXN20261204A1B2C3",
    "transaction_id": 10,
    "account_id": 1,
    "account_number": "FS1000001001",
    "category": "Others",
    "description": "API Demo Deposit",
    "amount": 500,
    "formatted_amount": "৳500.00 BDT",
    "balance_before": 8450.75,
    "balance_after": 8950.75,
    "formatted_balance_after": "৳8,950.75 BDT",
    "low_balance_warning": false,
    "idempotent_replay": false
  }
}
```

### 3. P2P Fund Transfer (`POST /api/v1/transactions/transfer.php`)

**Headers**:
```http
Content-Type: application/json
Accept: application/json
X-CSRF-Token: <session csrf token>
Idempotency-Key: fs-trf-20261204-0001
```

**Request Body**:
```json
{
  "from_account_id": 1,
  "to_account_number": "FS1000002001",
  "amount": 250.00,
  "category": "Bills",
  "description": "Shared utility split"
}
```

**Response (`201 Created`)**:
```json
{
  "success": true,
  "data": {
    "action": "transfer",
    "reference_no": "TXN20261204D4E5F6",
    "transaction_id": 11,
    "account_id": 1,
    "account_number": "FS1000001001",
    "category": "Bills",
    "description": "Shared utility split",
    "amount": 250,
    "formatted_amount": "৳250.00 BDT",
    "balance_before": 8950.75,
    "balance_after": 8700.75,
    "formatted_balance_after": "৳8,700.75 BDT",
    "low_balance_warning": false,
    "idempotent_replay": false,
    "to_account_number": "FS1000002001",
    "recipient_name": "Bob Martinez",
    "fraud_status": {
      "risk_level": "low",
      "label": "Normal",
      "flagged": false
    }
  }
}
```

**Sample Error Response (`403 Forbidden` / `422 Unprocessable Entity`)**:
```json
{
  "success": false,
  "error": {
    "code": "CSRF_INVALID",
    "message": "Invalid or missing X-CSRF-Token header."
  }
}
```

---

## Frontend API Integration (`assets/js/api-client.js`)

The frontend connects to the PHP REST API through a shared client library and module-specific progressive enhancement scripts loaded in [includes/footer.php](includes/footer.php):

1. **Base URL Discovery**: [includes/header.php](includes/header.php) injects `<meta name="base-url" content="<?= e(BASE_URL) ?>">`, allowing [assets/js/api-client.js](assets/js/api-client.js) to resolve `/api/v1/...` paths reliably whether FinSmart is hosted under `/FinSmart` or a custom root.
2. **Global Fetch Wrapper (`window.FinSmartAPI`)**:
   - Sends `fetch()` requests with `credentials: 'same-origin'` so the browser attaches FinSmart's `HttpOnly` PHP session cookie automatically.
   - Serializes request bodies as JSON (`Content-Type: application/json`, `Accept: application/json`) and throws structured `FinSmartApiError` instances (`status`, `code`, `payload`, `details`) on errors.
   - **In-Memory CSRF Management**: Calls `GET /api/v1/auth/csrf.php` on demand, caches and deduplicates the token in memory (never storing tokens or secrets in `localStorage` or `sessionStorage`), attaches `X-CSRF-Token` to `POST`/`PUT`/`PATCH`/`DELETE` requests, and performs at most **one** automatic token refresh and retry if the server returns `403 CSRF_INVALID`.
   - **Client-Side Idempotency**: Automatically generates a unique `Idempotency-Key` (using `crypto.randomUUID()` when available) for `FinSmartAPI.transactions.deposit()`, `withdraw()`, `transfer()`, and `billPayment()`. Network failures are never retried blindly, and portal transaction scripts reuse the same key for identical retry submissions after uncertain outcomes.
   - **Namespaced API Methods**: Exposes `FinSmartAPI.auth`, `accounts`, `transactions`, `dashboard`, `goals`, `budgets`, `scheduledTransfers`, `notifications`, `profile`, `loans`, and `support`.
3. **Progressive Portal Modules (`assets/js/portal-*.js`)**:
   - Loaded for authenticated customer sessions in [includes/footer.php](includes/footer.php) while preserving native PHP `POST` handlers (such as [transactions/process.php](transactions/process.php)) as fallbacks:
     - [assets/js/portal-dashboard.js](assets/js/portal-dashboard.js) → `customer/dashboard.php` (`GET /api/v1/dashboard.php`)
     - [assets/js/portal-transactions.js](assets/js/portal-transactions.js) → `customer/transactions.php` (`GET /api/v1/transactions.php`)
     - [assets/js/portal-deposit.js](assets/js/portal-deposit.js) → `customer/deposit_withdraw.php` (`POST /api/v1/transactions/deposit.php`)
     - [assets/js/portal-withdraw.js](assets/js/portal-withdraw.js) → `customer/deposit_withdraw.php` (`POST /api/v1/transactions/withdraw.php`)
     - [assets/js/portal-billpayment.js](assets/js/portal-billpayment.js) → `customer/deposit_withdraw.php` (`POST /api/v1/transactions/bill-payment.php`)
     - [assets/js/portal-transfer.js](assets/js/portal-transfer.js) → `customer/transfer.php` (`POST /api/v1/transactions/transfer.php`)
     - [assets/js/portal-goals.js](assets/js/portal-goals.js) → `customer/goals.php` & `customer/analytics.php` (`/api/v1/goals.php`)
     - [assets/js/portal-budgets.js](assets/js/portal-budgets.js) → `customer/budgets.php` & `customer/analytics.php` (`/api/v1/budgets.php`)
     - [assets/js/portal-scheduled.js](assets/js/portal-scheduled.js) → `customer/scheduled.php` (`/api/v1/scheduled-transfers.php`)
     - [assets/js/portal-loans.js](assets/js/portal-loans.js) → `customer/loans.php` (`/api/v1/loans.php`)
     - [assets/js/portal-nonmonetary.js](assets/js/portal-nonmonetary.js) → Notifications, Customer KYC Profile (`customer/profile.php`), and Support Tickets (`customer/support.php`)

---

## API Testing Instructions (University Demonstration)

Ensure **Apache** and **MySQL** are running in XAMPP and `finsmart_db` has been imported from [database/finsmart.sql](database/finsmart.sql).

### Option A — Live Browser & DevTools Demonstration (Recommended)
1. Open `http://localhost/FinSmart/login.php` and sign in as **Alice** (`alice@finsmart.com` / `Customer@123`).
2. Open Browser Developer Tools (`F12`) → **Network** tab → filter by **Fetch/XHR**.
3. Navigate across **Dashboard**, **Transactions**, **Deposit / Withdraw**, and **Transfer** to demonstrate live JSON calls to `/api/v1/dashboard.php`, `/api/v1/transactions.php`, `/api/v1/auth/csrf.php`, `/api/v1/transactions/deposit.php`, and `/api/v1/transactions/transfer.php` (including `X-CSRF-Token` and `Idempotency-Key` request headers).
4. You can also open `http://localhost/FinSmart/api/v1/index.php` and `http://localhost/FinSmart/api/v1/accounts.php` directly in the authenticated browser tab to show live JSON responses.

### Option B — Command-Line Testing in Windows PowerShell (`Invoke-RestMethod`)
Run these commands in Windows PowerShell using `-WebSession $session` to preserve the PHP session cookie across requests:

```powershell
# 1. Public API discovery endpoint
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/index.php" -Method Get | ConvertTo-Json -Depth 5

# 2. Verify protected endpoint rejects unauthenticated access (returns HTTP 401 UNAUTHORIZED)
try {
    Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/accounts.php" -Method Get
} catch {
    $_.ErrorDetails.Message
}

# 3. Fetch a session cookie and CSRF token
$csrfRes = Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/auth/csrf.php" -Method Get -SessionVariable session
$csrf = $csrfRes.data.csrf_token

# 4. Sign in as Alice via POST /api/v1/auth/login.php
$loginBody = @{ email = "alice@finsmart.com"; password = "Customer@123" } | ConvertTo-Json
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/auth/login.php" -Method Post `
  -WebSession $session -ContentType "application/json" `
  -Headers @{ "X-CSRF-Token" = $csrf } -Body $loginBody | ConvertTo-Json -Depth 5

# 5. Refresh CSRF token (login rotates the session CSRF token)
$csrf = (Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/auth/csrf.php" -Method Get -WebSession $session).data.csrf_token

# 6. Read authenticated customer profile, accounts, and dashboard summary
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/auth/me.php" -Method Get -WebSession $session | ConvertTo-Json -Depth 5
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/accounts.php" -Method Get -WebSession $session | ConvertTo-Json -Depth 5
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/dashboard.php" -Method Get -WebSession $session | ConvertTo-Json -Depth 5

# 7. Perform a deposit with X-CSRF-Token and Idempotency-Key
$depBody = @{ account_id = 1; amount = 500.00; category = "Others"; description = "CLI Demo Deposit" } | ConvertTo-Json
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/transactions/deposit.php" -Method Post `
  -WebSession $session -ContentType "application/json" `
  -Headers @{ "X-CSRF-Token" = $csrf; "Idempotency-Key" = "demo-deposit-001" } -Body $depBody | ConvertTo-Json -Depth 5

# 8. Replay the same Idempotency-Key (returns 200 OK with idempotent_replay: true, no double credit)
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/transactions/deposit.php" -Method Post `
  -WebSession $session -ContentType "application/json" `
  -Headers @{ "X-CSRF-Token" = $csrf; "Idempotency-Key" = "demo-deposit-001" } -Body $depBody | ConvertTo-Json -Depth 5

# 9. Perform a P2P transfer from Alice (account_id 1) to Bob (FS1000002001)
$trfBody = @{ from_account_id = 1; to_account_number = "FS1000002001"; amount = 250.00; category = "Bills"; description = "CLI Demo Transfer" } | ConvertTo-Json
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/transactions/transfer.php" -Method Post `
  -WebSession $session -ContentType "application/json" `
  -Headers @{ "X-CSRF-Token" = $csrf; "Idempotency-Key" = "demo-transfer-001" } -Body $trfBody | ConvertTo-Json -Depth 5

# 10. Sign out
Invoke-RestMethod -Uri "http://localhost/FinSmart/api/v1/auth/logout.php" -Method Post `
  -WebSession $session -Headers @{ "X-CSRF-Token" = $csrf } | ConvertTo-Json -Depth 5
```

---

## Project Structure

```text
FinSmart/
├── admin/                      # Admin portal pages (dashboard, users, accounts, loans, transactions, reports, support)
├── api/
│   └── v1/                     # Internal PHP REST API v1 (JSON endpoints, session auth, X-CSRF-Token)
│       ├── .htaccess           # Blocks direct HTTP access to _bootstrap.php
│       ├── _bootstrap.php      # Shared API bootstrap, auth/role guards, CSRF verification, JSON helpers
│       ├── index.php           # API discovery & health metadata endpoint
│       ├── accounts.php        # Customer accounts & balance summary endpoint
│       ├── budgets.php         # Monthly budgets CRUD endpoint
│       ├── dashboard.php       # Customer dashboard summary & analytics endpoint
│       ├── goals.php           # Savings goals CRUD & add_savings endpoint
│       ├── loans.php           # Loan listing & pending application endpoint
│       ├── notifications.php   # Notification listing & mark-read endpoint
│       ├── profile.php         # Safe customer KYC profile read/update endpoint
│       ├── scheduled-transfers.php # Scheduled standing-order endpoint
│       ├── support.php         # Customer support tickets endpoint
│       ├── transactions.php    # Paginated & filtered transaction history endpoint
│       ├── auth/
│       │   ├── csrf.php        # Session CSRF token endpoint
│       │   ├── login.php       # JSON session login endpoint
│       │   ├── logout.php      # JSON session logout endpoint
│       │   ├── me.php          # Authenticated user profile endpoint
│       │   └── register.php    # Customer registration endpoint (pending admin approval)
│       └── transactions/
│           ├── .htaccess       # Blocks direct HTTP access to _common.php
│           ├── _common.php     # Write-transaction adapter (Idempotency-Key + shared transaction engine)
│           ├── bill-payment.php # Utility bill payment endpoint
│           ├── deposit.php     # Account deposit endpoint
│           ├── transfer.php    # Atomic P2P fund transfer endpoint
│           └── withdraw.php    # Account withdrawal endpoint
├── assets/
│   ├── css/style.css           # Custom fintech stylesheet
│   ├── images/                 # SVG brand & hero assets
│   └── js/
│       ├── api-client.js       # Shared fetch() REST client (window.FinSmartAPI, CSRF & Idempotency-Key)
│       ├── portal-billpayment.js   # Bill payment page integration
│       ├── portal-budgets.js       # Monthly budget guard integration
│       ├── portal-dashboard.js     # Customer dashboard API integration
│       ├── portal-deposit.js       # Deposit form API integration
│       ├── portal-goals.js         # Savings goals API integration
│       ├── portal-loans.js         # Smart loans application API integration
│       ├── portal-nonmonetary.js   # Notifications, KYC profile & support tickets integration
│       ├── portal-scheduled.js     # Scheduled transfers API integration
│       ├── portal-transactions.js  # Transaction history API integration
│       ├── portal-transfer.js      # P2P transfer form API integration
│       ├── portal-withdraw.js      # Withdrawal form API integration
│       └── script.js               # General UI helpers & interactive EMI/form utilities
├── config/                     # App configuration and PDO database singleton
├── cron/                       # CLI/Admin scheduled transfer & interest processors
├── customer/                   # Customer portal pages (dashboard, accounts, transfer, loans, goals, budgets, etc.)
├── database/                   # Full schema + seed SQL (finsmart.sql), migrate.php, and numbered migrations
├── includes/                   # Auth guards, shared helpers, schema health guard, layout templates, transaction_engine.php, modules
├── receipts/                   # Printable transaction receipt viewer
├── transactions/               # PHP POST fallback processor (process.php), account lookup, CSV export
├── index.php                   # Public landing page & interactive EMI estimator
├── login.php                   # Role-based sign-in page
├── register.php                # Customer registration (pending admin approval)
├── logout.php                  # Session termination
└── test_db.php                 # Admin/CLI database & schema diagnostic page
```
