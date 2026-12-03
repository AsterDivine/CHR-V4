# Centralized Procurement Tracking and Financial Monitoring System
### Commission on Human Rights – Cordillera Administrative Region (CHR-CAR)
**Undergraduate College Capstone — 50% Working-System Prototype**

---

## 1. Project Overview & Prototype Purpose
This prototype represents the **50% working-system submission** for the capstone project titled **"Centralized Procurement Tracking and Financial Monitoring System for CHR-CAR"**. 

It focuses **exclusively on the core functional modules** necessary to prove the four foundational architectural concepts of the study:
1. **Centralized:** All core procurement information, specifications, bidder quotations, and status history are stored in **ONE MySQL database** (`chr_procurement`).
2. **Connected:** Clear 2-way data flow:
   $$\text{React Interface} \longrightarrow \text{PHP API Endpoint} \longrightarrow \text{MySQL Database} \longrightarrow \text{PHP JSON Response} \longrightarrow \text{React Interface}$$
3. **Real-Time Synchronization:** Creating records, changing status, or submitting quotations immediately updates the screens and triggers recalculation of procurement savings without delay.
4. **Transparent & Auditable:** All stakeholders can track Approved Budgets for Contracts (ABC), winning quotation amounts, realized savings ($$\text{ABC} - \text{Awarded Amount}$$), supplier quotations, and chronological transaction history.

---

## 2. Scope & Authentication Notice
In accordance with the 50% submission guidelines:
- **Authentication & Authorization are temporarily out of scope (scheduled as future features).**
- There is **no login screen**, **no registration form**, **no session handling**, and **no password hashing/management**.
- The interface provides a **simple prototype switcher** at the top allowing evaluators to toggle seamlessly between:
  - **CHR Personnel View** (Administrative, evaluation, workflow, and financial monitoring)
  - **Bidder View** (Public notices, RFQ discovery, quotation submission, and status tracking)

---

## 3. The 10 Core Modules Built

| # | Module Name | Primary User | Purpose & Description |
|---|---|---|---|
| **1** | **CHR Dashboard** | CHR Personnel | High-level summary KPI cards (Total Procurements, Active/Open, Under Evaluation, Awarded, Total ABC, Awarded Amount, Realized Savings), quick action buttons, and recent activity tables. |
| **2** | **Procurement Form** | CHR Personnel | Create and Edit procurement records with Reference Number, Project Title, Description, Mode, ABC, Deadline, and dynamic line-item specifications. |
| **3** | **Procurement Table** | CHR Personnel | Centralized master table displaying all registered projects. Filter by status (`Draft`, `Published / Open`, `Under Evaluation`, `Awarded`, `Completed`), keyword search, and quick status actions. |
| **4** | **Procurement Details** | CHR Personnel | Full breakdown of a single procurement project: specifications, financial transparency card, status tracker, bid table, and transaction history. |
| **5** | **Bidder Opportunities** | Bidder / Supplier | Publicly accessible catalog of active notices published by CHR-CAR. Bidders can review specifications and click *"Submit Quotation"*. |
| **6** | **Bidder Quotation Form** | Bidder / Supplier | Clean quotation submission form where suppliers enter company name, representative, contact details, price proposal, and compliance notes without logging in. |
| **7** | **CHR Bid Table** | CHR Personnel | Tabulated review of all received quotations with price comparisons against ABC. Includes the **"Select Winning Bid"** action which automatically records the contract award and calculates savings. |
| **8** | **Procurement Status Tracker** | CHR Personnel | Visual milestone tracker across 9 statutory stages (Purchase Request &rarr; Request for Quotation &rarr; Abstract &rarr; BAC Resolution &rarr; Notice of Award &rarr; Purchase Order &rarr; Notice to Proceed &rarr; Delivery & Inspection &rarr; Payment & Completion). |
| **9** | **Simple Financial Monitoring** | CHR Personnel | Regional financial ledger tracking total allocated budget, committed contracts, realized procurement savings ($$\text{ABC} - \text{Awarded Amount}$$), and savings rates. |
| **10** | **Transaction History** | CHR Personnel | Immutable chronological audit trail table logging all creation, status transitions, bidder submissions, and award decisions. |

