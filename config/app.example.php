<?php
declare(strict_types=1);

/**
 * Copy this file to config/app.php and adjust the values for your environment.
 * config/app.php is listed in .gitignore so local settings are never committed.
 */
return [
    'name' => 'DocVault',

    // URL path where the application lives (e.g. http://localhost/docvault/ -> '/docvault').
    'base_url' => '/docvault',

    // Set to true only during local development; keep false in production.
    'debug' => false,

    // Any valid PHP timezone identifier (e.g. 'UTC', 'Europe/London', 'Asia/Dhaka').
    'timezone' => 'UTC',

    // Minimum PHP version expected by the application.
    'min_php' => '8.0.0',

    // Private upload directory OUTSIDE the public webroot so files cannot be served directly.
    // Adjust this path if your webroot structure differs from XAMPP's default htdocs layout.
    'storage_path' => dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'docvault_storage'
                      . DIRECTORY_SEPARATOR . 'uploads',

    // Private backup archive directory OUTSIDE the public webroot (defaults to docvault_storage/backups).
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
