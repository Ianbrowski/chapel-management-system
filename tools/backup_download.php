<?php
declare(strict_types=1);

try {
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../app/services/BackupService.php';
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Backup module unavailable: ' . $e->getMessage();
    exit();
}

require_once __DIR__ . '/../app/controllers/BaseController.php';
$_authCtx = BaseController::enforceActiveSession($conn, ['Admin']);
$role = $_authCtx['role'];

$file = (string)($_GET['file'] ?? '');
if ($file === '' || !BackupService::isValidBackupFileName($file)) {
    http_response_code(400);
    echo 'Invalid backup file.';
    exit();
}

$path = BASE_PATH . '/backups/' . $file;
if (!is_file($path)) {
    http_response_code(404);
    echo 'Backup file not found.';
    exit();
}

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . basename($file) . '"');
header('Content-Length: ' . filesize($path));
readfile($path);
exit();
