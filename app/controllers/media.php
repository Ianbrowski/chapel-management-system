<?php
/**
 * Persistent Media Delivery Endpoint
 * Serves runtime uploads from database backup when absent from ephemeral local storage,
 * and rehydrates local storage cache for subsequent static delivery.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../helpers/MediaStorage.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$rawPath = (string)($_GET['path'] ?? '');
$norm = MediaStorage::normalizePath($rawPath);
if ($norm === '') {
    http_response_code(400);
    header('X-Content-Type-Options: nosniff');
    exit();
}

$mime = MediaStorage::mimeForPath($norm);
$data = null;

$localAbs = MediaStorage::basePath() . '/storage/' . $norm;
if (is_file($localAbs) && is_readable($localAbs) && filesize($localAbs) > 0) {
    $bytes = @file_get_contents($localAbs);
    if (is_string($bytes) && $bytes !== '') {
        $data = $bytes;
    }
}

if ($data === null) {
    $found = MediaStorage::getData($conn ?? null, $norm);
    if ($found === null) {
        http_response_code(404);
        header('X-Content-Type-Options: nosniff');
        exit();
    }
    $mime = $found['mime'];
    $data = $found['data'];
    MediaStorage::writeLocalCache($norm, $data);
}

$etag = '"' . sha1($norm . ':' . strlen($data)) . '"';
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Cache-Control: public, max-age=2592000');
header('ETag: ' . $etag);

if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit();
}

header('Content-Length: ' . strlen($data));
echo $data;
exit();