---

## 4. Technology Stack (Strictly Plain / Pure)

- **Frontend:** React (Vite SPA) using JavaScript (JSX), **semantic HTML5** (`<header>`, `<nav>`, `<main>`, `<section>`, `<article>`, `<aside>`, `<form>`, `<fieldset>`, `<legend>`, `<label>`, `<table>`, `<thead>`, `<tbody>`, `<th scope="col">`), and **plain CSS** (`src/index.css`).
- **Backend:** **Pure / Plain PHP 8.x** with PDO (PHP Data Objects) and prepared statements. (No Laravel, Symfony, Node backend, or Express).
- **Database:** **MySQL 5.7+ / MariaDB 10.4+** (`database/schema.sql`).
- **HTTP Transport:** Native browser `fetch()` API.

---

## 5. Local Setup Instructions

### Step 1: Database Setup
1. Start MySQL using **XAMPP**, **MariaDB**, or native MySQL command line.
2. Import the schema file:
   ```bash
   mysql -u root -p < database/schema.sql
   ```
   *(Or open phpMyAdmin at `http://localhost/phpmyadmin`, create/select database `chr_procurement`, and import `database/schema.sql`).*

### Step 2: Run the PHP Backend (No Apache Required)
As specified in the student guidelines, pure PHP can be run directly using PHP's built-in development server:
```bash
# Navigate to the project root and start PHP on port 8000:
php -S localhost:8000
```
*Alternatively, you may place the project in `C:\xampp\htdocs\chr-procurement-system` and run Apache.*

### Step 3: Run the React Frontend
```bash
# In another terminal window:
npm install
npm run dev
```
Open your browser at `http://localhost:3000`.

---

## 6. Student Defense Guide: Key Functions & Connections

Every function across PHP and React includes clear docblock comments explaining its purpose, caller, endpoint, and MySQL table.

### Example PHP Connection (`api/config/database.php`):
```php
/**
 * Opens the connection to the CHR procurement MySQL database.
 * Used by: get_procurements.php, create_procurement.php,
 * update_procurement.php, create_bid.php, and update_status.php.
 * Connects to: MySQL Database 'chr_procurement'
 * Database tables affected: procurements, procurement_items, bids, transaction_history.
 */
function connectDatabase() { ... }
```

### Example React Fetch Connection (`src/services/api.js`):
```javascript
/**
 * Loads all procurement records from the PHP backend.
 * Used by: ProcurementTable.jsx, CHRDashboard.jsx, and BidderOpportunities.jsx.
 * Connects to: /api/procurements/get_procurements.php
 * Database table affected: Reads from procurements, bids, and procurement_items.
 */
export async function loadProcurements(status = '') { ... }
```

### The Automatic Savings Calculation Formula:
When CHR Personnel clicks **"Select Winning Bid"** (`api/procurements/select_bid.php`):
$$\text{Procurement Savings} = \text{ABC (Approved Budget for the Contract)} - \text{Awarded Bid Amount}$$
The backend sets `awarded_amount`, computes `savings`, updates `status = 'Awarded'`, advances `current_stage = 'Notice of Award'`, and logs the award into `transaction_history` in a single atomic database transaction.

---

## 7. AI Assistance: Online AI Mode vs. Offline Demo Mode

The AI Assistance panel (`src/components/AiAssistancePanel.jsx`) works on both **Procurement Details** and **Export Procurement** and supports two explicit modes through `POST /api/procurements/ai_review.php`:

