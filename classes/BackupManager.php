<?php
declare(strict_types=1);

/**
 * BackupManager - secure administrator-only database & document backup,
 * SHA-256 integrity verification, and safe validated restoration.
 *
 * - Backups are stored outside the public webroot (docvault_storage/backups).
 * - Works on PHP 8.0+ with or without ext-zip (pure-PHP PKZIP fallback).
 * - Never executes untrusted raw SQL or extracts arbitrary archive paths.
 * - Never exposes database credentials or physical filesystem paths to callers.
 */
final class BackupManager
{
    public const FORMAT_VERSION = 1;

    /**
     * Whitelisted application tables and columns in FK-safe insert order.
     *
     * @var array<string, array<int, string>>
     */
    private const TABLE_SCHEMAS = [
        'users' => [
            'id', 'name', 'email', 'password', 'role', 'theme_preference',
            'failed_attempts', 'locked_until', 'created_at', 'updated_at',
        ],
        'categories' => [
            'id', 'user_id', 'name', 'created_at',
        ],
        'documents' => [
            'id', 'user_id', 'category_id', 'title', 'person_name', 'original_filename',
            'stored_filename', 'file_path', 'file_type', 'file_size', 'notes',
            'expiry_date', 'created_at', 'updated_at',
        ],
        'document_activity' => [
            'id', 'user_id', 'document_id', 'action', 'details', 'created_at',
        ],
        'notifications' => [
            'id', 'user_id', 'document_id', 'type', 'title', 'reminder_days',
            'message', 'status', 'created_at',
        ],
    ];

    private function __construct()
    {
    }

    /**
     * Resolve and verify the private backup directory outside the public webroot.
     */
    public static function backupRoot(): string
    {
        $configured = trim((string) config('backup_path', ''));
        if ($configured === '') {
            $configured = dirname(Document::storageRoot()) . DIRECTORY_SEPARATOR . 'backups';
        }

        if (!is_dir($configured) && !@mkdir($configured, 0750, true) && !is_dir($configured)) {
            throw new RuntimeException('Backup storage directory is unavailable.');
        }

        $real = realpath($configured);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('Backup storage directory is not writable.');
        }

