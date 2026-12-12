<?php
declare(strict_types=1);

/**
 * Document - manages user-owned documents, secure file uploads, downloads,
 * deletions, and activity logging.
 *
 * Every query is strictly scoped by the authenticated user's ID.
 * Physical files are stored outside the webroot under config('storage_path')
 * using random server-generated filenames.
 */
final class Document
{
    public const TITLE_MAX_LENGTH   = 150;
    public const PERSON_MAX_LENGTH  = 100;
    public const NOTES_MAX_LENGTH   = 2000;
    public const DOCX_MIME          = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    public const ALLOWED_PAGE_SIZES = [10, 20, 50];
    public const DEFAULT_PAGE_SIZE  = 10;
    public const DEFAULT_SORT       = 'uploaded_desc';

    /**
     * Strict server-side sort whitelist with deterministic secondary ordering
     * and NULL-last handling for expiry dates and categories.
     *
     * @var array<string, array{label: string, order_by: string}>
     */
    private const SORT_WHITELIST = [
        'uploaded_desc' => ['label' => 'Upload date: Newest',   'order_by' => 'd.created_at DESC, d.id DESC'],
        'uploaded_asc'  => ['label' => 'Upload date: Oldest',   'order_by' => 'd.created_at ASC, d.id ASC'],
        'title_asc'     => ['label' => 'Title: A–Z',            'order_by' => 'd.title ASC, d.id ASC'],
        'title_desc'    => ['label' => 'Title: Z–A',            'order_by' => 'd.title DESC, d.id DESC'],
        'expiry_asc'    => ['label' => 'Expiry date: Earliest', 'order_by' => 'CASE WHEN d.expiry_date IS NULL THEN 1 ELSE 0 END ASC, d.expiry_date ASC, d.id ASC'],
        'expiry_desc'   => ['label' => 'Expiry date: Latest',   'order_by' => 'CASE WHEN d.expiry_date IS NULL THEN 1 ELSE 0 END ASC, d.expiry_date DESC, d.id DESC'],
        'category_asc'  => ['label' => 'Category: A–Z',         'order_by' => 'CASE WHEN c.name IS NULL THEN 1 ELSE 0 END ASC, c.name ASC, d.title ASC, d.id ASC'],
        'category_desc' => ['label' => 'Category: Z–A',         'order_by' => 'CASE WHEN c.name IS NULL THEN 1 ELSE 0 END ASC, c.name DESC, d.title ASC, d.id DESC'],
    ];

    /**
     * @return array<string, string>
     */
    public static function sortOptions(): array
    {
        $options = [];
        foreach (self::SORT_WHITELIST as $key => $meta) {
            $options[$key] = $meta['label'];
        }
        return $options;
    }

    public static function normalizeSort(?string $raw): string
    {
        $key = $raw !== null ? strtolower(trim($raw)) : '';
        return isset(self::SORT_WHITELIST[$key]) ? $key : self::DEFAULT_SORT;
    }

    public static function normalizePageSize(mixed $raw): int
    {
        $parsed = filter_var($raw, FILTER_VALIDATE_INT);
        if ($parsed !== false && in_array($parsed, self::ALLOWED_PAGE_SIZES, true)) {
            return $parsed;
        }
        return self::DEFAULT_PAGE_SIZE;
    }

    public static function normalizePage(mixed $raw): int
    {
        $parsed = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed !== false ? $parsed : 1;
    }

    private function __construct()
    {
    }

    /**
     * Allowed upload extensions mapped to their canonical verified MIME types.
     * Reuses config('allowed_types') and guarantees PDF, JPG, JPEG, PNG, and DOCX support.
     *
     * @return array<string, string>
     */
    public static function allowedTypes(): array
    {
        $configured = config('allowed_types', []);
        $types = is_array($configured) ? $configured : [];

        $defaults = [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'docx' => self::DOCX_MIME,
        ];

        $normalized = [];
        foreach (array_merge($defaults, $types) as $ext => $mime) {
            if (is_string($ext) && is_string($mime) && $ext !== '' && $mime !== '') {
                $normalized[strtolower($ext)] = $mime;
            }
        }
        return $normalized;
    }

    public static function maxUploadBytes(): int
    {
        return max(1, (int) config('max_upload_bytes', 5 * 1024 * 1024));
    }

    public static function useDatabaseStorage(): bool
    {
        return storage_driver() === 'database';
    }

    /**
     * Fetch the binary file payload for a single owned document when STORAGE_DRIVER=database.
     * Never called by listing/dashboard queries so list queries remain fast.
     */
    private static function fetchFileData(int $userId, int $documentId): ?string
    {
        $stmt = Database::connection()->prepare(
            'SELECT file_data FROM documents WHERE id = :id AND user_id = :user_id LIMIT 1'
        );
        $stmt->bindValue(':id', $documentId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $data = $stmt->fetchColumn();

        if (!is_string($data) || $data === '') {
            return null;
        }
        return $data;
    }

    /**
     * Resolve and verify the private storage root outside the public webroot.
     */
    public static function storageRoot(): string
    {
        $configured = trim((string) config('storage_path', ''));
        if ($configured === '') {
            throw new RuntimeException('Document storage is not configured.');
        }

        if (!is_dir($configured) && !@mkdir($configured, 0750, true) && !is_dir($configured)) {
            throw new RuntimeException('Document storage directory is unavailable.');
        }

        $real = realpath($configured);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('Document storage directory is not writable.');
        }

        return rtrim($real, '/\\');
    }

