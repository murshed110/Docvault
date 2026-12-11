# DocVault — Personal & Family Document Management System

DocVault is a secure, web-based Personal & Family Document Management System built with PHP (OOP), MySQL/MariaDB (PDO), HTML5, CSS3, JavaScript, and Bootstrap 5. It helps individuals and households store, organise, track expiry dates, preview, and securely download important documents in a private per-account vault.

---

## Objectives

- Provide a private, authenticated vault where each user's documents and categories remain strictly isolated from other accounts.
- Organise personal and family paperwork by custom categories and family member labels (`person_name`), with expiry tracking (`Valid`, `Expiring soon`, `Expired`).
- Store uploaded files outside the public webroot using server-generated random filenames and strict server-side validation.
- Offer a clean, responsive light and dark interface suitable for desktop and mobile browsers.

---

## Implemented Features & Modules

### 1. Authentication & Account Security
- User registration (`register.php`), sign-in (`login.php`), and CSRF-protected POST sign-out (`logout.php`).
- Strong password requirements (minimum 8 characters including letters and numbers) stored with PHP's `password_hash()`.
- Transactional brute-force lockout protection (`failed_attempts`, `locked_until`), constant-time dummy hash verification for unknown emails, session ID regeneration, CSRF token rotation, and safe `intended_url` redirect sanitization.

### 2. Authenticated User Dashboard (`dashboard.php`)
- User-scoped summary metrics: Total Documents, Valid Documents, Expiring Soon (within configured `expiry_warning_days`), Expired Documents, Total Categories, and Unread Notifications.
- Clickable status cards linking directly to pre-filtered document views (`?status=valid`, `?status=expiring_soon`, `?status=expired`).
- Recent documents table (with quick preview links) and recent document activity feed (`document_activity`).

### 3. Category Management (`categories/index.php`)
- Create, list, rename, and delete user-owned categories with server-side validation and per-user duplicate protection.
- Prevents deleting categories that still contain documents (enforced both in `Category::delete()` and by the composite foreign key `ON DELETE RESTRICT`).