| Feature | Online AI Mode | Offline Demo Mode |
|---|---|---|
| **Internet / Gemini API** | Calls Google Gemini (`gemini-3.5-flash-lite` or configured `GEMINI_MODEL`) via PHP cURL | **Zero** outbound internet or Gemini API requests (`GEMINI_API_KEY` not required) |
| **Live MySQL Data** | Reads actual MySQL records & runs deterministic Automated Validation first | Reads actual MySQL records & runs deterministic Automated Validation first |
| **Source of Review Text** | Freshly generated Google Gemini structured JSON (`live_gemini`) | Local JSON store (`api/data/offline_demo_ai_reviews.json`) matched strictly by exact `reference_no` |
| **Unmatched Records** | Analyzed freshly by Google Gemini | Never borrows another record's sample; displays **live rule-based Automated Validation only** (`rule_based_validation_only`) |
| **Edited Record Detection** | Always reflects current MySQL values | Compares a live SHA-256 record fingerprint against the saved review and flags **Outdated** (`is_outdated: true`) if the record changed |
| **Database Mutations** | Strictly read-only (`SELECT` only) | Strictly read-only (`SELECT` only) |

### Response Provenance Labels
The UI clearly distinguishes four response origins and never silently substitutes a dummy response as newly generated AI output:
1. **Live Google Gemini AI** (`live_gemini`) — Real-time response generated online by Google Gemini.
2. **Saved Gemini Review • Demo Data** (`saved_gemini_review`) — Actual successful Gemini response captured earlier while online for a fictional demo record.
3. **Simulated Sample • Demo Data** (`simulated_sample_review`) — Manually prepared sample matching the Gemini JSON schema for offline demonstration prior to live capture.
4. **Rule-Based Validation Only • Not AI** (`rule_based_validation_only`) — Live deterministic PHP/MySQL validation findings shown when Offline Demo Mode has no matching saved review.

### Non-Destructive Demo Scenarios Setup
Import the 5 fictional demonstration scenarios **without deleting, resetting, or overwriting any existing procurement records**:
```bash
# 1. Ensure the BURS/DV document details migration has been applied
mysql -u root -p chr_procurement < database/migrations/001_document_details.sql

# 2. Import the 5 fictional demo scenarios (safe to run multiple times)
mysql -u root -p chr_procurement < database/seeds/offline_demo_scenarios.sql
```

The 5 fictional scenarios included are:
1. `CHR-CAR-DEMO-2026-001` — Consistent financial information (balanced BURS/DV, Non-VAT)
2. `CHR-CAR-DEMO-2026-002` — Amount exceeding the Approved Budget for the Contract (ABC)
3. `CHR-CAR-DEMO-2026-003` — Incomplete BURS and DV document details
4. `CHR-CAR-DEMO-2026-004` — Inconsistent contract, savings, BURS, and DV payable amounts
5. `CHR-CAR-DEMO-2026-005` — Completed procurement transaction with VAT, ADA reference, and Official Receipt

### Capturing Real Gemini Responses Before Your Offline Defense (Recommended)
While internet access is available and `GEMINI_API_KEY` is configured on the PHP server:
1. Open any of the 5 fictional demo records (`CHR-CAR-DEMO-2026-001` to `005`) in **Procurement Details** or **Export Procurement**.
2. Keep **Online AI** selected, check **"Save successful Gemini response to local Offline Demo store"**, and click **Analyze Record**.
3. Once Gemini succeeds, PHP automatically saves the verified response and current SHA-256 fingerprint into `api/data/offline_demo_ai_reviews.json` as `saved_gemini_review`.
4. During your offline defense, switching to **Offline Demo** will replay that saved real Gemini response clearly labeled as demonstration data.

---

## 8. Testing Completely Offline for Capstone Defense

### Offline Frontend Asset Audit
All frontend styling, typography, icons, and scripts are 100% local (zero external CDN requests):
- `index.html` loads no external fonts, CSS, or scripts.
- `src/index.css` uses native OS system fonts (`-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif`).
- Icons (`lucide-react`) and React bundles are served locally from `node_modules` by Vite.

