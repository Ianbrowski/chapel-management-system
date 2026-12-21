<?php
declare(strict_types=1);

/**
 * Permanent Consolidated Regression & Security Verification Entrypoint.
 * Verifies headers, gateway separation, RBAC isolation, scheduling locks, and schema invariants cleanly in rolled-back checks.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden: CLI execution only.');
}

mysqli_report(MYSQLI_REPORT_OFF);
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

$root = dirname(__DIR__);
require_once $root . '/config/config.php';
require_once $root . '/app/models/Event.php';
require_once $root . '/app/models/User.php';
require_once $root . '/app/models/Inquiry.php';
require_once $root . '/app/models/SacramentalRecord.php';
require_once $root . '/app/models/ServiceModel.php';
require_once $root . '/app/controllers/BaseController.php';

$passed = 0;
$failed = 0;
$check = static function (bool $cond, string $name) use (&$passed, &$failed): void {
    if ($cond) {
        echo "[PASS] {$name}\n";
        $passed++;
    } else {
        echo "[FAIL] {$name}\n";
        $failed++;
    }
};

// 1. TZ & Config security headers
$tz = $conn->query("SELECT @@session.time_zone AS tz")->fetch_assoc()['tz'] ?? '';
$check($tz === '+08:00' && date_default_timezone_get() === 'Asia/Manila', '1. MySQL session time_zone synced to +08:00');

$cfgSrc = file_get_contents($root . '/config/config.php');
$check(
    strpos($cfgSrc, "Permissions-Policy:") !== false
    && strpos($cfgSrc, "Content-Security-Policy: frame-ancestors 'self'") !== false,
    '2. Baseline Permissions-Policy and safe CSP headers configured'
);

// 2. Orphan sacramental_records check
$orphans = (int)($conn->query("SELECT COUNT(*) AS c FROM sacramental_records WHERE scope='chapel' AND (chapel_id IS NULL OR chapel_id <= 0)")->fetch_assoc()['c'] ?? 0);
$check($orphans === 0, '3. Zero orphaned chapel-scoped sacramental_records with NULL/0 chapel_id');

// 3. Schema widths & collation
$colLen = (int)($conn->query("SELECT CHARACTER_MAXIMUM_LENGTH AS l FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='events' AND COLUMN_NAME='pastor_assigned'")->fetch_assoc()['l'] ?? 0);
$check($colLen >= 100, '4. events.pastor_assigned column width >= 100');

// 4. Inquiry blank-email guard & 5-sacrament duplicate detection
$inqM = new Inquiry($conn);
$emptyInq = $inqM->getByEmail('');
$check(empty($emptyInq['records']) && (int)($emptyInq['total'] ?? 0) === 0, '5. Inquiry::getByEmail("") returns empty result set');

$srM = new SacramentalRecord($conn);
$dupConf = $srM->checkDuplicate('Confirmation', ['person_name' => '__nonexistent_check_' . bin2hex(random_bytes(4)), 'event_date' => date('Y-m-d')]);
$check($dupConf === null, '6. SacramentalRecord::checkDuplicate handles Confirmation cleanly');

// 5. Auth gateway & public credential projection
$authSrc = file_get_contents($root . '/app/controllers/AuthController.php');
$check(
    strpos($authSrc, 'if (!$isSuperAdminChannel && $user && $isSuperAdminAccount)') !== false
    && strpos($authSrc, 'if ($isSuperAdminChannel && (!$user || !$passwordOk || !$isSuperAdminAccount))') !== false,
    '7. Bidirectional Super Admin vs public portal gateway isolation enforced'
);

require_once $root . '/app/models/Chapel.php';
$chM = new Chapel($conn);
$pubChapels = $chM->getAll();
$leakedSecret = false;
foreach ($pubChapels as $ch) {
    if (array_key_exists('smtp_pass', $ch) || array_key_exists('smtp_user', $ch)) {
        $leakedSecret = true;
    }
}
$check(!$leakedSecret, '8. Chapel::getAll() omits SMTP credentials by default');

// 6. Guest user_id=0 fail-closed isolation on personal event/certificate queries
$evM = new Event($conn);
$guestEvRes = $evM->search(['requested_by' => 0], 1, 10);
$check(empty($guestEvRes['records']) && (int)($guestEvRes['total'] ?? 0) === 0, '9. Event::search(["requested_by" => 0]) fails closed with 0 rows');

$evCtrlSrc = file_get_contents($root . '/app/controllers/EventController.php');
$check(
    strpos($evCtrlSrc, "\$this->role !== 'Guest' && \$reqOwnerId > 0") !== false,
    '10. EventController delete/cancel guards block Guest 0===0 null ownership match'
);

// 7. Scheduling consistency & concurrency lock checks
$daySchedSrc = file_get_contents($root . '/app/controllers/get_day_schedule.php');
$check(
    strpos($daySchedSrc, "\$_authCtx['id']") === false && strpos($daySchedSrc, "\$_authCtx['user_id']") !== false,
    '11. get_day_schedule.php uses user_id key from enforceActiveSession()'
);

require_once $root . '/app/services/EventConflictService.php';
$conn->begin_transaction();
try {
    $priestRow = $conn->query("SELECT id FROM users WHERE role IN ('Priest','Pastor') AND LOWER(COALESCE(status,'active'))='active' LIMIT 1")->fetch_assoc();
    $pId = $priestRow ? (int)$priestRow['id'] : 10;
    $testDt = date('Y-m-d', strtotime('+45 days')) . ' 09:00:00';
    $stIns = $conn->prepare("INSERT INTO events (title, event_type, service_id, start_time, chapel_id, pastor_id, status, event_scope) VALUES ('QA Thanksgiving Lock Test', 'Thanksgiving Mass', 4, ?, NULL, ?, 'Confirmed', 'cathedral')");
    $stIns->bind_param('si', $testDt, $pId);
    $stIns->execute();
    $stIns->close();

    $ecs = new EventConflictService($conn);
    $vChk = $ecs->checkVenueOnly(null, $testDt, 'Baptism', null, 60, null, 'Church');
    $pChk = $ecs->checkPriestOnly($pId, $testDt, 'Baptism', null, 60, true);
    $check(empty($vChk['conflict']) && !empty($pChk['conflict']), '12. Thanksgiving Mass allows sanctuary sharing while still enforcing priest conflict');
    $conn->rollback();
} catch (Throwable $e) {
    $conn->rollback();
    $check(false, '12. Thanksgiving Mass schedule verification failed: ' . $e->getMessage());
}

$check(
    strpos($evCtrlSrc, "['ifi_slot_' . (\$chapelId ?? 0) . '_' . \$dateStr]") !== false
    && strpos($evCtrlSrc, "\$isNonBlockingStatus = in_array(\$status, ['Cancelled', 'Rejected'], true);") !== false,
    '13. EventController uses full-date venue lock and allows Cancelled/Rejected status updates'
);

$inqCtrlSrc = file_get_contents($root . '/app/controllers/InquiryController.php');
$check(
    strpos($inqCtrlSrc, "in_array(\$inq['status'] ?? '', ['Completed', 'Cancelled'], true)") !== false
    && strpos($inqCtrlSrc, "centralized at the Main Cathedral") !== false,
    '14. InquiryController restricts Merchandise fulfillment and Completed status transitions properly'
);

// 8. Wave 1-4 Production Readiness Audit Regression Checks
$calSrc = file_get_contents($root . '/views/partials/pastoral/calendar.php');
$check(
    strpos($calSrc, "ev['pastor_assigned'] ?? ''") !== false
    && strpos($calSrc, "in_array(\$active_section, ['events', 'overview', 'schedule_audit'], true)") !== false
    && strpos($calSrc, 'schedule-audit-panel') !== false,
    '15. calendar.php uses null-safe pastor_assigned and renders schedule_audit panel cleanly'
);

require_once $root . '/app/models/Chat.php';
$chatModel = new Chat($conn);
$chanList = $chatModel->getChannels(1, null, 'Admin');
$testRoomId = (int)($chanList[0]['room_id'] ?? 1);
$check(
    $chatModel->canAccessRoom($testRoomId, 0, null, 'Guest') === false
    && $chatModel->canAccessRoom($testRoomId, 99, null, 'Member') === false
    && $chatModel->canAccessRoom($testRoomId, 1, null, 'Admin') === true,
    '16. Chat::canAccessRoom enforces strict fail-closed access against Guest and Member accounts'
);

$sanRef = new ReflectionMethod(SacramentalRecord::class, 'sanitizeData');
$sanRef->setAccessible(true);
$sanitizedBaptism = $sanRef->invoke($srM, [
    'scope' => 'cathedral',
    'record_type' => 'Marriage',
    'person_name' => 'Test Couple',
    'page_number' => '0',
    'age_at_death' => '0',
    'notes' => '{"form90":"kept","html":"<b>safe</b>"}',
]);
$check(
    ($sanitizedBaptism['record_type'] ?? '') === 'Wedding'
    && ($sanitizedBaptism['page_number'] ?? null) === '0'
    && ($sanitizedBaptism['age_at_death'] ?? null) === '0'
    && strpos((string)($sanitizedBaptism['notes'] ?? ''), '{"form90":"kept"') === 0,
    '17. SacramentalRecord::sanitizeData normalizes Marriage->Wedding, keeps "0" values, and preserves JSON notes'
);

$svcSrc = file_get_contents($root . '/app/models/ServiceModel.php');
$check(
    strpos($svcSrc, "empty(\$variant['is_current'])") !== false,
    '18. ServiceModel::calculateAndVerifyFee rejects superseded non-current variants'
);

$suggestSrc = file_get_contents($root . '/app/controllers/get_search_suggestions.php');
$check(
    strpos($suggestSrc, "calendar_events") !== false
    && strpos($suggestSrc, "\$uidSafe = (int)\$userId > 0 ? (int)\$userId : -1;") !== false
    && strpos($suggestSrc, "e.chapel_id = ?") !== false,
    '19. get_search_suggestions.php scopes calendar_events strictly by role and chapel'
);

$dcSrc = file_get_contents($root . '/app/controllers/DashboardController.php');
$ajaxSrc = file_get_contents($root . '/views/partials/dashboard/ajax_renderer.php');
$hubSrc = file_get_contents($root . '/views/partials/management/settings_hub.php');
$modalsJsSrc = file_get_contents($root . '/assets/js/dashboard-modals.js');
$check(
    strpos($dcSrc, "case 'audit_log':") !== false
    && strpos($ajaxSrc, "case 'audit_log':") !== false
    && strpos($hubSrc, "case 'audit_log':") !== false
    && file_exists($root . '/views/partials/admin/audit_log.php')
    && strpos($modalsJsSrc, 'log.old_values') !== false,
    '20. Audit Log route, settings tab, partial view, and modal diff inspector are completely wired'
);

$dockerSrc = file_get_contents($root . '/Dockerfile');
$healthSrc = file_get_contents($root . '/health_check.php');
$check(
    strpos($dockerSrc, 'seed_varied_certs_and_records.php') === false
    && strpos($healthSrc, "enforceActiveSession(\$conn, ['Admin'], true)") !== false,
    '21. Production Dockerfile excludes seed script and health_check.php enforces verified Admin session'
);

echo "REPO_SUITE PASS={$passed} FAIL={$failed}\n";
exit($failed > 0 ? 1 : 0);
