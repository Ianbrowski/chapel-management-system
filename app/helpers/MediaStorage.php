<?php
/**
 * MediaStorage — Persistent DB-backed storage with local filesystem caching
 * for runtime uploads under storage/uploads/ and storage/merchandise/.
 *
 * Keeps runtime images intact across ephemeral container rebuilds/redeploys
 * (e.g. Render) while continuing to serve cached files directly via Apache.
 */
class MediaStorage
{
    public const CHUNK_SIZE = 524288; // 512 KB per row (safe under max_allowed_packet = 1M)

    private const ALLOWED_EXT_MIMES = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'jfif' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];

    /** @var array<int, bool> */
    private static array $ensuredConnIds = [];

    public static function basePath(): string
    {
        if (defined('BASE_PATH')) {
            return rtrim((string)BASE_PATH, '/\\');
        }
        return rtrim((string)realpath(__DIR__ . '/../..'), '/\\');
    }

    /**
     * Normalize a relative storage path to "uploads/..." or "merchandise/...".
     * Returns empty string if unsafe, malformed, or unsupported extension.
     */
    public static function normalizePath(?string $path): string
    {
        if ($path === null) {
            return '';
        }
        $clean = str_replace('\\', '/', trim($path));
        if ($clean === '' || strpos($clean, "\0") !== false) {
            return '';
        }
        while (str_starts_with($clean, './')) {
            $clean = substr($clean, 2);
        }
        $clean = ltrim($clean, '/');
        if (str_starts_with($clean, 'storage/')) {
            $clean = substr($clean, strlen('storage/'));
        }
        if ($clean === '' || preg_match('#[^a-zA-Z0-9_.\-/]#', $clean)) {
            return '';
        }

        $segments = explode('/', $clean);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return '';
            }
        }
        if (count($segments) < 2 || !in_array($segments[0], ['uploads', 'merchandise'], true)) {
            return '';
        }

        $ext = strtolower((string)pathinfo($clean, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_EXT_MIMES[$ext])) {
            return '';
        }

        return $clean;
    }

    public static function mimeForPath(string $normalizedPath, string $fallback = ''): string
    {
        $ext = strtolower((string)pathinfo($normalizedPath, PATHINFO_EXTENSION));
        if (isset(self::ALLOWED_EXT_MIMES[$ext])) {
            return self::ALLOWED_EXT_MIMES[$ext];
        }
        return $fallback !== '' ? $fallback : 'application/octet-stream';
    }

    public static function ensureTable(?mysqli $conn): bool
    {
        if (!$conn instanceof mysqli) {
            return false;
        }
        $cid = spl_object_id($conn);
        if (!empty(self::$ensuredConnIds[$cid])) {
            return true;
        }

        $sql = "CREATE TABLE IF NOT EXISTS uploaded_files (
            storage_path VARCHAR(255) NOT NULL,
            chunk_index INT UNSIGNED NOT NULL DEFAULT 0,
            mime_type VARCHAR(100) NOT NULL,
            file_size INT UNSIGNED NOT NULL DEFAULT 0,
            chunk_data MEDIUMBLOB NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (storage_path, chunk_index)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        if (@$conn->query($sql)) {
            self::$ensuredConnIds[$cid] = true;
            return true;
        }
        return false;
    }

    /**
     * Persist an uploaded local file into uploaded_files (chunked safely).
     */
    public static function storeFile(?mysqli $conn, string $relativeOrStoragePath, string $localFilePath, string $mimeType = ''): bool
    {
        if (!$conn instanceof mysqli) {
            return false;
        }
        $norm = self::normalizePath($relativeOrStoragePath);
        if ($norm === '' || !is_file($localFilePath) || !is_readable($localFilePath)) {
            return false;
        }

        $bytes = @file_get_contents($localFilePath);
        if (!is_string($bytes) || $bytes === '') {
            return false;
        }
        $totalSize = strlen($bytes);

        if ($mimeType === '' && class_exists('finfo')) {
            $detected = (new finfo(FILEINFO_MIME_TYPE))->file($localFilePath);
            if (is_string($detected) && str_starts_with($detected, 'image/')) {
                $mimeType = $detected;
            }
        }
        if ($mimeType === '') {
            $mimeType = self::mimeForPath($norm);
        }

        if (!self::ensureTable($conn)) {
            return false;
        }

        $chunks = str_split($bytes, self::CHUNK_SIZE);
        $startedTx = @$conn->begin_transaction();

        try {
            $delStmt = $conn->prepare("DELETE FROM uploaded_files WHERE storage_path = ?");
            if (!$delStmt) {
                throw new RuntimeException('Prepare delete failed: ' . $conn->error);
            }
            $delStmt->bind_param('s', $norm);
            if (!$delStmt->execute()) {
                $delStmt->close();
                throw new RuntimeException('Delete old chunks failed: ' . $conn->error);
            }
            $delStmt->close();

            $insStmt = $conn->prepare(
                "INSERT INTO uploaded_files (storage_path, chunk_index, mime_type, file_size, chunk_data) VALUES (?, ?, ?, ?, ?)"
            );
            if (!$insStmt) {
                throw new RuntimeException('Prepare insert failed: ' . $conn->error);
            }

            foreach ($chunks as $idx => $chunkData) {
                $chunkIndex = (int)$idx;
                $blobNull = null;
                $insStmt->bind_param('sisib', $norm, $chunkIndex, $mimeType, $totalSize, $blobNull);
                $insStmt->send_long_data(4, $chunkData);
                if (!$insStmt->execute()) {
                    $err = $insStmt->error ?: $conn->error;
                    $insStmt->close();
                    throw new RuntimeException('Insert chunk failed: ' . $err);
                }
            }
            $insStmt->close();

            if ($startedTx) {
                $conn->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($startedTx) {
                @$conn->rollback();
            }
            error_log('MediaStorage::storeFile failed for ' . $norm . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Load file MIME + raw bytes from DB. Returns null if missing.
     * @return array{mime: string, data: string}|null
     */
    public static function getData(?mysqli $conn, ?string $relativeOrStoragePath): ?array
    {
        if (!$conn instanceof mysqli) {
            return null;
        }
        $norm = self::normalizePath($relativeOrStoragePath);
        if ($norm === '') {
            return null;
        }

        $stmt = @$conn->prepare("SELECT mime_type, chunk_data FROM uploaded_files WHERE storage_path = ? ORDER BY chunk_index ASC");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $norm);
        if (!$stmt->execute()) {
            $stmt->close();
            return null;
        }

        $res = $stmt->get_result();
        if (!$res || $res->num_rows === 0) {
            $stmt->close();
            return null;
        }

        $mime = '';
        $buf = '';
        while ($row = $res->fetch_assoc()) {
            if ($mime === '' && !empty($row['mime_type'])) {
                $mime = (string)$row['mime_type'];
            }
            $buf .= (string)($row['chunk_data'] ?? '');
        }
        $res->free();
        $stmt->close();

        if ($buf === '') {
            return null;
        }

        return [
            'mime' => self::mimeForPath($norm, $mime),
            'data' => $buf,
        ];
    }

    /**
     * Write assembled bytes to local storage cache atomically.
     */
    public static function writeLocalCache(string $normalizedPath, string $bytes): bool
    {
        $norm = self::normalizePath($normalizedPath);
        if ($norm === '' || $bytes === '') {
            return false;
        }
        $absPath = self::basePath() . '/storage/' . $norm;
        $dir = dirname($absPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        try {
            $tmpSuffix = bin2hex(random_bytes(6));
        } catch (Throwable $e) {
            $tmpSuffix = (string)mt_rand(100000, 999999);
        }
        $tmpPath = $dir . '/.' . basename($absPath) . '.tmp.' . getmypid() . '.' . $tmpSuffix;

        if (@file_put_contents($tmpPath, $bytes, LOCK_EX) === false) {
            @unlink($tmpPath);
            return false;
        }
        if (!@rename($tmpPath, $absPath)) {
            if (!@copy($tmpPath, $absPath)) {
                @unlink($tmpPath);
                return false;
            }
            @unlink($tmpPath);
        }
        return is_file($absPath) && filesize($absPath) > 0;
    }

    /**
     * Ensure file exists on local storage disk, restoring from DB if missing.
     * Safe drop-in replacement for file_exists(BASE_PATH . '/storage/' . $path).
     */
    public static function ensureLocal(?mysqli $conn, ?string $relativeOrStoragePath): bool
    {
        $norm = self::normalizePath($relativeOrStoragePath);
        if ($norm === '') {
            return false;
        }
        $absPath = self::basePath() . '/storage/' . $norm;
        if (is_file($absPath) && filesize($absPath) > 0) {
            return true;
        }

        $found = self::getData($conn, $norm);
        if ($found === null) {
            return false;
        }
        return self::writeLocalCache($norm, $found['data']);
    }

    /**
     * Backfill any existing files in storage/uploads and storage/merchandise into DB.
     * @return array{stored: int, skipped: int, failed: int}
     */
    public static function syncLocalUploads(mysqli $conn, bool $onlyMissing = true): array
    {
        $counts = ['stored' => 0, 'skipped' => 0, 'failed' => 0];
        if (!self::ensureTable($conn)) {
            return $counts;
        }

        $existing = [];
        if ($onlyMissing) {
            $res = @$conn->query("SELECT DISTINCT storage_path FROM uploaded_files");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $existing[(string)$row['storage_path']] = true;
                }
                $res->free();
            }
        }

        $storageRoot = self::basePath() . '/storage';
        foreach (['uploads', 'merchandise'] as $sub) {
            $subDir = $storageRoot . '/' . $sub;
            if (!is_dir($subDir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($subDir, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                $abs = str_replace('\\', '/', $fileInfo->getPathname());
                $prefix = str_replace('\\', '/', $storageRoot) . '/';
                if (!str_starts_with($abs, $prefix)) {
                    continue;
                }
                $rel = substr($abs, strlen($prefix));
                $norm = self::normalizePath($rel);
                if ($norm === '') {
                    continue;
                }
                if ($onlyMissing && isset($existing[$norm])) {
                    $counts['skipped']++;
                    continue;
                }
                if (self::storeFile($conn, $norm, $abs)) {
                    $counts['stored']++;
                    $existing[$norm] = true;
                } else {
                    $counts['failed']++;
                }
            }
        }

        return $counts;
    }
}