    /**
     * Safely resolve a stored relative path within the private storage root.
     * Returns null if the path attempts traversal or does not point to a readable file.
     */
    public static function resolveSafeFilePath(string $relativePath): ?string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        $normalized = str_replace('\\', '/', $relativePath);
        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:#', $normalized) === 1) {
            return null;
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $root = self::storageRoot();
        $candidate = $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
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
     * Distinct family member / person names from the authenticated user's own documents.
     *
     * @return array<int, string>
     */
    public static function personNamesForUser(int $userId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT DISTINCT person_name
             FROM documents
             WHERE user_id = :user_id
               AND person_name IS NOT NULL
               AND TRIM(person_name) <> ''
             ORDER BY person_name ASC"
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * List documents belonging only to the authenticated user, with optional
     * title/person search, category filtering, family member filtering, expiry status filtering, and sorting.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForUser(
        int $userId,
        string $search = '',
        ?int $categoryId = null,
        bool $uncategorisedOnly = false,
        ?string $personName = null,
        ?string $status = null,
        string $sort = self::DEFAULT_SORT
    ): array {
        $filter = self::buildFilterClause($userId, $search, $categoryId, $uncategorisedOnly, $personName, $status);
        $safeSort = self::normalizeSort($sort);
        $orderBy = self::SORT_WHITELIST[$safeSort]['order_by'];

        $sql = 'SELECT d.id, d.category_id, d.title, d.person_name, d.original_filename,
                       d.stored_filename, d.file_type, d.file_size, d.notes, d.expiry_date,
                       d.created_at, d.updated_at, c.name AS category_name
                FROM documents d
                LEFT JOIN categories c ON c.id = d.category_id AND c.user_id = d.user_id
                WHERE ' . $filter['where'] . '
                ORDER BY ' . $orderBy;

        $stmt = Database::connection()->prepare($sql);
        self::bindFilterParams($stmt, $filter['params']);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Server-side paginated, sorted, and filtered document listing for the authenticated user.
     * Uses a separate COUNT query and LIMIT/OFFSET without loading full result sets into memory.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, from: int, to: int, sort: string}
     */
    public static function paginateForUser(
        int $userId,
        string $search = '',
        ?int $categoryId = null,
        bool $uncategorisedOnly = false,
        ?string $personName = null,
        ?string $status = null,
        string $sort = self::DEFAULT_SORT,
        int $page = 1,
        int $perPage = self::DEFAULT_PAGE_SIZE
    ): array {
        $safeSort = self::normalizeSort($sort);
        $safePerPage = self::normalizePageSize($perPage);
        $requestedPage = self::normalizePage($page);

        $filter = self::buildFilterClause($userId, $search, $categoryId, $uncategorisedOnly, $personName, $status);
        $pdo = Database::connection();

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM documents d WHERE ' . $filter['where']);
        self::bindFilterParams($countStmt, $filter['params']);
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $totalPages = $total > 0 ? (int) ceil($total / $safePerPage) : 1;
        $safePage = min($requestedPage, $totalPages);
        $offset = ($safePage - 1) * $safePerPage;

        if ($total === 0) {
            return [
                'items'       => [],
                'total'       => 0,
                'page'        => 1,
                'per_page'    => $safePerPage,
                'total_pages' => 1,
                'from'        => 0,
                'to'          => 0,
                'sort'        => $safeSort,
            ];
        }

        $orderBy = self::SORT_WHITELIST[$safeSort]['order_by'];
        $sql = 'SELECT d.id, d.category_id, d.title, d.person_name, d.original_filename,
                       d.stored_filename, d.file_type, d.file_size, d.notes, d.expiry_date,
                       d.created_at, d.updated_at, c.name AS category_name
                FROM documents d
                LEFT JOIN categories c ON c.id = d.category_id AND c.user_id = d.user_id
                WHERE ' . $filter['where'] . '
                ORDER BY ' . $orderBy . '
                LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($sql);
        self::bindFilterParams($stmt, $filter['params']);
        $stmt->bindValue(':limit', $safePerPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll();

        $from = $offset + 1;
        $to = $offset + count($items);

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $safePage,
            'per_page'    => $safePerPage,
            'total_pages' => $totalPages,
            'from'        => $from,
            'to'          => $to,
            'sort'        => $safeSort,
        ];
    }

    /**
     * Build parameterized WHERE clause shared by count, list, and paginate queries.
     *
     * @return array{where: string, params: array<string, array{value: mixed, type: int}>}
     */
    private static function buildFilterClause(
        int $userId,
        string $search,
        ?int $categoryId,
        bool $uncategorisedOnly,
        ?string $personName,
        ?string $status
    ): array {
        $conditions = ['d.user_id = :user_id'];
        $params = [
            ':user_id' => ['value' => $userId, 'type' => PDO::PARAM_INT],
        ];

        $search = trim($search);
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $like = '%' . $escaped . '%';
            $conditions[] = "(d.title LIKE :search_title ESCAPE '\\\\' OR d.person_name LIKE :search_person ESCAPE '\\\\')";
            $params[':search_title'] = ['value' => $like, 'type' => PDO::PARAM_STR];
            $params[':search_person'] = ['value' => $like, 'type' => PDO::PARAM_STR];
        }

        if ($uncategorisedOnly) {
            $conditions[] = 'd.category_id IS NULL';
        } elseif ($categoryId !== null) {
            $conditions[] = 'd.category_id = :category_id';
            $params[':category_id'] = ['value' => $categoryId, 'type' => PDO::PARAM_INT];
        }

        $personName = $personName !== null ? trim($personName) : '';
        if ($personName !== '') {
            $conditions[] = 'd.person_name = :person_name';
            $params[':person_name'] = ['value' => $personName, 'type' => PDO::PARAM_STR];
        }

        $normalizedStatus = $status !== null ? strtolower(trim($status)) : '';
        if (in_array($normalizedStatus, ['valid', 'expiring_soon', 'expired'], true)) {
            $warningDays = max(0, (int) config('expiry_warning_days', 30));
            $todayDate = new DateTimeImmutable('today');
            $today = $todayDate->format('Y-m-d');
            $warningEnd = $todayDate->modify('+' . $warningDays . ' days')->format('Y-m-d');

            if ($normalizedStatus === 'valid') {
                $conditions[] = '(d.expiry_date IS NULL OR d.expiry_date > :warn_end)';
                $params[':warn_end'] = ['value' => $warningEnd, 'type' => PDO::PARAM_STR];
            } elseif ($normalizedStatus === 'expiring_soon') {
                $conditions[] = 'd.expiry_date IS NOT NULL AND d.expiry_date >= :today AND d.expiry_date <= :warn_end';
                $params[':today'] = ['value' => $today, 'type' => PDO::PARAM_STR];
                $params[':warn_end'] = ['value' => $warningEnd, 'type' => PDO::PARAM_STR];
            } elseif ($normalizedStatus === 'expired') {
                $conditions[] = 'd.expiry_date IS NOT NULL AND d.expiry_date < :today';
                $params[':today'] = ['value' => $today, 'type' => PDO::PARAM_STR];
            }
        }

        return [
            'where'  => implode(' AND ', $conditions),
            'params' => $params,
        ];
    }

