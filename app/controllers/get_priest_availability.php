<?php
/**
 * AJAX Wrapper for Priest Availability
 * Part of the Cathedral Management System (MVC Refactor)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/Event.php';

$_authCtx = BaseController::enforceActiveSession($conn, [], true, true);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$event_type     = trim($_GET['event_type'] ?? '');
$datetime       = trim($_GET['datetime'] ?? '');
$chapelId       = isset($_GET['chapel_id']) ? $_GET['chapel_id'] : null;
$excludeId      = isset($_GET['exclude_id']) && (int)$_GET['exclude_id'] > 0 ? (int)$_GET['exclude_id'] : null;
$customDuration = isset($_GET['custom_duration']) && (int)$_GET['custom_duration'] > 0 ? (int)$_GET['custom_duration'] : null;

$role = $_authCtx['role'];
$sessionChapelId = $_authCtx['chapel_id'];
$isGlobalAdmin = in_array($role, ['Admin', 'Cathedral Admin'], true);
$isStaffOrClergy = in_array($role, ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff', 'Priest', 'Pastor'], true);
$requestedChapelId = ($chapelId === null || $chapelId === '' || $chapelId === '0' || $chapelId === 'null') ? null : (int)$chapelId;

// Allow all authenticated users to check priest availability for any chapel/Cathedral scope during event planning
$eventM   = new Event($conn);
$response = $eventM->getAvailablePriests($event_type, $datetime, $excludeId, $customDuration, $requestedChapelId);

$reqCidInt = $requestedChapelId ?? 0;
$canViewConflictTitle = $isGlobalAdmin || ($isStaffOrClergy && (($sessionChapelId === null || (int)$sessionChapelId === 0) ? $reqCidInt === 0 : (int)$sessionChapelId === $reqCidInt));
foreach ($response as &$p) {
    if (!$canViewConflictTitle && !empty($p['conflict_reason']) && ($p['conflict_status'] ?? '') !== 'Off-Duty') {
        $p['conflict_reason'] = !empty($p['conflict_masked']) ? $p['conflict_masked'] : 'Not available for this schedule';
    }
    unset($p['conflict_masked']);
}
unset($p);

header('Content-Type: application/json');
echo json_encode($response);