### Step-by-Step Offline Verification Checklist
1. **Start local services while still offline (or before disconnecting):**
   - Start **MySQL** (XAMPP/MariaDB/local MySQL service).
   - Start the **PHP built-in server** in Terminal 1: `php -S localhost:8000`
   - Start the **Vite dev server** in Terminal 2: `npm run dev`
2. **Disconnect the computer from the internet** (turn off Wi-Fi / unplug Ethernet / enable Airplane Mode).
3. **Reload `http://localhost:3000`** and verify the entire interface renders cleanly with zero broken fonts, icons, or styles.
4. **Verify Core Offline Modules:**
   - **Procurement Management & Transaction History**: Create or edit a procurement record and confirm updates persist in MySQL and appear in Transaction History.
   - **Automated Procurement Validation**: Open `CHR-CAR-DEMO-2026-002` and `CHR-CAR-DEMO-2026-004` and confirm live PHP/MySQL deterministic errors and review warnings appear immediately without internet access.
   - **Excel Export (`.xlsx`)**: Open `/chr/export`, select `CHR-CAR-DEMO-2026-001` or `CHR-CAR-DEMO-2026-005`, and export BURS, DV, and Combined BURS & DV Excel workbooks offline.
5. **Verify Online AI Failure Handling (While Disconnected):**
   - On `CHR-CAR-DEMO-2026-002`, leave the AI Assistance panel in **Online AI** mode and click **Analyze Record**.
   - Confirm an error alert explains that Gemini is unreachable (no silent dummy response) and presents a **"Switch to Offline Demo Mode"** button.
6. **Verify Offline Demo Mode Behaviors:**
   - Click **Switch to Offline Demo Mode** (or toggle **Offline Demo** directly) on `CHR-CAR-DEMO-2026-002` and confirm the saved/simulated demo review loads with its demonstration provenance badge.
   - **Outdated Detection Test**: Edit the ABC or awarded amount on one of the demo records, return to **Offline Demo** mode, reload the review, and confirm the **"Saved Demonstration Review Is Outdated"** warning banner appears.
   - **Unmatched Record Test**: Open an existing non-demo procurement (e.g., `CHR-CAR-2024-001` or a newly created record), switch to **Offline Demo**, click **Load Offline Demo Review**, and confirm ONLY live **Rule-Based Automated Validation** results appear with no borrowed sample AI text.

---

## 9. Login, Authentication, and Role-Based Access Control (Offline Native PHP Sessions)

The system enforces authentication using **native PHP sessions** (`CHR_CAR_SESSION`, `HttpOnly`, `SameSite=Lax`, automatic `Secure` on HTTPS), **MySQLi prepared statements**, **`password_hash()` / `password_verify()`**, per-session **CSRF tokens (`X-CSRF-Token`)**, and failed-login rate limiting — with **zero external auth dependencies** so login works 100% offline.

### Supported User Roles (Strictly Two)
1. **`chr_personnel`** — Full access to CHR Personnel pages and endpoints (Dashboard, Procurement Records, Create/Edit Procurement, Bids Evaluation, Financial Monitoring, Transaction History, Automated Validation, Online/Offline AI Review, and BURS/DV Excel Export).
2. **`bidder`** — Scoped access to Bidder pages and endpoints only (Open Opportunities, Submit Quotation linked to their account's `bids.user_id`, and My Submitted Quotations showing strictly their own account's bids).

Users log in with their **User ID** and **Password** only. The system reads their assigned role directly from the MySQL `users` table and routes them automatically — manual role selection and role switching are disabled.

### Step 1: Apply Non-Destructive Database Migration (`004`)
Run the non-destructive migration to create the `users` table and add the nullable `bids.user_id` foreign key (existing historical bids remain untouched with `user_id = NULL`):

```bash
mysql -u root -p chr_procurement < database/migrations/004_create_users_and_bid_owner.sql
```

