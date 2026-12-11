<?php
declare(strict_types=1);

/**
 * Copy this file to config/app.php and adjust the values for your environment.
 * config/app.php is listed in .gitignore so local settings are never committed.
 */
return [
    'name' => 'DocVault',

    // URL path where the application lives:
    // - Local XAMPP subfolder (http://localhost/docvault/): '/docvault'
    // - Production domain root (https://yourdomain.com/):   ''
    'base_url' => '/docvault',

    // Set to true only during local development; MUST be false in production.
    'debug' => false,

    // Any valid PHP timezone identifier (e.g. 'UTC', 'Europe/London', 'Asia/Dhaka').
    'timezone' => 'UTC',

    // Minimum PHP version expected by the application.
    'min_php' => '8.0.0',

    // Private upload directory OUTSIDE the public webroot so files cannot be served directly.
    // - Local XAMPP (C:\xampp\htdocs\DocVault): dirname(__DIR__, 3) -> C:\xampp\docvault_storage\uploads
    // - Hostinger public_html root:             dirname(__DIR__, 2) -> /home/uXXXXXX/domains/yourdomain.com/docvault_storage/uploads
    'storage_path' => dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'docvault_storage'
                      . DIRECTORY_SEPARATOR . 'uploads',

    // Private backup archive directory OUTSIDE the public webroot.
    // - Local XAMPP:                dirname(__DIR__, 3) -> C:\xampp\docvault_storage\backups
    // - Hostinger public_html root: dirname(__DIR__, 2) -> /home/uXXXXXX/domains/yourdomain.com/docvault_storage/backups
    'backup_path' => dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'docvault_storage'
                     . DIRECTORY_SEPARATOR . 'backups',

    // File upload settings
    'max_upload_bytes' => 5 * 1024 * 1024, // 5 MB
    'allowed_types'    => [               // extension => verified MIME type
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ],

    // Pagination default
    'per_page' => 10,

    // Login brute-force protection
    'max_failed_logins' => 5,
    'lockout_minutes'   => 15,

    // Number of days before expiry when a document is marked "Expiring soon"
    'expiry_warning_days' => 30,
];