### 4. Document Management (`documents/`)
- **My Documents (`documents/index.php`):** Lists only the authenticated user's documents with live search by document name, category filter (including Uncategorised), dynamic family member filter (`person_name`), and expiry status filter.
- **Upload Document (`documents/add.php`):** Supports **PDF, JPG, JPEG, PNG, and DOCX** uploads up to `max_upload_bytes` (default 5 MB) with server-side extension, file size, `finfo` MIME, PDF/image signature, and DOCX OOXML structure verification.
- **Edit Metadata (`documents/edit.php`):** Allows owners to update title, category, family member name, expiry date, and notes while keeping the stored physical file untouched.
- **Secure In-Browser Preview (`documents/view.php`):** Displays PDFs in an embedded viewer, JPG/PNG as responsive images (streamed inline via `view.php?id=<id>&raw=1`), and safe plain-text paragraph previews for DOCX files (with Download fallback).
- **Secure Download (`documents/download.php`):** Authenticated, owner-verified downloads with `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.
- **Secure Deletion (`documents/delete.php`):** POST-only, CSRF-validated transactional deletion of both database rows and physical files while preserving `document_activity` history (`ON DELETE SET NULL`).

### 5. Profile Management (`profile.php`)
- Update full name and email address (with duplicate-email prevention and session/CSRF rotation on email change).
- Secure password change requiring current password verification via `password_verify()`, followed by session regeneration and CSRF rotation.
- Light/dark theme preference persisted in `users.theme_preference` and synchronised with the sidebar/topbar theme toggle.

### 6. Notification Center & Automatic Expiry Reminders (`notifications.php`, `api/notifications.php`, `scripts/generate_expiry_notifications.php`)
- Automatically generates **30-day**, **7-day**, **1-day**, and **expired** document alerts with database-level duplicate prevention (`UNIQUE KEY (document_id, type, reminder_days)`).
- Responsive Notification Center accessible from the sidebar (with live unread count badge) and Dashboard, supporting filter tabs (`All`, `Unread`, `Expiring soon`, `Expired`), AJAX mark-as-read, mark-all-as-read, dismiss, and manual reminder checks.

### 7. Admin Dashboard (`admin/dashboard.php`)
- Protected server-side with `require_admin()` (guests redirect to login; regular users are denied and redirected to `dashboard.php`).
- Displays aggregate system counts (Registered Users, Administrators, Total Documents, Total Categories), recently registered users, and a user role management table.
- Prevents administrators from modifying their own role or removing the last remaining administrator, and never exposes private document titles, files, or password hashes.

### 8. Backup & Restore System (`admin/backups.php`, `admin/backup_download.php`, `classes/BackupManager.php`)
- Administrator-only (`require_admin()`) backup creation for **Database**, **Documents**, or **Complete** archives stored outside the webroot (`docvault_storage/backups`).
- Every archive includes a `manifest.json` with per-file SHA-256 checksums plus an archive-level `.sha256` sidecar, verified immediately upon creation and before any restore.
- Safe restore validates all checksums and archive paths, creates an automatic pre-restore safety backup, restores only the 5 whitelisted DocVault tables via PDO prepared statements and private storage files inside `docvault_storage/uploads`, and requires explicit confirmation (`RESTORE` + checkbox).

---

## Technologies Used

- **Backend:** PHP 8+ (Object-Oriented PHP, `strict_types=1`)
- **Database:** MySQL 8 / MariaDB 10.4+ via PHP PDO (`ATTR_EMULATE_PREPARES => false`)
- **Frontend:** HTML5, CSS3 (custom design system with light/dark themes), Vanilla JavaScript, Bootstrap 5.3.8, Bootstrap Icons 1.13.1
- **Local Server Environment:** XAMPP on Windows (Apache + MariaDB/MySQL + PHP)

---

## System Requirements

- **XAMPP** (Apache + MySQL/MariaDB + PHP **8.0 or newer**)
- Required PHP extensions (enabled in `php.ini`):
  - `pdo_mysql`
  - `fileinfo`
  - `mbstring`
  - `session`
  - `zip` (for DOCX validation and text preview)
  - `dom` / `libxml` (for DOCX XML parsing)
- Recommended `php.ini` settings: `upload_max_filesize >= 5M` and `post_max_size >= 8M`.

---

## Installation & Local Setup (XAMPP)

### 1. Place the Project in `htdocs`
Clone or copy the repository into your XAMPP webroot:

```bash
cd C:\xampp\htdocs
git clone https://github.com/murshed110/Docvault.git DocVault
```

### 2. Start Apache and MySQL
Open the **XAMPP Control Panel** and start both **Apache** and **MySQL**.

### 3. Create the Database and Import Schema
Import `sql/schema.sql` using **phpMyAdmin** (`http://localhost/phpmyadmin` → **Import** tab → choose `sql/schema.sql`) or via the MySQL CLI:

```powershell
C:\xampp\mysql\bin\mysql.exe -u root < C:\xampp\htdocs\DocVault\sql\schema.sql
```

This creates the `docvault_db` database and its 5 InnoDB `utf8mb4` tables:
`users`, `categories`, `documents`, `document_activity`, and `notifications`.

### 4. Configure Application & Database Settings
Copy the two example configuration files and adjust values as needed:

```powershell
Copy-Item config\database.example.php config\database.php
Copy-Item config\app.example.php config\app.php
```

- **`config/database.php`**: Set your MySQL host, database name (`docvault_db`), username, and password (default XAMPP local values are `root` with an empty password).
- **`config/app.php`**: Confirm `base_url` matches the URL path (default `'/docvault'`), set `timezone`, and verify `storage_path` points **outside** `htdocs` (default resolves to `C:\xampp\docvault_storage\uploads`).

