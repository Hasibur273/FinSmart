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

## Project Structure

```text
FinSmart/
├── admin/              # Admin portal pages (dashboard, users, accounts, loans, transactions, reports, support)
├── assets/             # CSS, JS, and SVG brand assets
├── config/             # App configuration and PDO database singleton
├── cron/               # CLI/Admin scheduled transfer & interest processors
├── customer/           # Customer portal pages (dashboard, accounts, transfer, loans, goals, budgets, etc.)
├── database/           # Full schema + seed SQL (finsmart.sql), migrate.php, and numbered migrations
├── includes/           # Auth guards, shared helpers, schema health guard, layout templates, modules
├── receipts/           # Printable transaction receipt viewer
├── transactions/       # Atomic transaction processor, account lookup API, CSV export
├── index.php           # Public landing page & interactive EMI estimator
├── login.php           # Role-based sign-in page
├── register.php        # Customer registration (pending admin approval)
├── logout.php          # Session termination
└── test_db.php         # Admin/CLI database & schema diagnostic page
```
