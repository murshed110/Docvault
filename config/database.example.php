<?php
declare(strict_types=1);

/**
 * Copy this file to config/database.php and adjust the values for local development.
 * config/database.php is listed in .gitignore, so real passwords never reach GitHub.
 *
 * In cloud/container deployments where config/database.php is absent, DocVault reads:
 *   DB_HOST, DB_PORT (optional), DB_NAME, DB_USER, DB_PASS, DB_CHARSET,
 *   DB_SSL (true/false), DB_SSL_CA (optional CA bundle path), DB_SSL_VERIFY (true/false)
 *
 * These are the default local XAMPP credentials (user "root", empty password).
 * They are fine on your own computer, but never use them on a public server.
 */
return [
    'host'       => 'localhost',
    'port'       => 3306,
    'dbname'     => 'docvault_db',
    'username'   => 'root',
    'password'   => '',
    'charset'    => 'utf8mb4',
    'ssl'        => false,
    'ssl_ca'     => null,
    'ssl_verify' => true,
];