> **Note:** Both `config/app.php` and `config/database.php` are excluded by `.gitignore` so local settings and credentials are never committed to Git.

### 5. Create the Private Upload Storage Folder
Ensure the storage folder configured in `config/app.php` exists outside `htdocs` and is writable by Apache/PHP (the application will also attempt to create it automatically on first upload):

```powershell
New-Item -ItemType Directory -Force -Path C:\xampp\docvault_storage\uploads
```

### 6. Run DocVault Locally
Open your browser and visit:

```text
http://localhost/docvault/
```

1. Click **Create account** to register a user.
2. Sign in to access your Dashboard, Categories, Documents, and Profile pages.
3. *(Optional)* To test the **Admin Dashboard** (`admin/dashboard.php`), promote a registered account in MySQL:

```sql
USE docvault_db;
UPDATE users SET role = 'admin' WHERE email = 'your-email@example.com';
```

Then sign out and sign back in to see the **Admin** link in the sidebar.

### 7. Scheduled Expiry Notifications (Windows Task Scheduler & Manual Testing)
DocVault generates expiry reminders (30-day, 7-day, 1-day, and expired) via a dedicated CLI script so reminders are not recalculated on every page load.

**Manual execution (local XAMPP testing):**
```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\DocVault\scripts\generate_expiry_notifications.php
```
You can also click **Check for reminders** inside `http://localhost/docvault/notifications.php` while signed in to scan your own documents on demand.

**Automatic daily run with Windows Task Scheduler:**
1. Open **Task Scheduler** → **Create Basic Task...** → Name it `DocVault Expiry Reminders`.
2. Choose **Daily** (e.g., `08:00 AM`).
3. Action: **Start a program**
   - **Program/script:** `C:\xampp\php\php.exe`
   - **Add arguments:** `C:\xampp\htdocs\DocVault\scripts\generate_expiry_notifications.php`
   - **Start in:** `C:\xampp\htdocs\DocVault`
4. Finish and test with **Run**.

*(If upgrading an existing database created before this feature, run `sql/migrations/2026_12_11_notifications_intervals.sql` in phpMyAdmin or MySQL CLI.)*

### 8. Backup & Restore Guide (Administrators)
- **Storage Location:** Backups are stored outside the public webroot in `C:\xampp\docvault_storage\backups` (configurable via `backup_path` in `config/app.php`) and excluded from Git via `.gitignore`.
- **Generating Backups:** Sign in as an administrator and open **Backups** (`http://localhost/docvault/admin/backups.php`). Choose **Database backup**, **Document backup**, or **Complete backup** (database + private documents). Each archive is automatically verified with SHA-256 checksums before being reported as successful.
- **Verifying Backups:** Click **Verify** on any backup in `admin/backups.php` to re-check its archive `.sha256` sidecar, `manifest.json`, every file's size and SHA-256 hash, and archive path safety.
- **Restoring Safely:**
  1. Perform restores during a brief maintenance window while no users are uploading documents.
  2. Click **Restore** on a verified backup, tick the confirmation checkbox, and type `RESTORE`.
  3. DocVault automatically re-verifies the archive and creates a **pre-restore safety backup** (`docvault_safety_*.zip`) before restoring the 5 application tables via PDO prepared statements and/or private document files inside `docvault_storage/uploads`.
  4. Application source code and `config/` files are never overwritten. Users may need to sign in again after a database restore.
  5. For manual emergency SQL recovery (e.g., into a brand-new server), extract `database.sql` from the backup `.zip` and import it via phpMyAdmin after verifying the archive's `.sha256` hash.
