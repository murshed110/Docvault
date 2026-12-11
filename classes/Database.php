<?php
declare(strict_types=1);

/**
 * Database - owns the one PDO connection used by the whole application.
 *
 * Usage:  $pdo = Database::connection();
 *         $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
 */
final class Database
{
    private static ?PDO $pdo = null;

    private function __construct()
    {
    }

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $c = self::resolveConfig();
        $dsn = self::buildDsn($c);
        $options = self::buildPdoOptions($c);

        try {
            self::$pdo = new PDO($dsn, (string) $c['username'], (string) $c['password'], $options);
        } catch (PDOException $e) {
            // Log the real reason, but never show credentials or hostnames to the visitor.
            error_log('DocVault database connection failed: ' . $e->getMessage());
            throw new RuntimeException('Could not connect to the database.');
        }

        return self::$pdo;
    }

    /**
     * Resolve database settings from config/database.php when present (local XAMPP),
     * or from production environment variables when config/database.php is absent.
     *
     * @return array{
     *     host: string,
     *     port: ?int,
     *     dbname: string,
     *     username: string,
     *     password: string,
     *     charset: string,
     *     ssl: bool,
     *     ssl_ca: ?string,
     *     ssl_verify: bool
     * }
     */
    public static function resolveConfig(?string $configFile = null): array
    {
        $file = $configFile ?? (BASE_PATH . '/config/database.php');
        if (is_file($file)) {
            $raw = require $file;
            if (!is_array($raw)) {
                throw new RuntimeException('Invalid configuration format in config/database.php.');
            }

            return self::normalizeConfig([
                'host'       => (string) ($raw['host'] ?? ''),
                'port'       => $raw['port'] ?? null,
                'dbname'     => (string) ($raw['dbname'] ?? ''),
                'username'   => (string) ($raw['username'] ?? ''),
                'password'   => (string) ($raw['password'] ?? ''),
                'charset'    => (string) ($raw['charset'] ?? 'utf8mb4'),
                'ssl'        => (bool) ($raw['ssl'] ?? false),
                'ssl_ca'     => isset($raw['ssl_ca']) && $raw['ssl_ca'] !== '' ? (string) $raw['ssl_ca'] : null,
                'ssl_verify' => array_key_exists('ssl_verify', $raw) ? (bool) $raw['ssl_verify'] : true,
            ]);
        }

        $host = trim((string) env_value('DB_HOST', ''));
        $dbname = trim((string) env_value('DB_NAME', ''));
        $username = trim((string) (env_value('DB_USER') ?? env_value('DB_USERNAME') ?? ''));
        $password = (string) (env_value('DB_PASS') ?? env_value('DB_PASSWORD') ?? '');

        if ($host === '' || $dbname === '' || $username === '') {
            throw new RuntimeException(
                'Database configuration is missing. Provide config/database.php or set DB_HOST, DB_NAME, and DB_USER environment variables.'
            );
        }

        $portRaw = env_value('DB_PORT');
        $port = ($portRaw !== null && trim($portRaw) !== '') ? trim($portRaw) : null;

        $sslCaRaw = env_value('DB_SSL_CA');
        $sslCa = ($sslCaRaw !== null && trim($sslCaRaw) !== '') ? trim($sslCaRaw) : null;

        return self::normalizeConfig([
            'host'       => $host,
            'port'       => $port,
            'dbname'     => $dbname,
            'username'   => $username,
            'password'   => $password,
            'charset'    => trim((string) env_value('DB_CHARSET', 'utf8mb4')) ?: 'utf8mb4',
            'ssl'        => env_bool('DB_SSL', false),
            'ssl_ca'     => $sslCa,
            'ssl_verify' => env_bool('DB_SSL_VERIFY', true),
        ]);
    }

    /**
     * Build a safe PDO MySQL DSN string from normalized database config.
     *
     * @param array<string, mixed> $config
     */
    public static function buildDsn(array $config): string
    {
        $host = (string) $config['host'];
        $dbname = (string) $config['dbname'];
        $charset = (string) ($config['charset'] ?? 'utf8mb4');
        $port = $config['port'] ?? null;

        if (is_int($port)) {
            return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbname, $charset);
        }

        return sprintf('mysql:host=%s;dbname=%s;charset=%s', $host, $dbname, $charset);
    }

    /**
     * Build PDO connection options including optional MySQL TLS/SSL verification.
     *
     * @param array<string, mixed> $config
     * @return array<int, mixed>
     */
    public static function buildPdoOptions(array $config): array
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // errors become exceptions
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,                  // real prepared statements
        ];

        $sslEnabled = !empty($config['ssl']);
        if (!$sslEnabled) {
            return $options;
        }

        $sslCa = isset($config['ssl_ca']) && is_string($config['ssl_ca']) && $config['ssl_ca'] !== ''
            ? $config['ssl_ca']
            : null;
        $sslVerify = array_key_exists('ssl_verify', $config) ? (bool) $config['ssl_verify'] : true;

        if ($sslCa !== null) {
            if (!is_file($sslCa) || !is_readable($sslCa)) {
                error_log('DocVault database TLS CA bundle is missing or unreadable.');
                throw new RuntimeException('Could not connect to the database.');
            }
            $caPath = $sslCa;
        } else {
            $caPath = self::detectSystemCaBundle();
            if ($sslVerify && $caPath === null) {
                error_log('DocVault database TLS is enabled with verification, but no readable CA bundle was found.');
                throw new RuntimeException('Could not connect to the database.');
            }
        }

        if ($caPath !== null && defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
        }

        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $sslVerify;
        }

        return $options;
    }

    /**
     * Validate and normalize database configuration fields.
     *
     * @param array<string, mixed> $config
     * @return array{
     *     host: string,
     *     port: ?int,
     *     dbname: string,
     *     username: string,
     *     password: string,
     *     charset: string,
     *     ssl: bool,
     *     ssl_ca: ?string,
     *     ssl_verify: bool
     * }
     */
    private static function normalizeConfig(array $config): array
    {
        $host = trim((string) ($config['host'] ?? ''));
        $dbname = trim((string) ($config['dbname'] ?? ''));
        $username = trim((string) ($config['username'] ?? ''));
        $password = (string) ($config['password'] ?? '');
        $charset = trim((string) ($config['charset'] ?? 'utf8mb4'));

        if ($host === '' || $dbname === '' || $username === '') {
            throw new RuntimeException('Incomplete database configuration.');
        }

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new RuntimeException('Invalid database charset configuration.');
        }

        $port = null;
        if (isset($config['port']) && $config['port'] !== '' && $config['port'] !== null) {
            $parsedPort = filter_var($config['port'], FILTER_VALIDATE_INT);
            if ($parsedPort === false || $parsedPort < 1 || $parsedPort > 65535) {
                throw new RuntimeException('Invalid database port configuration.');
            }
            $port = (int) $parsedPort;
        }

        return [
            'host'       => $host,
            'port'       => $port,
            'dbname'     => $dbname,
            'username'   => $username,
            'password'   => $password,
            'charset'    => $charset,
            'ssl'        => (bool) ($config['ssl'] ?? false),
            'ssl_ca'     => isset($config['ssl_ca']) && $config['ssl_ca'] !== '' ? (string) $config['ssl_ca'] : null,
            'ssl_verify' => array_key_exists('ssl_verify', $config) ? (bool) $config['ssl_verify'] : true,
        ];
    }

    /** Locate a standard OS or OpenSSL CA bundle for TLS verification when DB_SSL_CA is omitted. */
    private static function detectSystemCaBundle(): ?string
    {
        $candidates = [];

        $iniCa = ini_get('openssl.cafile');
        if (is_string($iniCa) && trim($iniCa) !== '') {
            $candidates[] = trim($iniCa);
        }

        if (function_exists('openssl_get_cert_locations')) {
            $locations = openssl_get_cert_locations();
            if (is_array($locations) && !empty($locations['default_cert_file']) && is_string($locations['default_cert_file'])) {
                $candidates[] = $locations['default_cert_file'];
            }
        }

        $candidates[] = '/etc/ssl/certs/ca-certificates.crt'; // Debian / Ubuntu / FrankenPHP
        $candidates[] = '/etc/pki/tls/certs/ca-bundle.crt';   // RHEL / CentOS / Fedora
        $candidates[] = '/etc/ssl/cert.pem';                  // Alpine / macOS

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
