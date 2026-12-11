# DocVault — Production Deployment Guide (Shared Hosting / Hostinger)

This guide covers deploying **DocVault** safely to PHP/MySQL shared hosting (such as **Hostinger hPanel** running LiteSpeed/Apache).

---

## 1. Hosting Requirements

- **PHP:** `8.0` or newer (`8.1` / `8.2` recommended on Hostinger).
- **Database:** MySQL 8.0+ or MariaDB 10.4+ (InnoDB, `utf8mb4`).
- **Required PHP Extensions** (enable in Hostinger → **Advanced → PHP Configuration → PHP Extensions**):
  - `pdo_mysql` (required)
  - `fileinfo` (required for upload MIME inspection)
  - `mbstring` (required)
  - `session` (required)
  - `dom` & `libxml` (required for DOCX preview)
  - `zlib` (required for backup/DOCX compression; `zip` recommended if available)
- **Recommended PHP Limits** (Hostinger → **PHP Options**):
  - `upload_max_filesize`: `10M` (app enforces 5 MB by default)
  - `post_max_size`: `16M`
  - `memory_limit`: `256M` (recommended for complete backups/restores)
  - `max_execution_time`: `120`
  - `display_errors`: `Off`

---

## 2. Step-by-Step Hostinger Deployment

### Step 1 — Enable Free SSL (HTTPS)
1. In **Hostinger hPanel**, go to **Security → SSL** and install/verify the free SSL certificate for your domain.
2. Enable **Force HTTPS** in hPanel (or uncomment the HTTPS redirect lines in `.htaccess` once SSL is active).
3. DocVault automatically detects HTTPS (including behind reverse proxies via `X-Forwarded-Proto`) and sets `Secure`, `HttpOnly`, `SameSite=Lax` session cookies plus `Strict-Transport-Security` when `debug` is `false`.

### Step 2 — Create the Production Database
1. In hPanel, go to **Databases → Management**.
2. Create a new MySQL database and user with a **strong, unique password** (Hostinger prefixes both, e.g., `u123456789_docvault`).
3. Open **phpMyAdmin** for that database.
4. **Important for Shared Hosting:** `sql/schema.sql` starts with `CREATE DATABASE IF NOT EXISTS docvault_db; USE docvault_db;`. Shared hosts usually disallow `CREATE DATABASE` inside phpMyAdmin.
   - Select your newly created database (`u123456789_docvault`) in the left sidebar of phpMyAdmin.
   - Open the **SQL** tab, paste `sql/schema.sql` **without** the `CREATE DATABASE ...` and `USE docvault_db;` lines (lines 5–9), and click **Go**.
   - Verify all 5 tables exist: `users`, `categories`, `documents`, `document_activity`, `notifications`.
   - *(Note: `sql/schema.sql` already includes the `title`, `reminder_days`, and `uq_notifications_document_interval` notification columns—no separate migration is needed on a fresh install.)*

### Step 3 — Deploy Application Code to `public_html`
Deploy the repository (`https://github.com/murshed110/Docvault.git`, branch `main`) into your domain's `public_html` directory via **hPanel → Advanced → Git** (or upload a ZIP via File Manager).

Confirm these files are **NOT** in `public_html`:
- `setup_check.php` (never upload to production)
- Local `config/app.php` or `config/database.php` from XAMPP

Verify `.htaccess` IS present in `public_html` (it blocks direct HTTP access to `classes/`, `config/`, `includes/`, `scripts/`, `sql/`, dotfiles, and directory listings).

### Step 4 — Create Private Storage & Backup Directories Outside `public_html`
In **File Manager** (or SSH), navigate **one level above** `public_html` (e.g. `/home/u123456789/domains/yourdomain.com/`) and create:

```text
/home/u123456789/domains/yourdomain.com/docvault_storage/uploads
/home/u123456789/domains/yourdomain.com/docvault_storage/backups
```

Set directory permissions to `0750` (or `0755` if required by your host) so PHP can read/write them while Apache/LiteSpeed can **never** serve them over HTTP.

### Step 5 — Create Production `config/database.php` and `config/app.php`
Create these two files directly on the server (never commit them to GitHub):

**`public_html/config/database.php`** (copied from `config/database.example.php`):
```php
<?php
declare(strict_types=1);

return [
    'host'     => 'localhost', // or the MySQL hostname shown in Hostinger hPanel
    'dbname'   => 'u123456789_docvault',
    'username' => 'u123456789_dvuser',
    'password' => 'YOUR_STRONG_DB_PASSWORD',
    'charset'  => 'utf8mb4',
];
```

**`public_html/config/app.php`** (copied from `config/app.example.php`):
```php
<?php
declare(strict_types=1);

return [
    'name'                => 'DocVault',
    'base_url'            => '',      // '' when deployed at https://yourdomain.com/
    'debug'               => false,   // MUST be false in production
    'timezone'            => 'UTC',   // e.g. 'Asia/Dhaka' or your preferred timezone
    'min_php'             => '8.0.0',
    'storage_path'        => dirname(__DIR__, 2) . '/docvault_storage/uploads',
    'backup_path'         => dirname(__DIR__, 2) . '/docvault_storage/backups',
    'max_upload_bytes'    => 5 * 1024 * 1024,
    'allowed_types'       => [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ],
    'per_page'            => 10,
    'max_failed_logins'   => 5,
    'lockout_minutes'     => 15,
    'expiry_warning_days' => 30,
];
```

### Step 6 — Schedule the Daily Expiry Notifications Cron Job
In **hPanel → Advanced → Cron Jobs**, add a **Custom** daily cron job (e.g., `0 8 * * *` for 08:00 daily):

```bash
/usr/bin/php /home/u123456789/domains/yourdomain.com/public_html/scripts/generate_expiry_notifications.php
```

*(Replace `u123456789` and `yourdomain.com` with your actual Hostinger path shown in hPanel.)*

### Step 7 — Create Your First Administrator Account
1. Visit `https://yourdomain.com/register.php` and register your admin account.
2. In **phpMyAdmin**, run:
   ```sql
   UPDATE users SET role = 'admin' WHERE email = 'your-admin@example.com';
   ```
3. Sign out and sign back in to access **Admin** (`/admin/dashboard.php`) and **Backups** (`/admin/backups.php`).

---

## 3. Post-Deployment Verification Checklist

After deploying to your live domain, verify:
- [ ] `https://yourdomain.com/` loads over HTTPS with no mixed-content or console errors.
- [ ] Direct requests to `/config/app.php`, `/sql/schema.sql`, `/classes/Database.php`, and `/scripts/generate_expiry_notifications.php` return **403 Forbidden**.
- [ ] Session cookie `docvault_session` has `Secure`, `HttpOnly`, and `SameSite=Lax` flags in browser DevTools.
- [ ] Registering, signing in, creating a category, uploading PDF/PNG/DOCX, previewing, downloading, editing metadata, and deleting all succeed.
- [ ] Admin Dashboard (`/admin/dashboard.php`) and Backups (`/admin/backups.php`) load for admins and deny normal users.
- [ ] Complete backup creation, SHA-256 verification, and download work on the live server.
- [ ] Daily cron job executes cleanly without errors.