### Step 2: Create Local Accounts via CLI (No Hardcoded Passwords)
Use the CLI-only helper script `scripts/create_demo_users.php` so passwords are entered interactively (or piped via `--password-stdin`) and hashed with `password_hash(..., PASSWORD_DEFAULT)`:

```bash
# Option A: Guided setup for a fictional demo set (1 CHR Personnel + 2 Bidders)
php scripts/create_demo_users.php --demo-set

# Option B: Create a single account interactively
php scripts/create_demo_users.php

# Option C: Non-interactive single account creation using stdin password
printf '%s' 'YourChosenPassword' | php scripts/create_demo_users.php \
  --user-id=CHR-001 \
  --full-name="Maria Elena D. Santos" \
  --role=chr_personnel \
  --password-stdin
```

### Role-Based Access Control (RBAC) Endpoint Matrix
Every HTTP endpoint enforces native PHP session authentication via reusable helpers in `api/helpers/auth.php` (`requireAuth()`, `requireRole()`, `requireCsrfToken()`), returning **HTTP 401** when unauthenticated and **HTTP 403** when unauthorized or missing a valid CSRF token:

| Endpoint | Method | Permitted Role(s) | CSRF Required | Server-Side Data & Audit Behavior |
| --- | --- | --- | --- | --- |
| `/api/auth/login.php` | `POST` | Public (rate-limited) | No | Verifies `user_id` + `password_verify()`, checks `is_active = 1`, regenerates session ID, returns safe profile + `csrf_token`. |
| `/api/auth/logout.php` | `POST` | Authenticated | Yes (when logged in) | Destroys PHP session and invalidates cookie. |
| `/api/auth/me.php` | `GET` | Authenticated | No | Re-verifies active account in MySQL; returns profile + `csrf_token` or HTTP `401`. |
| `/api/procurements/get_dashboard_summary.php` | `GET` | `chr_personnel` | No | Internal KPI totals & recent logs. |
| `/api/procurements/get_financial_summary.php` | `GET` | `chr_personnel` | No | Internal financial ledger & savings totals. |
| `/api/procurements/get_history.php` | `GET` | `chr_personnel` | No | Full internal `transaction_history` audit trail. |
| `/api/procurements/create_procurement.php` | `POST` | `chr_personnel` | Yes | Creates procurement & logs actor (`[Actor: Full Name \| ID \| Role]`). |
| `/api/procurements/update_procurement.php` | `POST` | `chr_personnel` | Yes | Updates procurement & logs actor in `transaction_history`. |
| `/api/procurements/update_status.php` | `POST` | `chr_personnel` | Yes | Validates status allowlist, updates status & logs actor. |
| `/api/procurements/select_bid.php` | `POST` | `chr_personnel` | Yes | Awards winning bid, computes savings & logs actor. |
| `/api/procurements/validate_procurement.php` | `GET` | `chr_personnel` | No | Automated deterministic PHP/MySQL validation checks. |
| `/api/procurements/ai_review.php` | `POST` | `chr_personnel` | Yes | Protects **both** Online Gemini AI and Offline AI Demo Mode. |
| `/api/documents/get_document_details.php` | `GET` | `chr_personnel` | No | Reads BURS/DV draft fields. |
| `/api/documents/save_document_details.php` | `POST` | `chr_personnel` | Yes | Saves BURS/DV draft & logs actor via `audit.php`. |
| `/api/documents/export_documents.php` | `GET` | `chr_personnel` | No | Streams populated BURS/DV `.xlsx` & logs actor via `audit.php`. |
| `/api/procurements/get_procurements.php` | `GET` | `chr_personnel`, `bidder` | No | `bidder` receives **only** minimal public fields for Open procurements (`budget_source`, `awarded_amount`, `savings`, `total_bids`, `awarded_bidder_name` are excluded at SQL level). |
| `/api/procurements/get_procurement.php` | `GET` | `chr_personnel`, `bidder` | No | `bidder` receives minimal public fields for Open opportunities only (non-Open returns HTTP `403`; bids, history, and internal financials are never queried or sent). |
| `/api/procurements/get_bids.php` | `GET` | `chr_personnel`, `bidder` | No | `bidder` is strictly filtered via prepared statement `WHERE b.user_id = ?` (authenticated session ID); internal `potential_savings`, other bidders' bids, and historical `NULL` bids are excluded. |
| `/api/procurements/create_bid.php` | `POST` | `bidder` | Yes | Derives `user_id`, `bidder_name`, and `company_name` **strictly from the PHP session / MySQL `users` table** (ignoring spoofed client identity fields) and logs actor in `transaction_history`. |