    /**
     * @param array<string, array{value: mixed, type: int}> $params
     */
    private static function bindFilterParams(PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $spec) {
            $stmt->bindValue($name, $spec['value'], $spec['type']);
        }
    }

    public static function countForUser(int $userId): int
    {
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM documents WHERE user_id = :user_id');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findForUser(int $id, int $userId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT d.id, d.user_id, d.category_id, d.title, d.person_name, d.original_filename,
                    d.stored_filename, d.file_path, d.file_type, d.file_size, d.notes,
                    d.expiry_date, d.created_at, d.updated_at, c.name AS category_name
             FROM documents d
             LEFT JOIN categories c ON c.id = d.category_id AND c.user_id = d.user_id
             WHERE d.id = :id AND d.user_id = :user_id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Validate metadata and file, store privately outside webroot, persist to MySQL,
     * and record an upload activity entry.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $file
     * @return array{ok: bool, errors: array<string, string>, document_id: ?int, title: string}
     */
    public static function upload(int $userId, array $input, ?array $file): array
    {
        $meta = self::validateMetadata($userId, $input);
        $errors = $meta['errors'];
        $title = $meta['title'];
        $categoryId = $meta['category_id'];
        $personName = $meta['person_name'];
        $expiryDate = $meta['expiry_date'];
        $notes = $meta['notes'];

        // 6. Validate uploaded file (extension, actual size, actual MIME type)
        $fileCheck = self::validateUploadedFile($file);
        if (!$fileCheck['ok']) {
            $errors['document_file'] = (string) $fileCheck['error'];
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'document_id' => null, 'title' => $title];
        }

        // 7. Store file privately (database MEDIUMBLOB when STORAGE_DRIVER=database, local disk otherwise)
        $useDbStorage = self::useDatabaseStorage();
        $userSubdir = 'user_' . $userId;
        $storedFilename = bin2hex(random_bytes(24)) . '.' . $fileCheck['extension'];
        $relativePath = $userSubdir . '/' . $storedFilename;
        $fullDestPath = null;
        $fileDataBytes = null;

        if ($useDbStorage) {
            $rawBytes = @file_get_contents($fileCheck['tmp_name']);
            if (!is_string($rawBytes) || strlen($rawBytes) !== $fileCheck['size']) {
                error_log('DocVault failed to read uploaded temp file for DB storage (user ' . $userId . ')');
                return [
                    'ok'          => false,
                    'errors'      => ['form' => 'Could not save the uploaded file. Please try again.'],
                    'document_id' => null,
                    'title'       => $title,
                ];
            }
            $fileDataBytes = $rawBytes;
        } else {
            try {
                $root = self::storageRoot();
            } catch (RuntimeException $e) {
                error_log('DocVault storage error: ' . $e->getMessage());
                return [
                    'ok'          => false,
                    'errors'      => ['form' => 'Document storage is temporarily unavailable. Please try again later.'],
                    'document_id' => null,
                    'title'       => $title,
                ];
            }

            $userDir = $root . DIRECTORY_SEPARATOR . $userSubdir;
            if (!is_dir($userDir) && !@mkdir($userDir, 0750, true) && !is_dir($userDir)) {
                error_log('DocVault failed to create user upload directory for user ' . $userId);
                return [
                    'ok'          => false,
                    'errors'      => ['form' => 'Could not save the uploaded file. Please try again.'],
                    'document_id' => null,
                    'title'       => $title,
                ];
            }

            $fullDestPath = $userDir . DIRECTORY_SEPARATOR . $storedFilename;
            if (!move_uploaded_file($fileCheck['tmp_name'], $fullDestPath)) {
                error_log('DocVault move_uploaded_file failed for user ' . $userId);
                return [
                    'ok'          => false,
                    'errors'      => ['form' => 'Could not save the uploaded file. Please try again.'],
                    'document_id' => null,
                    'title'       => $title,
                ];
            }
            @chmod($fullDestPath, 0640);
        }

        // 8. Save metadata (and optional file_data) + upload activity in a transaction; clean up on failure
        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();

            if ($useDbStorage) {
                $stmt = $pdo->prepare(
                    'INSERT INTO documents
                        (user_id, category_id, title, person_name, original_filename, stored_filename,
                         file_path, file_type, file_size, file_data, notes, expiry_date)
                     VALUES
                        (:user_id, :category_id, :title, :person_name, :original_filename, :stored_filename,
                         :file_path, :file_type, :file_size, :file_data, :notes, :expiry_date)'
                );
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO documents
                        (user_id, category_id, title, person_name, original_filename, stored_filename,
                         file_path, file_type, file_size, notes, expiry_date)
                     VALUES
                        (:user_id, :category_id, :title, :person_name, :original_filename, :stored_filename,
                         :file_path, :file_type, :file_size, :notes, :expiry_date)'
                );
            }
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            if ($categoryId === null) {
                $stmt->bindValue(':category_id', null, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
            }
            $stmt->bindValue(':title', $title);
            $stmt->bindValue(':person_name', $personName, $personName === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':original_filename', $fileCheck['original_filename']);
            $stmt->bindValue(':stored_filename', $storedFilename);
            $stmt->bindValue(':file_path', $relativePath);
            $stmt->bindValue(':file_type', $fileCheck['mime']);
            $stmt->bindValue(':file_size', $fileCheck['size'], PDO::PARAM_INT);
            if ($useDbStorage) {
                $stmt->bindValue(':file_data', $fileDataBytes, PDO::PARAM_LOB);
            }
            $stmt->bindValue(':notes', $notes, $notes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':expiry_date', $expiryDate, $expiryDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->execute();

            $documentId = (int) $pdo->lastInsertId();
            self::recordActivity($pdo, $userId, $documentId, 'upload', $title);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($fullDestPath !== null && is_file($fullDestPath)) {
                @unlink($fullDestPath);
            }
            error_log('DocVault document insert failed: ' . $e->getMessage());
            return [
                'ok'          => false,
                'errors'      => ['form' => 'Could not save document details. Please try again.'],
                'document_id' => null,
                'title'       => $title,
            ];
        }

        return ['ok' => true, 'errors' => [], 'document_id' => $documentId, 'title' => $title];
    }

    /**
     * Update metadata (title, category, person_name, expiry_date, notes) for an owned document.
     * Never modifies the stored physical file or file metadata columns.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, status: string, errors: array<string, string>, title: string}
     */
    public static function updateMetadata(int $userId, int $documentId, array $input): array
    {
        $meta = self::validateMetadata($userId, $input);
        if ($meta['errors'] !== []) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => $meta['errors'], 'title' => $meta['title']];
        }

        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT id, title, category_id, person_name, expiry_date, notes
                 FROM documents
                 WHERE id = :id AND user_id = :user_id
                 FOR UPDATE'
            );
            $stmt->bindValue(':id', $documentId, PDO::PARAM_INT);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $current = $stmt->fetch();

            if ($current === false) {
                $pdo->commit();
                return ['ok' => false, 'status' => 'not_found', 'errors' => ['form' => 'That document could not be found.'], 'title' => ''];
            }

            $currentCategory = $current['category_id'] !== null ? (int) $current['category_id'] : null;
            $currentPerson = $current['person_name'] !== null && $current['person_name'] !== '' ? (string) $current['person_name'] : null;
            $currentExpiry = $current['expiry_date'] !== null && $current['expiry_date'] !== '' ? (string) $current['expiry_date'] : null;
            $currentNotes = $current['notes'] !== null && $current['notes'] !== '' ? (string) $current['notes'] : null;

            if (
                (string) $current['title'] === $meta['title']
                && $currentCategory === $meta['category_id']
                && $currentPerson === $meta['person_name']
                && $currentExpiry === $meta['expiry_date']
                && $currentNotes === $meta['notes']
            ) {
                $pdo->commit();
                return ['ok' => true, 'status' => 'unchanged', 'errors' => [], 'title' => $meta['title']];
            }

            $upd = $pdo->prepare(
                'UPDATE documents
                 SET title = :title,
                     category_id = :category_id,
                     person_name = :person_name,
                     expiry_date = :expiry_date,
                     notes = :notes
                 WHERE id = :id AND user_id = :user_id'
            );
            $upd->bindValue(':title', $meta['title']);
            if ($meta['category_id'] === null) {
                $upd->bindValue(':category_id', null, PDO::PARAM_NULL);
            } else {
                $upd->bindValue(':category_id', $meta['category_id'], PDO::PARAM_INT);
            }
            $upd->bindValue(':person_name', $meta['person_name'], $meta['person_name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':expiry_date', $meta['expiry_date'], $meta['expiry_date'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':notes', $meta['notes'], $meta['notes'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $upd->bindValue(':id', $documentId, PDO::PARAM_INT);
            $upd->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $upd->execute();

            self::recordActivity($pdo, $userId, $documentId, 'update', $meta['title']);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('DocVault document update failed: ' . $e->getMessage());
            return ['ok' => false, 'status' => 'update_failed', 'errors' => ['form' => 'Could not update document details. Please try again.'], 'title' => $meta['title']];
        }

        return ['ok' => true, 'status' => 'updated', 'errors' => [], 'title' => $meta['title']];
    }

    /**
     * Validate document metadata fields shared by upload() and updateMetadata().
     *
     * @param array<string, mixed> $input
     * @return array{errors: array<string, string>, title: string, category_id: ?int, person_name: ?string, expiry_date: ?string, notes: ?string}
     */
    private static function validateMetadata(int $userId, array $input): array
    {
        $errors = [];

        $rawTitle = is_string($input['title'] ?? null) ? $input['title'] : '';
        $title = self::cleanSingleLine($rawTitle);
        if ($title === null) {
            $errors['title'] = 'Document name contains invalid characters.';
            $title = '';
        } elseif ($title === '') {
            $errors['title'] = 'Document name is required.';
        } elseif (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            $errors['title'] = 'Document name must be ' . self::TITLE_MAX_LENGTH . ' characters or fewer.';
        }

        $rawCategory = $input['category_id'] ?? '';
        $categoryId = null;
        if (is_string($rawCategory) && trim($rawCategory) !== '') {
            $parsedCat = filter_var($rawCategory, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedCat === false || Category::findForUser($parsedCat, $userId) === null) {
                $errors['category_id'] = 'Please select a valid category.';
            } else {
                $categoryId = $parsedCat;
            }
        } elseif (is_int($rawCategory) && $rawCategory > 0) {
            if (Category::findForUser($rawCategory, $userId) === null) {
                $errors['category_id'] = 'Please select a valid category.';
            } else {
                $categoryId = $rawCategory;
            }
        } elseif ($rawCategory !== '' && $rawCategory !== null) {
            $errors['category_id'] = 'Please select a valid category.';
        }

        $rawPerson = is_string($input['person_name'] ?? null) ? $input['person_name'] : '';
        $personName = self::cleanSingleLine($rawPerson);
        if ($personName === null) {
            $errors['person_name'] = 'Family member name contains invalid characters.';
            $personName = null;
        } elseif ($personName === '') {
            $personName = null;
        } elseif (mb_strlen($personName) > self::PERSON_MAX_LENGTH) {
            $errors['person_name'] = 'Family member name must be ' . self::PERSON_MAX_LENGTH . ' characters or fewer.';
        }

        $rawExpiry = is_string($input['expiry_date'] ?? null) ? trim($input['expiry_date']) : '';
        $expiryDate = null;
        if ($rawExpiry !== '') {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawExpiry);
            if ($dt === false || $dt->format('Y-m-d') !== $rawExpiry) {
                $errors['expiry_date'] = 'Please enter a valid expiry date.';
            } else {
                $expiryDate = $rawExpiry;
            }
        }

        $rawNotes = is_string($input['notes'] ?? null) ? trim($input['notes']) : '';
        $notes = null;
        if ($rawNotes !== '') {
            if (!mb_check_encoding($rawNotes, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $rawNotes) === 1) {
                $errors['notes'] = 'Notes contain invalid characters.';
            } elseif (mb_strlen($rawNotes) > self::NOTES_MAX_LENGTH) {
                $errors['notes'] = 'Notes must be ' . self::NOTES_MAX_LENGTH . ' characters or fewer.';
            } else {
                $notes = $rawNotes;
            }
        }

        return [
            'errors'      => $errors,
            'title'       => $title,
            'category_id' => $categoryId,
            'person_name' => $personName,
            'expiry_date' => $expiryDate,
            'notes'       => $notes,
        ];
    }

    /**
     * MIME types safe to stream directly with Content-Disposition: inline.
     *
     * @return array<int, string>
     */
    public static function inlinePreviewMimes(): array
    {
        return ['application/pdf', 'image/jpeg', 'image/png'];
    }

    public static function isInlinePreviewable(string $mime): bool
    {
        return in_array(strtolower($mime), self::inlinePreviewMimes(), true);
    }

    /**
     * Verify ownership, locate physical file (or materialize DB BLOB to a transient temp file),
     * and verify actual file MIME consistency before serving an in-browser preview.
     *
     * @return array{ok: bool, status: string, document: ?array<string, mixed>, full_path: ?string, mime: string, is_temp: bool}
     */
    public static function preparePreview(int $userId, int $documentId): array
    {
        $doc = self::findForUser($documentId, $userId);
        if ($doc === null) {
            return ['ok' => false, 'status' => 'not_found', 'document' => null, 'full_path' => null, 'mime' => '', 'is_temp' => false];
        }

        $isTemp = false;
        $fullPath = null;

        if (self::useDatabaseStorage()) {
            $bytes = self::fetchFileData($userId, $documentId);
            if ($bytes === null) {
                return ['ok' => false, 'status' => 'missing_file', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
            }
            $tmpFile = tempnam(sys_get_temp_dir(), 'dv_blob_');
            if ($tmpFile === false || @file_put_contents($tmpFile, $bytes) === false) {
                if (is_string($tmpFile) && is_file($tmpFile)) {
                    @unlink($tmpFile);
                }
                error_log('DocVault failed to write temp preview file for document #' . $documentId);
                return ['ok' => false, 'status' => 'missing_file', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
            }
            $fullPath = $tmpFile;
            $isTemp = true;
        } else {
            $fullPath = self::resolveSafeFilePath((string) $doc['file_path']);
            if ($fullPath === null) {
                error_log('DocVault missing or unsafe file path for preview of document #' . $documentId);
                return ['ok' => false, 'status' => 'missing_file', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
            }
        }

        $cleanupTemp = static function () use ($isTemp, $fullPath): void {
            if ($isTemp && $fullPath !== null && is_file($fullPath)) {
                @unlink($fullPath);
            }
        };

        $storedMime = strtolower((string) $doc['file_type']);
        $allowedMimes = array_values(array_unique(self::allowedTypes()));
        if (!in_array($storedMime, $allowedMimes, true)) {
            $cleanupTemp();
            return ['ok' => false, 'status' => 'unsupported', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $actualMime = $finfo->file($fullPath);
        if (!is_string($actualMime) || $actualMime === '') {
            $cleanupTemp();
            return ['ok' => false, 'status' => 'mime_mismatch', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
        }

        if ($storedMime === self::DOCX_MIME) {
            $docxCandidates = [self::DOCX_MIME, 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
            if (!in_array($actualMime, $docxCandidates, true) || !self::isValidDocxArchive($fullPath)) {
                $cleanupTemp();
                return ['ok' => false, 'status' => 'mime_mismatch', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
            }
            return ['ok' => true, 'status' => 'ok', 'document' => $doc, 'full_path' => $fullPath, 'mime' => self::DOCX_MIME, 'is_temp' => $isTemp];
        }

        if (strtolower($actualMime) !== $storedMime) {
            $cleanupTemp();
            return ['ok' => false, 'status' => 'mime_mismatch', 'document' => $doc, 'full_path' => null, 'mime' => '', 'is_temp' => false];
        }

        return ['ok' => true, 'status' => 'ok', 'document' => $doc, 'full_path' => $fullPath, 'mime' => $storedMime, 'is_temp' => $isTemp];
    }

    /**
     * Safely extract plain-text paragraphs from a verified DOCX archive using built-in
     * ZipArchive + DOMDocument (no external dependencies, no network/XXE loading).
     *
     * @return array<int, string>|null
     */
    public static function extractDocxParagraphs(string $fullPath, int $maxXmlBytes = 2097152): ?array
    {
        if (!class_exists('DOMDocument')) {
            return null;
        }

        $xml = self::readDocxXml($fullPath, $maxXmlBytes);
        if (!is_string($xml) || trim($xml) === '') {
            return null;
        }

        $dom = new DOMDocument();
        $loaded = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $pNodes = $xpath->query('//w:body//w:p');
        if ($pNodes === false) {
            return null;
        }

        $paragraphs = [];
        foreach ($pNodes as $pNode) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $pNode->textContent) ?? '');
            if ($text !== '') {
                $paragraphs[] = $text;
            }
        }

        return $paragraphs;
    }

    /**
     * Verify ownership, locate the physical file (or load DB BLOB), and log the download event.
     *
     * @return array{ok: bool, status: string, document: ?array<string, mixed>, full_path: ?string, file_data: ?string}
     */
    public static function prepareDownload(int $userId, int $documentId): array
    {
        $doc = self::findForUser($documentId, $userId);
        if ($doc === null) {
            return ['ok' => false, 'status' => 'not_found', 'document' => null, 'full_path' => null, 'file_data' => null];
        }

        if (self::useDatabaseStorage()) {
            $bytes = self::fetchFileData($userId, $documentId);
            if ($bytes === null) {
                return ['ok' => false, 'status' => 'missing_file', 'document' => $doc, 'full_path' => null, 'file_data' => null];
            }

            self::recordActivity(Database::connection(), $userId, $documentId, 'download', (string) $doc['title']);

            return ['ok' => true, 'status' => 'ok', 'document' => $doc, 'full_path' => null, 'file_data' => $bytes];
        }

        $fullPath = self::resolveSafeFilePath((string) $doc['file_path']);
        if ($fullPath === null) {
            error_log('DocVault missing or unsafe file path for document #' . $documentId);
            return ['ok' => false, 'status' => 'missing_file', 'document' => $doc, 'full_path' => null, 'file_data' => null];
        }

        self::recordActivity(Database::connection(), $userId, $documentId, 'download', (string) $doc['title']);

        return ['ok' => true, 'status' => 'ok', 'document' => $doc, 'full_path' => $fullPath, 'file_data' => null];
    }

    /**
     * Safely delete a user-owned document and its physical file.
     * Logs a delete activity entry (with title snapshot) and preserves existing
     * activity logs (documents FK uses ON DELETE SET NULL).
     *
     * @return array{ok: bool, status: string, error: ?string, title: string}
     */
    public static function delete(int $userId, int $documentId): array
    {
        $pdo = Database::connection();

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT id, title, file_path FROM documents WHERE id = :id AND user_id = :user_id FOR UPDATE'
            );
            $stmt->bindValue(':id', $documentId, PDO::PARAM_INT);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();

            if ($row === false) {
                $pdo->commit();
                return ['ok' => false, 'status' => 'not_found', 'error' => 'That document could not be found.', 'title' => ''];
            }

            $title = (string) $row['title'];
            $relativePath = (string) $row['file_path'];
            $useDbStorage = self::useDatabaseStorage();
            $fullPath = $useDbStorage ? null : self::resolveSafeFilePath($relativePath);

            // Delete DB row first inside the transaction (cascades notifications, sets activity.document_id = NULL, removes file_data BLOB)
            $delStmt = $pdo->prepare('DELETE FROM documents WHERE id = :id AND user_id = :user_id');
            $delStmt->bindValue(':id', $documentId, PDO::PARAM_INT);
            $delStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $delStmt->execute();

            // Record delete activity with title snapshot (document_id is NULL since document is deleted)
            self::recordActivity($pdo, $userId, null, 'delete', $title);

            // Remove physical file in local mode before committing so an unlink failure rolls back the DB change
            if (!$useDbStorage && $fullPath !== null && is_file($fullPath)) {
                if (!@unlink($fullPath)) {
                    $pdo->rollBack();
                    error_log('DocVault failed to delete physical file for document #' . $documentId);
                    return [
                        'ok'     => false,
                        'status' => 'delete_failed',
                        'error'  => 'Could not remove the stored file. Please try again.',
                        'title'  => $title,
                    ];
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('DocVault document delete failed: ' . $e->getMessage());
            return [
                'ok'     => false,
                'status' => 'delete_failed',
                'error'  => 'Could not delete the document. Please try again.',
                'title'  => '',
            ];
        }

        return ['ok' => true, 'status' => 'deleted', 'error' => null, 'title' => $title];
    }

    public static function recordActivity(PDO $pdo, int $userId, ?int $documentId, string $action, ?string $details = null): void
    {
        $snapshot = $details !== null ? mb_substr(trim($details), 0, 255) : null;
        if ($snapshot === '') {
            $snapshot = null;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO document_activity (user_id, document_id, action, details)
             VALUES (:user_id, :document_id, :action, :details)'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        if ($documentId === null) {
            $stmt->bindValue(':document_id', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':document_id', $documentId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':action', mb_substr($action, 0, 50));
        $stmt->bindValue(':details', $snapshot, $snapshot === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
    }

    /** Format byte counts into a compact human-readable size. */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $unitIndex = 0;
        while ($value >= 1024 && $unitIndex < count($units) - 1) {
            $value /= 1024;
            $unitIndex++;
        }
        return number_format($value, $value >= 10 ? 0 : 1) . ' ' . $units[$unitIndex];
    }

    /** Short uppercase label for display in tables. */
    public static function fileTypeLabel(string $mime, string $originalFilename = ''): string
    {
        return match (strtolower($mime)) {
            'application/pdf' => 'PDF',
            'image/jpeg'      => 'JPG',
            'image/png'       => 'PNG',
            self::DOCX_MIME   => 'DOCX',
            default           => strtoupper(pathinfo($originalFilename, PATHINFO_EXTENSION) ?: 'FILE'),
        };
    }

    /** Sanitize a filename for safe use in Content-Disposition headers. */
    public static function safeDownloadFilename(string $originalFilename, string $storedFilename): string
    {
        $name = basename(str_replace('\\', '/', $originalFilename));
        $name = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/', '', $name);
        $name = trim((string) $name);
        if ($name === '' || $name === '.' || $name === '..') {
            return basename($storedFilename);
        }
        return mb_substr($name, 0, 200);
    }

    /**
     * Validate an uploaded file from $_FILES on the server side.
     *
     * @param array<string, mixed>|null $file
     * @return array{ok: bool, error: ?string, tmp_name: string, original_filename: string, extension: string, mime: string, size: int}
     */
    private static function validateUploadedFile(?array $file): array
    {
        $fail = static fn(string $error): array => [
            'ok'                => false,
            'error'             => $error,
            'tmp_name'          => '',
            'original_filename' => '',
            'extension'         => '',
            'mime'              => '',
            'size'              => 0,
        ];

        if ($file === null || !isset($file['error']) || is_array($file['error'])) {
            return $fail('Please choose a file to upload.');
        }

        $maxBytes = self::maxUploadBytes();
        $maxLabel = self::formatBytes($maxBytes);

        $errorCode = (int) $file['error'];
        if ($errorCode !== UPLOAD_ERR_OK) {
            return match ($errorCode) {
                UPLOAD_ERR_NO_FILE    => $fail('Please choose a file to upload.'),
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE  => $fail('File is too large. Maximum allowed size is ' . $maxLabel . '.'),
                UPLOAD_ERR_PARTIAL    => $fail('The file was only partially uploaded. Please try again.'),
                default               => $fail('File upload failed. Please try again.'),
            };
        }

        $tmpName = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if ($tmpName === '' || !is_uploaded_file($tmpName) || !is_file($tmpName)) {
            return $fail('Invalid file upload. Please try again.');
        }

        $actualSize = @filesize($tmpName);
        if ($actualSize === false || $actualSize <= 0) {
            return $fail('The selected file is empty. Please upload a valid document.');
        }
        if ($actualSize > $maxBytes) {
            return $fail('File is too large. Maximum allowed size is ' . $maxLabel . '.');
        }

        $rawName = is_string($file['name'] ?? null) ? $file['name'] : '';
        if (!mb_check_encoding($rawName, 'UTF-8')) {
            return $fail('The filename contains invalid characters.');
        }
        $safeOriginal = basename(str_replace('\\', '/', $rawName));
        $safeOriginal = preg_replace('/[\x00-\x1F\x7F]+/', '', $safeOriginal);
        $safeOriginal = trim((string) $safeOriginal);
        if ($safeOriginal === '') {
            return $fail('The selected file must have a valid filename.');
        }
        $safeOriginal = mb_substr($safeOriginal, 0, 255);

        $ext = strtolower(pathinfo($safeOriginal, PATHINFO_EXTENSION));
        $allowed = self::allowedTypes();
        if ($ext === '' || !isset($allowed[$ext])) {
            return $fail('Unsupported file type. Allowed formats: PDF, JPG, JPEG, PNG, and DOCX.');
        }

        // Detect actual MIME type from file contents (never trust $_FILES['type'])
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tmpName);
        if (!is_string($detectedMime) || $detectedMime === '') {
            return $fail('Could not verify the file type.');
        }

        $expectedMime = $allowed[$ext];
        $verifiedMime = self::verifyMimeForExtension($ext, $detectedMime, $expectedMime, $tmpName);
        if ($verifiedMime === null) {
            return $fail('The file contents do not match its .' . $ext . ' extension.');
        }

        return [
            'ok'                => true,
            'error'             => null,
            'tmp_name'          => $tmpName,
            'original_filename' => $safeOriginal,
            'extension'         => $ext,
            'mime'              => $verifiedMime,
            'size'              => (int) $actualSize,
        ];
    }

    /**
     * Confirm that the detected MIME type and file structure match the claimed extension.
     */
    private static function verifyMimeForExtension(
        string $ext,
        string $detectedMime,
        string $expectedMime,
        string $tmpName
    ): ?string {
        if ($ext === 'docx') {
            $docxCandidates = [self::DOCX_MIME, 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
            if (!in_array($detectedMime, $docxCandidates, true)) {
                return null;
            }
            if (!self::isValidDocxArchive($tmpName)) {
                return null;
            }
            return self::DOCX_MIME;
        }

        if ($detectedMime !== $expectedMime) {
            return null;
        }

        if ($ext === 'jpg' || $ext === 'jpeg') {
            $img = @getimagesize($tmpName);
            if ($img === false || ($img[2] ?? 0) !== IMAGETYPE_JPEG) {
                return null;
            }
        } elseif ($ext === 'png') {
            $img = @getimagesize($tmpName);
            if ($img === false || ($img[2] ?? 0) !== IMAGETYPE_PNG) {
                return null;
            }
        } elseif ($ext === 'pdf') {
            $fh = @fopen($tmpName, 'rb');
            if ($fh === false) {
                return null;
            }
            $header = fread($fh, 5);
            fclose($fh);
            if ($header !== '%PDF-') {
                return null;
            }
        }

        return $expectedMime;
    }

    /**
     * Verify a DOCX archive contains the required OOXML entries so arbitrary ZIPs are rejected.
     * Uses ZipArchive when available and falls back to reading the ZIP Central Directory directly.
     */
    private static function isValidDocxArchive(string $path): bool
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return false;
            }
            $hasTypes = $zip->locateName('[Content_Types].xml') !== false;
            $hasDocument = $zip->locateName('word/document.xml') !== false;
            $zip->close();

            return $hasTypes && $hasDocument;
        }

        $entries = self::parseZipCentralDirectory($path);
        return isset($entries['[Content_Types].xml'], $entries['word/document.xml']);
    }

    /**
     * Read word/document.xml from a verified DOCX archive, supporting both ZipArchive and pure-PHP zlib fallback.
     */
    private static function readDocxXml(string $fullPath, int $maxXmlBytes): ?string
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($fullPath) !== true) {
                return null;
            }
            $stat = $zip->statName('word/document.xml');
            if ($stat === false || (int) ($stat['size'] ?? 0) > $maxXmlBytes) {
                $zip->close();
                return null;
            }
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            return is_string($xml) ? $xml : null;
        }

        $entries = self::parseZipCentralDirectory($fullPath);
        $entry = $entries['word/document.xml'] ?? null;
        if ($entry === null || $entry['uncompressed_size'] > $maxXmlBytes) {
            return null;
        }

        $data = @file_get_contents($fullPath);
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
     * Parse ZIP Central Directory headers safely in pure PHP (used when ext-zip is not enabled).
     *
     * @return array<string, array{method: int, compressed_size: int, uncompressed_size: int, local_offset: int}>
     */
    private static function parseZipCentralDirectory(string $path): array
    {
        $size = @filesize($path);
        if ($size === false || $size < 22 || $size > self::maxUploadBytes()) {
            return [];
        }

        $data = @file_get_contents($path);
        if (!is_string($data) || strlen($data) < 22 || substr($data, 0, 4) !== "PK\x03\x04") {
            return [];
        }

        $len = strlen($data);
        $searchStart = max(0, $len - 65557);
        $eocdPos = strrpos($data, "PK\x05\x06", $searchStart);
        if ($eocdPos === false || $eocdPos + 22 > $len) {
            return [];
        }

        $eocd = unpack('ventries/VcdSize/VcdOffset', substr($data, $eocdPos + 10, 10));
        if ($eocd === false) {
            return [];
        }

        $cdOffset = (int) $eocd['cdOffset'];
        $cdSize = (int) $eocd['cdSize'];
        $entryCount = (int) $eocd['entries'];
        if ($cdOffset < 0 || $cdSize < 0 || $cdOffset + $cdSize > $eocdPos) {
            return [];
        }

        $entries = [];
        $pos = $cdOffset;
        for ($i = 0; $i < $entryCount && $pos + 46 <= $cdOffset + $cdSize; $i++) {
            if (substr($data, $pos, 4) !== "PK\x01\x02") {
                return [];
            }
            $hdr = unpack(
                'vmethod/x8/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/x8/VlocalOffset',
                substr($data, $pos + 10, 36)
            );
            if ($hdr === false) {
                return [];
            }
            $nameLen = (int) $hdr['nameLen'];
            $extraLen = (int) $hdr['extraLen'];
            $commentLen = (int) $hdr['commentLen'];
            if ($pos + 46 + $nameLen + $extraLen + $commentLen > $cdOffset + $cdSize) {
                return [];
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

    private static function cleanSingleLine(string $raw): ?string
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $cleaned = preg_replace('/[\s\p{Z}]+/u', ' ', $raw);
        $cleaned = trim((string) $cleaned);
        if (preg_match('/\p{Cc}/u', $cleaned) === 1) {
            return null;
        }
        return $cleaned;
    }
}