        return rtrim($real, '/\\');
    }

    /**
     * Strict server-side backup filename validation (blocks all path traversal).
     */
    public static function isValidBackupFilename(string $filename): bool
    {
        return preg_match('/^docvault_(database|documents|complete|safety)_\d{8}_\d{6}_[0-9a-f]{8}\.zip$/', $filename) === 1;
    }

    /**
     * Resolve a validated backup filename strictly inside backupRoot().
     */
    public static function resolveBackupPath(string $filename): ?string
    {
        if (!self::isValidBackupFilename($filename)) {
            return null;
        }

        $root = self::backupRoot();
        $candidate = $root . DIRECTORY_SEPARATOR . $filename;
        $real = realpath($candidate);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }

        $prefix = $root . DIRECTORY_SEPARATOR;
        $withinRoot = DIRECTORY_SEPARATOR === '\\'
            ? stripos($real, $prefix) === 0
            : str_starts_with($real, $prefix);

        return $withinRoot ? $real : null;
    }

    /**
     * List available valid backups sorted newest first.
     *
     * @return array<int, array{filename: string, type: string, size: int, created_at: string, sha256: string}>
     */
    public static function listBackups(): array
    {
        $root = self::backupRoot();
        $items = @scandir($root);
        if (!is_array($items)) {
            return [];
        }

        $backups = [];
        foreach ($items as $item) {
            if (!self::isValidBackupFilename($item)) {
                continue;
            }
            $full = $root . DIRECTORY_SEPARATOR . $item;
            if (!is_file($full) || !is_readable($full)) {
                continue;
            }

            $size = (int) (@filesize($full) ?: 0);
            $mtime = (int) (@filemtime($full) ?: time());
            $type = self::extractTypeFromFilename($item);

            $sidecar = $full . '.sha256';
            $sha256 = '';
            if (is_file($sidecar) && is_readable($sidecar)) {
                $rawHash = trim((string) @file_get_contents($sidecar));
                if (preg_match('/^[0-9a-f]{64}$/', $rawHash) === 1) {
                    $sha256 = $rawHash;
                }
            }
            if ($sha256 === '') {
                $sha256 = (string) (@hash_file('sha256', $full) ?: '');
            }

            $backups[] = [
                'filename'   => $item,
                'type'       => $type,
                'size'       => $size,
                'created_at' => date('Y-m-d H:i:s', $mtime),
                'mtime'      => $mtime,
                'sha256'     => $sha256,
            ];
        }

        usort($backups, static function (array $a, array $b): int {
            if ($b['mtime'] !== $a['mtime']) {
                return $b['mtime'] <=> $a['mtime'];
            }
            return strcmp($b['filename'], $a['filename']);
        });

        foreach ($backups as &$b) {
            unset($b['mtime']);
        }
        unset($b);

        return $backups;
    }

    /**
     * Create a verified backup archive ('database', 'documents', 'complete', or 'safety').
     *
     * @return array{ok: bool, filename: string, type: string, size: int, sha256: string, file_count: int, error: ?string}
     */
    public static function createBackup(string $type): array
    {
        $type = strtolower(trim($type));
        if (!in_array($type, ['database', 'documents', 'complete', 'safety'], true)) {
            return self::createResult(false, '', $type, 0, '', 0, 'Invalid backup type requested.');
        }

        $includeDb = in_array($type, ['database', 'complete', 'safety'], true);
        $includeDocs = in_array($type, ['documents', 'complete', 'safety'], true);

        try {
            $root = self::backupRoot();
        } catch (RuntimeException $e) {
            error_log('DocVault backup root error: ' . $e->getMessage());
            return self::createResult(false, '', $type, 0, '', 0, 'Backup storage is temporarily unavailable.');
        }

        $timestamp = date('Ymd_His');
        $rand = bin2hex(random_bytes(4));
        $filename = "docvault_{$type}_{$timestamp}_{$rand}.zip";
        $finalPath = $root . DIRECTORY_SEPARATOR . $filename;
        $tempPath = $finalPath . '.tmp';

        /** @var array<string, array{source: string, data?: string, path?: string, size: int, sha256: string}> $entries */
        $entries = [];
        $manifestFiles = [];
        $dbEngine = '';

        try {
            if ($includeDb) {
                $dbExport = self::exportDatabase();
                $dbEngine = $dbExport['db_engine'];

                $jsonBytes = $dbExport['json'];
                $sqlBytes = $dbExport['sql'];

                $entries['database.json'] = [
                    'source' => 'memory',
                    'data'   => $jsonBytes,
                    'size'   => strlen($jsonBytes),
                    'sha256' => hash('sha256', $jsonBytes),
                ];
                $entries['database.sql'] = [
                    'source' => 'memory',
                    'data'   => $sqlBytes,
                    'size'   => strlen($sqlBytes),
                    'sha256' => hash('sha256', $sqlBytes),
                ];
            }

            if ($includeDocs) {
                $storageRoot = Document::storageRoot();
                $docFiles = self::collectStorageFiles($storageRoot);
                foreach ($docFiles as $relPath => $fullPath) {
                    if (!is_readable($fullPath)) {
                        throw new RuntimeException('One or more stored documents could not be read.');
                    }
                    $size = @filesize($fullPath);
                    $hash = @hash_file('sha256', $fullPath);
                    if ($size === false || $hash === false) {
                        throw new RuntimeException('Could not compute checksum for a stored document.');
                    }
                    $archiveKey = 'documents/' . $relPath;
                    $entries[$archiveKey] = [
                        'source' => 'file',
                        'path'   => $fullPath,
                        'size'   => (int) $size,
                        'sha256' => $hash,
                    ];
                }
            }

            foreach ($entries as $entryName => $meta) {
                $manifestFiles[$entryName] = [
                    'size'   => $meta['size'],
                    'sha256' => $meta['sha256'],
                ];
            }

            $manifest = [
                'format_version' => self::FORMAT_VERSION,
                'app'            => 'DocVault',
                'type'           => $type,
                'created_at'     => date('c'),
                'php_version'    => PHP_VERSION,
                'db_engine'      => $dbEngine,
                'tables'         => $includeDb ? array_keys(self::TABLE_SCHEMAS) : [],
                'file_count'     => count($manifestFiles),
                'files'          => $manifestFiles,
            ];

            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $entries['manifest.json'] = [
                'source' => 'memory',
                'data'   => $manifestJson,
                'size'   => strlen($manifestJson),
                'sha256' => hash('sha256', $manifestJson),
            ];

            self::writeZipArchive($tempPath, $entries);

            $archiveSha256 = @hash_file('sha256', $tempPath);
            $archiveSize = @filesize($tempPath);
            if ($archiveSha256 === false || $archiveSize === false || $archiveSize <= 0) {
                throw new RuntimeException('Failed to finalize backup archive.');
            }

            if (!@rename($tempPath, $finalPath)) {
                throw new RuntimeException('Failed to save backup archive.');
            }
            @chmod($finalPath, 0640);
            @file_put_contents($finalPath . '.sha256', $archiveSha256 . "\n");
            @chmod($finalPath . '.sha256', 0640);

            // Mandatory integrity verification before declaring backup successful
            $verify = self::verifyBackup($filename);
            if (!$verify['ok']) {
                @unlink($finalPath);
                @unlink($finalPath . '.sha256');
                return self::createResult(false, '', $type, 0, '', 0, 'Backup verification failed: ' . $verify['error']);
            }

            return self::createResult(true, $filename, $type, (int) $archiveSize, $archiveSha256, count($manifestFiles), null);
        } catch (Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            error_log('DocVault backup creation failed: ' . $e->getMessage());
            return self::createResult(false, '', $type, 0, '', 0, 'Could not generate backup. Please try again.');
        }
    }

    /**
     * Verify a backup archive's sidecar SHA-256, ZIP entries (no traversal/unexpected paths),
     * manifest.json schema, every file's size and SHA-256 checksum, and database.json structure.
     *
     * @return array{ok: bool, error: ?string, manifest: ?array<string, mixed>, archive_sha256: string}
     */
    public static function verifyBackup(string $filename): array
    {
        $fullPath = self::resolveBackupPath($filename);
        if ($fullPath === null) {
            return ['ok' => false, 'error' => 'Backup file could not be found.', 'manifest' => null, 'archive_sha256' => ''];
        }

        $actualArchiveHash = @hash_file('sha256', $fullPath);
        if ($actualArchiveHash === false) {
            return ['ok' => false, 'error' => 'Could not read backup archive.', 'manifest' => null, 'archive_sha256' => ''];
        }

        $sidecarPath = $fullPath . '.sha256';
        if (is_file($sidecarPath) && is_readable($sidecarPath)) {
            $expectedArchiveHash = trim((string) @file_get_contents($sidecarPath));
            if ($expectedArchiveHash !== '' && !hash_equals($expectedArchiveHash, $actualArchiveHash)) {
                return ['ok' => false, 'error' => 'Backup archive checksum mismatch (file may be corrupted or tampered).', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }
        }

        $archiveEntries = self::listZipEntries($fullPath);
        if ($archiveEntries === null || $archiveEntries === []) {
            return ['ok' => false, 'error' => 'Backup archive is corrupted or not a valid ZIP file.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
        }

        // Reject any unsafe or unexpected entry path before reading contents
        foreach ($archiveEntries as $entryName) {
            if (!self::isAllowedArchiveEntryPath($entryName)) {
                return ['ok' => false, 'error' => 'Backup archive contains a disallowed or unsafe file path.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }
        }

        if (!in_array('manifest.json', $archiveEntries, true)) {
            return ['ok' => false, 'error' => 'Backup archive is missing manifest.json.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
        }

        $manifestRaw = self::readZipEntry($fullPath, 'manifest.json');
        if ($manifestRaw === null) {
            return ['ok' => false, 'error' => 'Could not read manifest.json from backup archive.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
        }

        $manifest = json_decode($manifestRaw, true);
        if (
            !is_array($manifest)
            || ($manifest['app'] ?? '') !== 'DocVault'
            || (int) ($manifest['format_version'] ?? 0) !== self::FORMAT_VERSION
            || !in_array($manifest['type'] ?? '', ['database', 'documents', 'complete', 'safety'], true)
            || !is_array($manifest['files'] ?? null)
        ) {
            return ['ok' => false, 'error' => 'Backup manifest is invalid or incompatible.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
        }

        $manifestFiles = $manifest['files'];
        $expectedEntries = array_merge(['manifest.json'], array_keys($manifestFiles));
        sort($expectedEntries);
        $actualSorted = $archiveEntries;
        sort($actualSorted);

        if ($expectedEntries !== $actualSorted) {
            return ['ok' => false, 'error' => 'Backup archive entries do not match manifest.json.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
        }

        // Verify every file's size and SHA-256 checksum
        foreach ($manifestFiles as $entryName => $expectedMeta) {
            if (!is_string($entryName) || !is_array($expectedMeta)) {
                return ['ok' => false, 'error' => 'Invalid file entry in manifest.json.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }
            $expectedHash = (string) ($expectedMeta['sha256'] ?? '');
            $expectedSize = (int) ($expectedMeta['size'] ?? -1);
            if (preg_match('/^[0-9a-f]{64}$/', $expectedHash) !== 1 || $expectedSize < 0) {
                return ['ok' => false, 'error' => 'Malformed checksum metadata in manifest.json.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }

            $content = self::readZipEntry($fullPath, $entryName);
            if ($content === null) {
                return ['ok' => false, 'error' => 'Failed to extract entry "' . $entryName . '" during verification.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }
            if (strlen($content) !== $expectedSize || !hash_equals($expectedHash, hash('sha256', $content))) {
                return ['ok' => false, 'error' => 'Checksum verification failed for "' . $entryName . '".', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }

            if ($entryName === 'database.json' && !self::isValidDatabaseSnapshot($content)) {
                return ['ok' => false, 'error' => 'Database snapshot inside backup is invalid or corrupted.', 'manifest' => null, 'archive_sha256' => $actualArchiveHash];
            }
        }

        return ['ok' => true, 'error' => null, 'manifest' => $manifest, 'archive_sha256' => $actualArchiveHash];
    }

    /**
     * Delete a backup archive and its sidecar checksum file.
     *
     * @return array{ok: bool, error: ?string}
     */
    public static function deleteBackup(string $filename): array
    {
        $fullPath = self::resolveBackupPath($filename);
        if ($fullPath === null) {
            return ['ok' => false, 'error' => 'Backup file could not be found.'];
        }

        if (!@unlink($fullPath)) {
            return ['ok' => false, 'error' => 'Could not delete the backup file.'];
        }

        $sidecar = $fullPath . '.sha256';
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * Safely restore a verified backup after creating a pre-restore safety backup.
     * Restores ONLY whitelisted database tables via PDO prepared statements and/or
     * verified document files strictly inside Document::storageRoot().
     *
     * @return array{ok: bool, error: ?string, safety_backup: string, tables_restored: int, rows_restored: int, files_restored: int}
     */
    public static function restoreBackup(string $filename, bool $createSafetyBackup = true): array
    {
        $fail = static fn(string $error, string $safety = ''): array => [
            'ok'              => false,
            'error'           => $error,
            'safety_backup'   => $safety,
            'tables_restored' => 0,
            'rows_restored'   => 0,
            'files_restored'  => 0,
        ];

        $verify = self::verifyBackup($filename);
        if (!$verify['ok'] || !is_array($verify['manifest'])) {
            return $fail('Restore aborted — ' . ($verify['error'] ?? 'backup verification failed.'));
        }

        $fullPath = self::resolveBackupPath($filename);
        if ($fullPath === null) {
            return $fail('Backup file could not be found.');
        }

        $safetyFilename = '';
        if ($createSafetyBackup) {
            $safety = self::createBackup('safety');
            if (!$safety['ok']) {
                return $fail('Restore aborted — could not create pre-restore safety backup.');
            }
            $safetyFilename = $safety['filename'];
        }

        $manifest = $verify['manifest'];
        $manifestFiles = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
        $hasDb = isset($manifestFiles['database.json']);
        $docEntries = [];
        foreach (array_keys($manifestFiles) as $entryName) {
            if (str_starts_with($entryName, 'documents/')) {
                $docEntries[] = $entryName;
            }
        }

        $tablesRestored = 0;
        $rowsRestored = 0;
        $filesRestored = 0;

        try {
            if ($hasDb) {
                $dbRaw = self::readZipEntry($fullPath, 'database.json');
                if ($dbRaw === null) {
                    throw new RuntimeException('Could not read database.json from backup.');
                }
                $dbRes = self::restoreDatabaseSnapshot($dbRaw);
                $tablesRestored = $dbRes['tables'];
                $rowsRestored = $dbRes['rows'];
            }

            if ($docEntries !== []) {
                $filesRestored = self::restoreDocumentsFromArchive($fullPath, $docEntries);
            }
        } catch (Throwable $e) {
            error_log('DocVault restore failed: ' . $e->getMessage());
            return $fail(
                'Restore failed cleanly. Your pre-restore safety backup (' . ($safetyFilename !== '' ? $safetyFilename : 'none') . ') is intact.',
                $safetyFilename
            );
        }

        return [
            'ok'              => true,
            'error'           => null,
            'safety_backup'   => $safetyFilename,
            'tables_restored' => $tablesRestored,
            'rows_restored'   => $rowsRestored,
            'files_restored'  => $filesRestored,
        ];
    }

    /**
     * Export all whitelisted tables into structured JSON + SQL dump via PDO.
     *
     * @return array{json: string, sql: string, db_engine: string}
     */
    private static function exportDatabase(): array
    {
        $pdo = Database::connection();
        $dbEngine = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

        $tablesData = [];
        $sqlLines = [
            '-- DocVault Database Backup',
            '-- Generated: ' . date('c'),
            '-- Engine: ' . $dbEngine,
            'SET NAMES utf8mb4;',
            'SET FOREIGN_KEY_CHECKS = 0;',
            '',
        ];

        $pdo->beginTransaction();
        try {
            foreach (self::TABLE_SCHEMAS as $table => $columns) {
                $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch();
                $createSql = is_array($createRow) ? (string) ($createRow['Create Table'] ?? '') : '';
                if ($createSql !== '') {
                    $sqlLines[] = "DROP TABLE IF EXISTS `{$table}`;";
                    $sqlLines[] = $createSql . ';';
                    $sqlLines[] = '';
                }

                $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
                $stmt = $pdo->prepare("SELECT {$colList} FROM `{$table}` ORDER BY `id` ASC");
                $stmt->execute();
                $rows = $stmt->fetchAll();
                $tablesData[$table] = $rows;

                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($columns as $col) {
                        $v = $row[$col] ?? null;
                        $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                    }
                    $sqlLines[] = "INSERT INTO `{$table}` ({$colList}) VALUES (" . implode(', ', $vals) . ');';
                }
                if ($rows !== []) {
                    $sqlLines[] = '';
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $sqlLines[] = 'SET FOREIGN_KEY_CHECKS = 1;';
        $sqlLines[] = '';

        $snapshot = [
            'format_version' => self::FORMAT_VERSION,
            'generated_at'   => date('c'),
            'tables'         => $tablesData,
        ];

        return [
            'json'      => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'sql'       => implode("\n", $sqlLines),
            'db_engine' => $dbEngine,
        ];
    }

    private static function isValidDatabaseSnapshot(string $json): bool
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !is_array($decoded['tables'] ?? null)) {
            return false;
        }

        foreach ($decoded['tables'] as $table => $rows) {
            if (!isset(self::TABLE_SCHEMAS[$table]) || !is_array($rows)) {
                return false;
            }
            $allowedCols = array_flip(self::TABLE_SCHEMAS[$table]);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    return false;
                }
                foreach (array_keys($row) as $col) {
                    if (!isset($allowedCols[$col])) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * Restore whitelisted tables strictly using parameterized PDO prepared statements.
     *
     * @return array{tables: int, rows: int}
     */
    private static function restoreDatabaseSnapshot(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !is_array($decoded['tables'] ?? null)) {
            throw new RuntimeException('Invalid database snapshot.');
        }

        $pdo = Database::connection();
        $tablesCount = 0;
        $rowsCount = 0;

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $pdo->beginTransaction();

            // Clear tables in reverse dependency order
            foreach (array_reverse(array_keys(self::TABLE_SCHEMAS)) as $table) {
                $pdo->exec("DELETE FROM `{$table}`");
            }

            // Insert rows in parent-to-child order using prepared statements
            foreach (self::TABLE_SCHEMAS as $table => $columns) {
                $rows = $decoded['tables'][$table] ?? [];
                if (!is_array($rows)) {
                    continue;
                }
                $tablesCount++;
                if ($rows === []) {
                    continue;
                }

                $colSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO `{$table}` ({$colSql}) VALUES ({$placeholders})");

                foreach ($rows as $row) {
                    $params = [];
                    foreach ($columns as $col) {
                        $params[] = array_key_exists($col, $row) ? $row[$col] : null;
                    }
                    $stmt->execute($params);
                    $rowsCount++;
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        return ['tables' => $tablesCount, 'rows' => $rowsCount];
    }

    /**
     * Restore verified document files strictly inside Document::storageRoot().
     *
     * @param array<int, string> $docEntries
     */
    private static function restoreDocumentsFromArchive(string $archivePath, array $docEntries): int
    {
        $storageRoot = Document::storageRoot();
        $restored = 0;

        foreach ($docEntries as $entryName) {
            if (!self::isAllowedArchiveEntryPath($entryName) || !str_starts_with($entryName, 'documents/')) {
                throw new RuntimeException('Disallowed document entry during restore.');
            }

            $rel = substr($entryName, strlen('documents/'));
            $segments = explode('/', $rel);
            foreach ($segments as $seg) {
                if ($seg === '' || $seg === '.' || $seg === '..') {
                    throw new RuntimeException('Unsafe path segment during restore.');
                }
            }

            $destPath = $storageRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
            $destDir = dirname($destPath);
            if (!is_dir($destDir) && !@mkdir($destDir, 0750, true) && !is_dir($destDir)) {
                throw new RuntimeException('Could not create target storage subdirectory.');
            }

            $realDestDir = realpath($destDir);
            $prefix = $storageRoot . DIRECTORY_SEPARATOR;
            $inStorage = $realDestDir !== false && (
                (DIRECTORY_SEPARATOR === '\\' ? strcasecmp($realDestDir, $storageRoot) === 0 : $realDestDir === $storageRoot)
                || (DIRECTORY_SEPARATOR === '\\' ? stripos($realDestDir, $prefix) === 0 : str_starts_with($realDestDir, $prefix))
            );
            if (!$inStorage) {
                throw new RuntimeException('Resolved restore target escaped private storage root.');
            }

            $bytes = self::readZipEntry($archivePath, $entryName);
            if ($bytes === null) {
                throw new RuntimeException('Could not read document entry from backup.');
            }

            $tmpFile = $destPath . '.restore.tmp';
            if (@file_put_contents($tmpFile, $bytes) === false || !@rename($tmpFile, $destPath)) {
                @unlink($tmpFile);
                throw new RuntimeException('Could not write restored document file.');
            }
            @chmod($destPath, 0640);
            $restored++;
        }

        return $restored;
    }

    /**
     * Recursively collect all files inside private document storage without modifying them.
     *
     * @return array<string, string> relativePath (forward slashes) => absolutePath
     */
    private static function collectStorageFiles(string $storageRoot): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($storageRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof SplFileInfo || !$fileInfo->isFile()) {
                continue;
            }
            $fullPath = $fileInfo->getRealPath();
            if ($fullPath === false) {
                continue;
            }
            $rel = substr($fullPath, strlen($storageRoot) + 1);
            $rel = str_replace('\\', '/', $rel);
            if (self::isAllowedArchiveEntryPath('documents/' . $rel)) {
                $files[$rel] = $fullPath;
            }
        }

        ksort($files);
        return $files;
    }

    /**
     * Strict whitelist of allowed archive entry paths (blocks path traversal & arbitrary files).
     */
    private static function isAllowedArchiveEntryPath(string $entryName): bool
    {
        if ($entryName === '' || str_contains($entryName, "\0") || str_contains($entryName, '\\')) {
            return false;
        }
        if (in_array($entryName, ['manifest.json', 'database.json', 'database.sql'], true)) {
            return true;
        }
        if (str_starts_with($entryName, 'documents/')) {
            $rel = substr($entryName, strlen('documents/'));
            if ($rel === '' || str_contains($rel, '..')) {
                return false;
            }
            return preg_match('#^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#', $rel) === 1;
        }
        return false;
    }

    /**
     * Write a standard PKZIP archive using ZipArchive when available or pure-PHP zlib fallback.
     *
     * @param array<string, array{source: string, data?: string, path?: string, size: int, sha256: string}> $entries
     */
    private static function writeZipArchive(string $destPath, array $entries): void
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($destPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create ZIP archive.');
            }
            foreach ($entries as $name => $meta) {
                if ($meta['source'] === 'file' && isset($meta['path'])) {
                    if (!$zip->addFile($meta['path'], $name)) {
                        $zip->close();
                        throw new RuntimeException('Could not add file to ZIP archive.');
                    }
                } else {
                    if (!$zip->addFromString($name, (string) ($meta['data'] ?? ''))) {
                        $zip->close();
                        throw new RuntimeException('Could not add data to ZIP archive.');
                    }
                }
            }
            if (!$zip->close()) {
                throw new RuntimeException('Could not finalize ZIP archive.');
            }
            return;
        }

        // Pure-PHP PKZIP writer (DEFLATE when zlib is available, STORE otherwise)
        $fh = @fopen($destPath, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Could not open backup archive for writing.');
        }

        $centralDir = '';
        $offset = 0;
        $count = 0;

        try {
            foreach ($entries as $name => $meta) {
                $raw = $meta['source'] === 'file' && isset($meta['path'])
                    ? (string) file_get_contents($meta['path'])
                    : (string) ($meta['data'] ?? '');

                $uncompSize = strlen($raw);
                $crc = crc32($raw);
                $method = 0;
                $compressed = $raw;

                if (function_exists('gzdeflate') && $uncompSize > 0) {
                    $deflated = @gzdeflate($raw, 6);
                    if (is_string($deflated) && strlen($deflated) < $uncompSize) {
                        $method = 8;
                        $compressed = $deflated;
                    }
                }
                $compSize = strlen($compressed);
                $nameLen = strlen($name);

                $localHeader = pack(
                    'VvvvvvVVVvv',
                    0x04034b50, // local file header signature
                    20,         // version needed
                    0,          // general purpose bit flag
                    $method,    // compression method
                    0,          // mod time
                    0,          // mod date
                    $crc,       // crc-32
                    $compSize,  // compressed size
                    $uncompSize,// uncompressed size
                    $nameLen,   // file name length
                    0           // extra field length
                );

                fwrite($fh, $localHeader . $name . $compressed);

                $centralDir .= pack(
                    'VvvvvvvVVVvvvvvVV',
                    0x02014b50, // central file header signature
                    20,         // version made by
                    20,         // version needed
                    0,          // flag
                    $method,    // compression method
                    0,          // mod time
                    0,          // mod date
                    $crc,       // crc-32
                    $compSize,  // compressed size
                    $uncompSize,// uncompressed size
                    $nameLen,   // file name length
                    0,          // extra length
                    0,          // comment length
                    0,          // disk number start
                    0,          // internal file attributes
                    0,          // external file attributes
                    $offset     // relative offset of local header
                ) . $name;

                $offset += strlen($localHeader) + $nameLen + $compSize;
                $count++;
            }

            $cdSize = strlen($centralDir);
            $eocd = pack(
                'VvvvvVVv',
                0x06054b50, // end of central dir signature
                0,          // disk number
                0,          // start disk
                $count,     // entries on this disk
                $count,     // total entries
                $cdSize,    // size of central dir
                $offset,    // offset of central dir
                0           // comment length
            );

            fwrite($fh, $centralDir . $eocd);
        } finally {
            fclose($fh);
        }
    }

    /**
     * List all entry names in a ZIP archive (ZipArchive or pure-PHP fallback).
     *
     * @return array<int, string>|null
     */
    private static function listZipEntries(string $path): ?array
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return null;
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
            $zip->close();
            return $names;
        }

        $entries = self::parseZipCentralDir($path);
        return $entries === null ? null : array_keys($entries);
    }

    /**
     * Read a single entry from a ZIP archive (ZipArchive or pure-PHP fallback).
     */
    private static function readZipEntry(string $path, string $entryName): ?string
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return null;
            }
            $content = $zip->getFromName($entryName);
            $zip->close();
            return is_string($content) ? $content : null;
        }

        $entries = self::parseZipCentralDir($path);
        $entry = $entries[$entryName] ?? null;
        if ($entry === null) {
            return null;
        }

        $data = @file_get_contents($path);
        if (!is_string($data)) {
            return null;
        }

        $offset = $entry['local_offset'];
        if ($offset + 30 > strlen($data) || substr($data, $offset, 4) !== "PK\x03\x04") {
            return null;
        }
        $localHeader = unpack('vnameLen/vextraLen', substr($data, $offset + 26, 4));
        if ($localHeader === false) {
            return null;
        }
        $dataStart = $offset + 30 + (int) $localHeader['nameLen'] + (int) $localHeader['extraLen'];
        $compSize = $entry['compressed_size'];
        if ($dataStart + $compSize > strlen($data)) {
            return null;
        }

        $raw = substr($data, $dataStart, $compSize);
        if ($entry['method'] === 0) {
            return $raw;
        }
        if ($entry['method'] === 8 && function_exists('gzinflate')) {
            $inflated = @gzinflate($raw);
            return is_string($inflated) ? $inflated : null;
        }
        return null;
    }

    /**
     * Pure-PHP ZIP Central Directory parser.
     *
     * @return array<string, array{method: int, compressed_size: int, uncompressed_size: int, local_offset: int}>|null
     */
    private static function parseZipCentralDir(string $path): ?array
    {
        $data = @file_get_contents($path);
        if (!is_string($data) || strlen($data) < 22) {
            return null;
        }

        $len = strlen($data);
        $searchStart = max(0, $len - 65557);
        $eocdPos = strrpos($data, "PK\x05\x06", $searchStart);
        if ($eocdPos === false || $eocdPos + 22 > $len) {
            return null;
        }

        $eocd = unpack('ventries/VcdSize/VcdOffset', substr($data, $eocdPos + 10, 10));
        if ($eocd === false) {
            return null;
        }

        $cdOffset = (int) $eocd['cdOffset'];
        $cdSize = (int) $eocd['cdSize'];
        $entryCount = (int) $eocd['entries'];
        if ($cdOffset < 0 || $cdSize < 0 || $cdOffset + $cdSize > $eocdPos) {
            return null;
        }

        $entries = [];
        $pos = $cdOffset;
        for ($i = 0; $i < $entryCount && $pos + 46 <= $cdOffset + $cdSize; $i++) {
            if (substr($data, $pos, 4) !== "PK\x01\x02") {
                return null;
            }
            $hdr = unpack(
                'vmethod/x8/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/x8/VlocalOffset',
                substr($data, $pos + 10, 36)
            );
            if ($hdr === false) {
                return null;
            }
            $nameLen = (int) $hdr['nameLen'];
            $extraLen = (int) $hdr['extraLen'];
            $commentLen = (int) $hdr['commentLen'];
            if ($pos + 46 + $nameLen + $extraLen + $commentLen > $cdOffset + $cdSize) {
                return null;
            }
            $name = substr($data, $pos + 46, $nameLen);
            $entries[$name] = [
                'method'            => (int) $hdr['method'],
                'compressed_size'   => (int) $hdr['compSize'],
                'uncompressed_size' => (int) $hdr['uncompSize'],
                'local_offset'      => (int) $hdr['localOffset'],
            ];
            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        return $entries;
    }

    private static function extractTypeFromFilename(string $filename): string
    {
        if (preg_match('/^docvault_(database|documents|complete|safety)_/', $filename, $m) === 1) {
            return $m[1];
        }
        return 'unknown';
    }

    /**
     * @return array{ok: bool, filename: string, type: string, size: int, sha256: string, file_count: int, error: ?string}
     */
    private static function createResult(
        bool $ok,
        string $filename,
        string $type,
        int $size,
        string $sha256,
        int $fileCount,
        ?string $error
    ): array {
        return [
            'ok'         => $ok,
            'filename'   => $filename,
            'type'       => $type,
            'size'       => $size,
            'sha256'     => $sha256,
            'file_count' => $fileCount,
            'error'      => $error,
        ];
    }
}