- **Recommended Frequency:** Create a **Complete backup** weekly (and immediately before any schema upgrade or bulk change), and download an off-machine copy periodically.
- **Recovery Limitations & Requirements:** Automated restore requires the 5 DocVault tables from `sql/schema.sql` to exist and the PHP process to have write permissions to `docvault_storage/uploads` and `docvault_storage/backups`. Very large document vaults may require increasing PHP `memory_limit` and `max_execution_time` when creating or restoring complete archives via the web UI.

---

## Security Features

- **SQL Injection Protection:** 100% PDO prepared statements with `PDO::ATTR_EMULATE_PREPARES => false`.
- **Cross-Site Request Forgery (CSRF):** Per-session cryptographic tokens (`Csrf::field()` and `X-CSRF-Token` header) validated on every state-changing POST request and rotated on login, logout, email change, and password change.
- **Cross-Site Scripting (XSS):** Strict output escaping via `e()` (`htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE`, UTF-8).
- **Access Control & Tenant Isolation:** Server-side `require_auth()`, `require_guest()`, and `require_admin()` guards; all category, document, and dashboard queries are scoped to `Auth::id()` (including composite FK `(category_id, user_id)` in MySQL).
- **Upload & File Delivery Hardening:** Extension whitelist, actual file size and non-empty check, `finfo` MIME inspection, image/PDF/OOXML verification, random 48-hex filenames stored outside `htdocs`, path-traversal protection (`Document::resolveSafeFilePath()`), `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, and `Cache-Control: private, no-store` headers.
- **Session Hardening:** `HttpOnly`, `SameSite=Lax`, strict mode, cookie-only sessions, and `session_regenerate_id(true)` on privilege/credential changes.

---

## Project Folder Structure

```text
DocVault/
├── admin/
│   └── dashboard.php          # Admin-only system stats & user role management
├── assets/
│   ├── css/app.css            # Design system (black/dark-ash, light/dark themes, frosted glass)
│   ├── images/bg-mesh.jpg     # Viewport mesh backdrop
│   └── js/app.js              # Theme toggle, DB sync hook, toasts, Fetch CSRF wrapper
├── categories/
│   └── index.php              # Category CRUD with in-use delete protection
├── classes/
│   ├── AdminDashboard.php     # Aggregate admin metrics & safe role updates
│   ├── Auth.php               # Registration, login, lockout, logout
│   ├── Category.php           # User-scoped category queries & validation
│   ├── Csrf.php               # CSRF token generation, validation & rotation
│   ├── Database.php           # Singleton PDO connection
│   ├── Document.php           # Upload, filtering, metadata edit, preview, download, delete
│   └── Profile.php            # Profile update, password change & theme persistence
├── config/
│   ├── app.example.php        # Safe template for config/app.php
│   └── database.example.php   # Safe template for config/database.php
├── documents/
│   ├── add.php                # Authenticated document upload form
│   ├── delete.php             # POST-only CSRF-protected document deletion
│   ├── download.php           # Owner-verified attachment download endpoint
│   ├── edit.php               # Owner-only document metadata editing
│   ├── index.php              # Document list with search, category, family member & status filters
│   └── view.php               # Secure in-browser preview page & inline stream endpoint
├── includes/
│   ├── auth.php               # Route guards & intended URL sanitization
│   ├── bootstrap.php          # Autoloader, sessions, security headers
│   ├── footer.php             # Shared layout footer & toast container
│   ├── header.php             # Shared layout header & DB-backed pre-paint theme script
│   ├── helpers.php            # Config, escaping, URL, redirect, flash & JSON helpers
│   └── sidebar.php            # Responsive app sidebar navigation
├── sql/
│   └── schema.sql             # Complete MySQL/MariaDB database schema
├── dashboard.php              # Authenticated user dashboard
├── index.php                  # Public landing page
├── login.php                  # Sign-in page
├── logout.php                 # POST-only sign-out endpoint
├── profile.php                # User profile, password & theme settings
├── register.php               # Account registration page
├── .gitignore                 # Excludes private configs, uploads & logs
└── README.md                  # Project documentation & setup guide
```