### Step 3: Local Authorization & Bypass Testing (PHP + MySQL)
After starting MySQL, `php -S localhost:8000`, and `npm run dev`:

1. **Unauthenticated API Check (expect HTTP `401`)**:
   ```bash
   curl -i http://localhost:8000/api/procurements/get_dashboard_summary.php
   curl -i http://localhost:8000/api/documents/export_documents.php?procurement_id=1
   ```
2. **Bidder Cross-Role & CSRF Bypass Check (expect HTTP `403`)**:
   ```bash
   # Sign in as a bidder and capture cookie jar
   curl -i -c /tmp/bidder.cookies -X POST http://localhost:8000/api/auth/login.php \
     -H "Content-Type: application/json" \
     -d '{"user_id":"BID-001","password":"YOUR_BIDDER_PASSWORD"}'

   # Verify bidder is blocked (HTTP 403) from CHR endpoints (financials, history, validation, AI, export)
   curl -i -b /tmp/bidder.cookies http://localhost:8000/api/procurements/get_financial_summary.php
   curl -i -b /tmp/bidder.cookies http://localhost:8000/api/procurements/get_history.php
   curl -i -b /tmp/bidder.cookies http://localhost:8000/api/procurements/validate_procurement.php?procurement_id=1
   curl -i -b /tmp/bidder.cookies -X POST http://localhost:8000/api/procurements/ai_review.php \
     -H "Content-Type: application/json" -d '{"procurement_id":1,"mode":"offline_demo"}'

   # Verify bidder gets ONLY minimal public Open opportunity fields (no budget_source/savings/awarded_amount)
   curl -s -b /tmp/bidder.cookies http://localhost:8000/api/procurements/get_procurements.php

   # Verify CSRF protection rejects POST without X-CSRF-Token (HTTP 403)
   curl -i -b /tmp/bidder.cookies -X POST http://localhost:8000/api/procurements/create_bid.php \
     -H "Content-Type: application/json" -d '{"procurement_id":1,"bid_amount":1000}'
   ```
3. **Audit Trail Verification**: Sign in as `chr_personnel`, update a procurement or award a bid, then open **Transaction History** (`/chr/history`) and confirm the new entry includes `[Actor: <Full Name> | ID: <user_id> | Role: chr_personnel]` while earlier historical rows remain untouched.

### Known Security Limitations (Local Development Prototype)
- **Built-in PHP dev server static file serving**: Running `php -S localhost:8000` from the project root serves static files directly, meaning files inside the repo such as `api/data/offline_demo_ai_reviews.json` or `templates/BURs_and_DV.xlsx` could be fetched directly by path unless a production web server (or PHP router script) blocks direct access to non-public directories.
- **Local HTTP transport**: Session cookies set `HttpOnly=true` and `SameSite=Lax`, and automatically enable `Secure=true` when HTTPS is detected (`HTTPS` or `X-Forwarded-Proto: https`). On plain local `http://localhost`, traffic is unencrypted until deployed behind TLS/HTTPS.
- **Single-node rate limiter**: Failed-login throttling uses a local temp JSON file (`sys_get_temp_dir()`), which is suitable for single-host local capstone use but should be moved to MySQL or Redis in multi-server production deployments.
- **Account administration**: Account creation, password rotation, and deactivation are intentionally CLI/database-only (`scripts/create_demo_users.php` / MySQL) with no self-service password reset flow.

