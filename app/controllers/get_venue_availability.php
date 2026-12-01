<?php
/**
 * AJAX Wrapper for Venue Availability
 * Part of the Cathedral Management System (MVC Refactor)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/Event.php';

$_authCtx = BaseController::enforceActiveSession($conn, [], true, true);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$venue          = trim($_GET['venue'] ?? '');
$datetime       = trim($_GET['datetime'] ?? '');
$eventType      = trim($_GET['event_type'] ?? 'Other');
$excludeId      = isset($_GET['exclude_id']) && (int)$_GET['exclude_id'] > 0 ? (int)$_GET['exclude_id'] : null;
$customDuration = isset($_GET['custom_duration']) && (int)$_GET['custom_duration'] > 0 ? (int)$_GET['custom_duration'] : null;
$locationType   = in_array($_GET['location_type'] ?? '', ['Church', 'Outside'], true) ? $_GET['location_type'] : 'Church';

$role = $_authCtx['role'];
$sessionChapelId = $_authCtx['chapel_id'];
$isGlobalAdmin = in_array($role, ['Admin', 'Cathedral Admin'], true);
$isStaffOrClergy = in_array($role, ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff', 'Priest', 'Pastor'], true);
$requestedVenueId = ($venue === '' || $venue === '0' || $venue === 'null') ? null : (int)$venue;

$eventM = new Event($conn);
if ($venue === '') {
    $response = $eventM->getVenueAvailability($datetime, $eventType, $excludeId, $customDuration, $locationType);
    foreach ($response as &$v) {
        $vId = isset($v['id']) && $v['id'] !== '' ? (int)$v['id'] : 0;
        $canViewDetails = $isGlobalAdmin || ($isStaffOrClergy && (($sessionChapelId === null || (int)$sessionChapelId === 0) ? $vId === 0 : (int)$sessionChapelId === $vId));
        if (!$canViewDetails && !empty($v['conflict_reason'])) {
            $locLabel = !empty($v['conflict_location']) ? $v['conflict_location'] : (!empty($v['name']) ? $v['name'] : 'selected venue');
            $v['conflict_reason'] = "Time slot reserved at {$locLabel}";
        }
    }
    unset($v);
} else {
    $response = $eventM->checkVenueConflict($requestedVenueId, $datetime, $eventType, $excludeId, $customDuration, $locationType);
    $vId = $requestedVenueId ?? 0;
    $canViewDetails = $isGlobalAdmin || ($isStaffOrClergy && (($sessionChapelId === null || (int)$sessionChapelId === 0) ? $vId === 0 : (int)$sessionChapelId === $vId));
    if (!$canViewDetails && !empty($response['conflict'])) {
        $locLabel = !empty($response['conflict_location']) ? $response['conflict_location'] : ($vId === 0 ? 'Main Cathedral' : 'selected venue');
        $response['conflict'] = "Time slot reserved at {$locLabel}";
    }
}

header('Content-Type: application/json');
echo json_encode($response);
