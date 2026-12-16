# CreatorTrust — Sponsorship Escrow & Content Verification Platform

**CreatorTrust** is an educational prototype web application designed for micro-influencers, content creators, small brands, and college clubs. It provides simulated escrow management and automated background content verification without transferring real fiat currency.

---

## 1. Features & Architectural Highlights

- **Curated Editorial Brand Palette:**
  - Muted Sage Grey: `#A5A79B`
  - Warm Cream Beige: `#E8D2B5`
  - Deep Burgundy: `#590907`
  - Warm Light Background: `#F7F3EC`
  - Crisp White Cards: `#FFFFFF`
  - Primary Text: `#292521`
  - Secondary Text: `#77736C`
- **Normalized MySQL Schema:** 10 normalized tables (`users`, `campaigns`, `campaign_offers`, `deliverables`, `verification_logs`, `escrow_transactions`, `settlements`, `disputes`, `notifications`, `audit_logs`).
- **Simulated Escrow Double-Entry Ledger:** Tracks deposits (`DEPOSIT_SIMULATED`), holds, releases (`RELEASE_SIMULATED`), and refunds (`REFUND_SIMULATED`) without financial counterparty risk.
- **Server-Side cURL Verification Engine:**
  - Automated retention probes (Hour 1, Hour 12, Hour 24).
  - Strict SSRF (Server-Side Request Forgery) protection: rejects private IPs, loopback addresses, and non-allowlisted hostnames.
  - Granular latency and HTTP status code tracking.
- **Role-Based Access Control:** Distinct customized experiences for **Brand**, **Creator**, and **Admin**.
- **Real Working Authentication:** `password_hash()`, `password_verify()`, CSRF tokens, duplicate email protection, session ID regeneration, and unauthenticated route protection.
- **Public Landing Page:** Editorial landing page at `index.php` with Hero, About, Features, How It Works, Role Cards, and Footer.

---

## 2. Directory Structure

```text
CollabVault/
├── assets/
│   ├── css/
│   │   └── style.css            # Custom design system tokens & responsive CSS
│   └── js/
│       └── main.js              # Chart.js initialization, live search, and mobile nav
├── auth/
│   ├── login.php                # Secure authentication with bcrypt verification & CSRF protection
│   ├── register.php             # Account registration with role selection (Brand / Creator)
│   └── logout.php               # Secure session termination
├── campaigns/
│   ├── index.php                # Full campaign pipeline & filterable list
│   ├── create.php               # Campaign creation & simulated escrow deposit form
│   ├── view.php                 # Campaign contract details, URL submission, & release
│   └── offers.php               # Sponsorship invitation inbox (accept/decline)
├── cli/
│   └── verify_content.php       # PHP CLI background worker for scheduled checks
├── config/
│   ├── config.php               # Core settings, SSRF host whitelist, & timeouts
│   ├── config.example.php       # Safe template for production/local deployment
│   └── database.php             # PDO database handler with transaction helpers
├── database/
│   ├── schema.sql               # Normalized SQL schema with foreign keys & indexes
│   └── seed.sql                 # Demo accounts, sample campaigns, & escrow records
├── docs/
│   └── index.php                # Interactive architecture and student learning guide
├── includes/
│   ├── auth_helper.php          # Session, role management, & CSRF protection
│   ├── header.php               # Common HTML head and font imports
│   ├── navbar.php               # Top navigation bar with greeting & quick role switcher
│   ├── sidebar.php              # Reusable left sidebar with navigation links
│   └── footer.php               # Common footer & script bundle
├── services/
│   └── DemoDataService.php      # Rich seed data provider & mock fallback engine
├── admin.php                    # Compliance console & manual override workflow
├── creators.php                 # Discover verified content creators
├── dashboard.php                # Main fintech dashboard
├── escrow.php                   # Escrow ledger & settlements registry
├── index.php                    # Application entry point
├── notifications.php            # Alerts & notification feed
├── profile.php                  # User profile & simulated balance
├── settings.php                 # Platform settings & accelerated demo controls
└── README.md                    # Setup & technical documentation
```

---

## 3. Clear XAMPP Setup & Configuration Instructions

Follow these step-by-step instructions to run CreatorTrust locally under XAMPP:

### Step 1: Place Project Files in XAMPP `htdocs`
1. Download and install [XAMPP for Windows](https://www.apachefriends.org/) (PHP 8.1+ recommended).
2. Copy or clone this project folder into your XAMPP web root directory:
   ```text
   C:\xampp\htdocs\CollabVault
   ```
   *(Ensure the path contains `index.php` directly at `C:\xampp\htdocs\CollabVault\index.php`)*

### Step 2: Start Apache and MySQL Services
1. Open the **XAMPP Control Panel** (run as Administrator if needed).
2. Click the **Start** button next to **Apache**.
3. Click the **Start** button next to **MySQL**.
4. Verify that both service labels turn green with active port numbers (80/443 for Apache, 3306 for MySQL).

### Step 3: Create Database and Import Schema via phpMyAdmin
1. Open your web browser and navigate to phpMyAdmin:
   ```text
   http://localhost/phpmyadmin/
   ```
2. Click **New** in the left sidebar to create a new database:
   - **Database name:** `creatortrust`
   - **Collation:** `utf8mb4_unicode_ci`
   - Click **Create**.
3. With `creatortrust` selected in the left sidebar, click the **Import** tab in the top navigation bar.
4. Click **Choose File** and select:
   ```text
   C:\xampp\htdocs\CollabVault\database\schema.sql
   ```
   Scroll to the bottom and click **Import**.
5. Once `schema.sql` succeeds, click the **Import** tab again, click **Choose File**, and select:
   ```text
   C:\xampp\htdocs\CollabVault\database\seed.sql
   ```
   Scroll down and click **Import**.

> **Note on Automatic Auto-Initialization:** If you start Apache and MySQL without manually creating or importing the database, CreatorTrust includes an automated schema detector in `config/database.php` that will automatically execute `CREATE DATABASE IF NOT EXISTS creatortrust` and load both `schema.sql` and `seed.sql` on first web request.

### Step 4: Verify Database Connection Configuration
Open `config/config.php` and verify the database configuration block matches standard XAMPP defaults:
```php
'database' => [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('DB_PORT') ?: 3306),
    'dbname' => getenv('DB_NAME') ?: 'creatortrust',
    'username' => getenv('DB_USER') ?: 'root',
    'password' => (getenv('DB_PASS') !== false && getenv('DB_PASS') !== null) ? getenv('DB_PASS') : '', // Default XAMPP has no password
    'charset' => 'utf8mb4',
],
```
*If your MySQL instance uses a non-empty root password, you can specify it directly in `config/config.php` or set the `DB_PASS` environment variable.*

### Step 5: Launch the Website in Your Browser
Open your browser and navigate to:
```text
http://localhost/CollabVault/
```
Or if testing via PHP's built-in development server from terminal:
```bash
cd C:\xampp\htdocs\CollabVault
php -S localhost:8000
```
Then visit: `http://localhost:8000/`

---

## 4. Private Demo Testing Credentials

Use these pre-seeded demo accounts to test workflows for each user role. All credentials use the standard password: **`password123`**. All currency is denominated in **Indian Rupees (₹)** with Indian numbering format (Lakhs & Crores).

| Role | Entity / User Name | Login Email | Handle / Location | Workflow Purpose |
| :--- | :--- | :--- | :--- | :--- |
| **Brand** | Kavach Audio Gear | `techpulse@brand.io` | `@kavachgear` (Bengaluru) | Create sponsorship campaigns, fund escrow (₹45,000+), verify deliverables, release funds |
| **Brand** | ChaiPoint Botanicals | `nexusclub@college.edu` | `@chaipoint_in` (Gurugram) | Organic wellness brand sponsor (₹22,500) |
| **Brand** | TechSutra Labs | `sponsor@techsutra.org` | `@techsutra_in` (Hyderabad) | National Hackathon & Open Source Bootcamp sponsor |
| **Creator** | Aarav Sharma | `sarah_creates@creator.io` | `@aarav_tech` (YouTube, Bengaluru) | Browse campaigns, accept invitations, submit live YouTube content URLs, track 24h retention |
| **Creator** | Pooja Verma | `alex_vlogs@creator.io` | `@pooja_vlogs` (Instagram, Delhi) | Accept offers, submit aesthetic Reels |
| **Creator** | Rohan Iyer | `maya_code@creator.io` | `@rohan_codes` (X / LinkedIn, Chennai) | Technical open source roadmap & threads |
| **Admin** | Security Admin | `admin@creatortrust.io` | `@ct_admin` | Oversee simulated escrow ledger, resolve disputes, view audit logs, manual status overrides |

---

## 5. Running the Background Verification CLI

To simulate the automated retention crawler (which normally runs via cron or Windows Task Scheduler):

1. Open your terminal in the project directory:
   ```bash
   cd C:\xampp\htdocs\CollabVault
   ```
2. Execute the verification worker using PHP CLI:
   ```bash
   php cli/verify_content.php
   ```
3. The script will perform:
   - Protocol check (HTTPS enforcement)
   - SSRF hostname allowlist check
   - DNS resolution and private IP filter
   - cURL HEAD request to verify public accessibility and response latency
   - Automated state updates in `verification_logs` and `audit_logs`

---

## 6. How Frontend, PHP, MySQL & Background Scripts Interact

1. **Frontend Request:** The creator submits a YouTube URL on `campaigns/view.php`. The form includes a hidden CSRF token (`Auth::csrfToken()`).
2. **Server-Side Validation:** PHP verifies the CSRF token and validates the URL structure against the SSRF allowlist.
3. **Storage & State Machine:** The deliverable is stored in the `deliverables` table, and the campaign state is set to `VERIFYING`.
4. **Scheduled Probes:** The CLI background script (`cli/verify_content.php`) checks scheduled rows at Hour 1, 12, and 24.
5. **Settlement Transition:** Once all 3 checks return `HTTP 200`, the campaign enters `READY_FOR_RELEASE`. The brand can then click **Release Escrow**, creating a `RELEASE_SIMULATED` ledger entry and settling the creator's simulated balance.
6. **Audit Integrity:** Every state transition is recorded in `audit_logs` with the responsible user ID, timestamp, and IP address.
