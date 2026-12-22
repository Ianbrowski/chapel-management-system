<?php
/**
 * BaseController — Shared core logic for all features.
 * Enforces structured RBAC and chapel-based data isolation.
 */
class BaseController {
    protected $conn;
    protected $userId;
    protected $role;
    protected $chapelId;
    protected $permissions = [];
    protected $jsonSessionMode = false;
    
    public function getRole() { return $this->role; }
    public function getUserId() { return $this->userId; }
    public function getChapelId() { return $this->chapelId; }
    public function getPermissions() { return $this->permissions; }

    public function __construct($conn, $must_auth = true, $json_response = false) {
        if (session_status() === PHP_SESSION_NONE) session_start();
        $this->conn = $conn;
        $this->jsonSessionMode = (bool)$json_response;
        
        if ($must_auth) {
            $this->checkSession();
        }
    }

    protected function isAjaxRequest(): bool {
        return (isset($_GET['ajax']) && $_GET['ajax'] == '1')
            || (isset($_POST['ajax']) && $_POST['ajax'] == '1')
            || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);
    }

    protected static function respondSessionExpiredStatic(bool $jsonResponse = false): void {
        $isAjax = $jsonResponse
            || (isset($_GET['ajax']) && $_GET['ajax'] == '1')
            || (isset($_POST['ajax']) && $_POST['ajax'] == '1')
            || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);

        if ($isAjax) {
            http_response_code(401);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'success' => false,
                'session_expired' => true,
                'error' => 'Your session has expired for security. Please log in again.',
                'redirect' => 'index.php?error=session'
            ]);
            exit();
        }
        if (defined('BASE_URL') && BASE_URL !== '') {
            $target = rtrim((string)BASE_URL, '/') . '/index.php?error=session';
        } else {
            $phpSelf = $_SERVER['PHP_SELF'] ?? '';
            if (strpos($phpSelf, '/views/pages/') !== false) {
                $target = '../../index.php?error=session';
            } elseif (strpos($phpSelf, '/certificates/') !== false || strpos($phpSelf, '/tools/') !== false) {
                $target = '../index.php?error=session';
            } else {
                $target = 'index.php?error=session';
            }
        }
        header("Location: $target");
        exit();
    }

    protected function respondSessionExpired(): void {
        self::respondSessionExpiredStatic($this->isAjaxRequest());
    }

    /**
     * Shared live-session & RBAC verifier for both BaseController and standalone endpoints.
     * Validates session user_id, fingerprint binding, live DB account status/role/chapel,
     * optional role allowlist, and mandatory password change state.
     *
     * @return array{user_id: int, role: string, chapel_id: ?int}
     */
    public static function enforceActiveSession($conn = null, array $allowedRoles = [], bool $jsonResponse = false, bool $closeSession = false): array {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['user_id'])) {
            self::respondSessionExpiredStatic($jsonResponse);
        }

        if (isset($_SESSION['_fp'])) {
            require_once __DIR__ . '/AuthController.php';
            $currentFp = AuthController::makeFingerprint();
            if (!hash_equals($_SESSION['_fp'], $currentFp)) {
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_destroy();
                }
                self::respondSessionExpiredStatic($jsonResponse);
            }
        }

        $userId = (int)$_SESSION['user_id'];
        $role = (string)($_SESSION['role'] ?? 'Staff');
        $chapelId = isset($_SESSION['chapel_id']) && $_SESSION['chapel_id'] !== null && $_SESSION['chapel_id'] !== ''
            ? (int)$_SESSION['chapel_id']
            : null;

        if ($userId > 0 && $conn instanceof mysqli) {
            try {
                $stAuth = @$conn->prepare("SELECT role, chapel_id, status, must_change_password FROM users WHERE id = ? LIMIT 1");
                if ($stAuth) {
                    $stAuth->bind_param('i', $userId);
                    $stAuth->execute();
                    $uRow = $stAuth->get_result()->fetch_assoc();
                    $stAuth->close();
                    if ($uRow) {
                        $uStatus = strtolower(trim((string)($uRow['status'] ?? 'active')));
                        if ($uStatus !== 'active') {
                            $_SESSION = [];
                            if (session_status() === PHP_SESSION_ACTIVE) {
                                session_destroy();
                            }
                            self::respondSessionExpiredStatic($jsonResponse);
                        }
                        $role = (string)$uRow['role'];
                        $chapelId = $uRow['chapel_id'] !== null ? (int)$uRow['chapel_id'] : null;
                        $_SESSION['role'] = $role;
                        $_SESSION['chapel_id'] = $chapelId;
                        $_SESSION['must_change_password'] = !empty($uRow['must_change_password']) ? 1 : 0;
                    } elseif (PHP_SAPI !== 'cli') {
                        $_SESSION = [];
                        if (session_status() === PHP_SESSION_ACTIVE) {
                            session_destroy();
                        }
                        self::respondSessionExpiredStatic($jsonResponse);
                    }
                } elseif (PHP_SAPI !== 'cli') {
                    self::respondSessionExpiredStatic($jsonResponse);
                }
            } catch (Throwable $e) {
                if (PHP_SAPI !== 'cli') {
                    self::respondSessionExpiredStatic($jsonResponse);
                }
            }
        }

        if ($userId > 0 && !empty($_SESSION['must_change_password'])) {
            $phpSelf = $_SERVER['PHP_SELF'] ?? '';
            $isDashboardProfile = (strpos($phpSelf, 'dashboard.php') !== false);
            if (!$isDashboardProfile) {
                if ($jsonResponse) {
                    http_response_code(403);
                    if (!headers_sent()) {
                        header('Content-Type: application/json; charset=utf-8');
                    }
                    echo json_encode(['success' => false, 'error' => 'Password change required before continuing.']);
                    exit();
                }
                $prefix = (strpos($phpSelf, '/views/pages/') !== false) ? '../../' : ((strpos($phpSelf, '/certificates/') !== false || strpos($phpSelf, '/tools/') !== false) ? '../' : '');
                header('Location: ' . $prefix . 'dashboard.php?section=my_profile&notice=must_change_password');
                exit();
            }
        }

        if (!empty($allowedRoles) && !in_array($role, $allowedRoles, true)) {
            if ($jsonResponse) {
                http_response_code(403);
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode(['error' => 'Forbidden']);
                exit();
            }
            $phpSelf = $_SERVER['PHP_SELF'] ?? '';
            $prefix = (strpos($phpSelf, '/views/pages/') !== false) ? '../../' : ((strpos($phpSelf, '/certificates/') !== false || strpos($phpSelf, '/tools/') !== false) ? '../' : '');
            header('Location: ' . $prefix . 'dashboard.php?error=unauthorized');
            exit();
        }

        if ($closeSession && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return [
            'user_id' => $userId,
            'role' => $role,
            'chapel_id' => $chapelId,
        ];
    }

    protected function checkSession() {
        $verified = self::enforceActiveSession($this->conn, [], $this->jsonSessionMode);
        $this->userId = $_SESSION['user_id'];
        $this->role = $verified['role'];
        $this->chapelId = $verified['chapel_id'];
        $this->initPermissions();
    }

    public function generateCsrf() {
        if (!isset($_SESSION['csrf']) || empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public function validateCsrf($token = null) {
        $submitted = $token ?? ($_POST['csrf_token'] ?? ($_POST['csrf'] ?? ''));
        $actual    = $_SESSION['csrf'] ?? '';
        return (!empty($actual) && hash_equals($actual, $submitted));
    }

    protected function validateCsrfOrDie() {
        if (!$this->validateCsrf()) {
            $this->flash('error', 'Security session expired. Please refresh the page.');
            $this->redirect('dashboard.php');
        }
    }

    protected function enforceCsrf($redirectUrl = 'dashboard.php', $message = 'Security session expired. Please refresh.') {
        if (!$this->validateCsrf()) {
            $this->flash('error', $message);
            $this->redirect($redirectUrl);
        }
    }

    /**
     * Role-Based Access Control and Chapel-Based Isolation Check.
     * Centralized function to validate if a user can perform an action on a resource.
     */
    public function checkPermission($action, $resource, $recordChapelId = null, $createdBy = null) {
        // Super Admin (Admin) has global executive monitoring & audit capabilities across everything
        if ($this->role === 'Admin') {
            return true;
        }

        // Technical database backups are strictly reserved for Super Admin
        if ($resource === 'backups') {
            return false;
        }

        // User management is strictly reserved for Super Admin and Cathedral Admin
        if ($resource === 'users' && !in_array($this->role, ['Admin', 'Cathedral Admin'], true)) {
            return false;
        }

        // Cathedral Admin: Operational approver for Mother Cathedral
        if ($this->role === 'Cathedral Admin') {
            return true;
        }

        // Enforce Chapel Isolation: Users can ONLY access records from their own chapel
        if ($this->role === 'Chapel Admin' && ($this->chapelId === null || (int)$this->chapelId <= 0)) {
            return false;
        }
        if ($recordChapelId !== null && (int)$this->chapelId !== (int)$recordChapelId) {
            return false;
        }

        // Role-based logic
        switch ($this->role) {
            case 'Staff':
                // Sensitive governance resources blocked from staff
                if (in_array($resource, ['backups', 'users', 'settings', 'reports', 'audit_log', 'schedule_audit'], true)) {
                    return false;
                }
                if ($action === 'delete') return false; // Maker-Checker: Staff cannot delete critical records
                if ($action === 'approve') return false; // Maker-Checker: Staff cannot self-approve records or events
                if (in_array($action, ['create', 'view'])) return true;
                if ($action === 'update') {
                    // Staff can update records within their assigned chapel branch (or cathedral if assigned to cathedral)
                    return $this->checkChapelAccess($recordChapelId);
                }
                break;

            case 'Member':
                if ($action === 'view' && in_array($resource, ['events', 'calendar', 'schedule', 'bulletin', 'services', 'merchandise', 'request_certificate', 'request_event', 'public_inquiries', 'my_profile'], true)) {
                    return true;
                }
                if ($action === 'create' && in_array($resource, ['request_certificate', 'request_event', 'public_inquiries'], true)) {
                    return true;
                }
                return false;

            case 'Guest':
                if ($action === 'view' && in_array($resource, ['events', 'calendar', 'schedule', 'bulletin', 'services', 'parish_info'], true)) {
                    return true;
                }
                return false;

            case 'Chapel Admin':
                if (in_array($resource, ['backups', 'users', 'parish_info', 'services'], true)) {
                    return false;
                }
                if ($resource === 'chapels' && in_array($action, ['create', 'delete'], true)) {
                    return false;
                }
                // Full visibility and control strictly within their chapel
                if (in_array($action, ['create', 'view', 'update', 'delete', 'approve', 'reject', 'override'])) return true;
                break;

            case 'Priest':
            case 'Pastor':
                if (in_array($resource, ['events', 'calendar', 'schedule', 'priest_schedule', 'pastor_schedule', 'priest_prefs', 'pastor_prefs', 'bulletin'], true)) {
                    if (in_array($action, ['view', 'update_assigned', 'post_bulletin'])) return true;
                }
                return false;
        }

        return $this->permissions[$resource][$action] ?? false;
    }

    /**
     * Helper to check if user has access to a specific chapel's data.
     */
    public function checkChapelAccess($recordChapelId) {
        if (in_array($this->role, ['Admin', 'Cathedral Admin'], true)) {
            return true;
        }
        // Fail closed for public/parishioner roles and unassigned Chapel Admins
        if (in_array($this->role, ['Member', 'Guest'], true)) {
            return false;
        }
        if ($this->role === 'Chapel Admin' && ($this->chapelId === null || (int)$this->chapelId <= 0)) {
            return false;
        }
        // NULL or 0 chapel_id = Main Cathedral (global) — only cathedral staff/clergy with explicit Cathedral assignment (null/0)
        if ($recordChapelId === null || $recordChapelId === '' || $recordChapelId === '0' || (int)$recordChapelId === 0) {
            return $this->chapelId === null || (int)$this->chapelId === 0;
        }
        // User must be assigned to this chapel
        return $this->chapelId !== null && (int)$this->chapelId === (int)$recordChapelId;
    }

    protected function enforceChapelAccess($recordChapelId, $redirectUrl = 'dashboard.php', $message = 'Unauthorized access to chapel data.') {
        if (!$this->checkChapelAccess($recordChapelId)) {
            $this->flash('error', $message);
            $this->redirect($redirectUrl);
        }
    }

    /**
     * Helper to get the chapel ID that should be applied to a record.
     * Non-admins are forced to use their assigned chapel ID.
     */
    public function getAppliedChapelId($requestedId) {
        if (in_array($this->role, ['Admin', 'Cathedral Admin'])) {
            return $requestedId ? (int)$requestedId : null;
        }
        // Return raw ID (null stays null, strings are fine for MySQL)
        return $this->chapelId;
    }

    /**
     * Resolve strict chapel scope filter for scoped queries:
     * - null: Global Admin / Cathedral Admin (unrestricted unless filtered)
     * - int > 0: Assigned branch chapel ID
     * - 'cathedral': Cathedral-scoped non-admin role (Staff/Priest at Main Cathedral)
     * - -1: Fail-closed sentinel for Chapel Admin missing an assigned chapel_id
     */
    protected function resolveScopedChapelFilter() {
        if (in_array($this->role, ['Admin', 'Cathedral Admin'], true)) {
            return null;
        }
        if ($this->chapelId !== null && (int)$this->chapelId > 0) {
            return (int)$this->chapelId;
        }
        return ($this->role === 'Chapel Admin') ? -1 : 'cathedral';
    }

    protected function initPermissions() {
        $r = $this->role;
        $isSuperAdmin  = ($r === 'Admin');
        $isCathAdmin   = ($r === 'Cathedral Admin');
        $isAdmin       = ($isSuperAdmin || $isCathAdmin);
        $isChapelAdmin = ($r === 'Chapel Admin');
        $isStaff       = ($r === 'Staff');
        $isPriest      = ($r === 'Priest' || $r === 'Pastor');
        $isMember      = ($r === 'Member');
        $isGuest       = ($r === 'Guest');

        $this->permissions = [
            // Executive Monitoring & System Governance
            'can_manage_users'     => $isAdmin,
            'can_backups'          => $isSuperAdmin, // Super Admin executive monitor only
            'can_manage_chapels'   => ($isAdmin || $isChapelAdmin),
            'can_audit_log'        => ($isAdmin || $isChapelAdmin),
            'can_audit_health'     => ($isAdmin || $isChapelAdmin),

            // Sacramental Records & Registry
            'can_cathedral_rec'    => ($isAdmin || ($isStaff && ($this->chapelId === null || (int)$this->chapelId === 0))),
            'can_chapel_rec'       => ($isAdmin || $isChapelAdmin || ($isStaff && $this->chapelId !== null && (int)$this->chapelId > 0)),
            'can_create_records'   => ($isAdmin || $isChapelAdmin || $isStaff),
            'can_approve_records'  => ($isAdmin || $isChapelAdmin), // Maker-Checker: Staff encodes, Admin approves
            'can_delete_records'   => ($isAdmin || $isChapelAdmin), // Maker-Checker: Staff cannot delete records

            // Liturgical Schedules & Calendar
            'can_view_sched'           => true,
            'can_view_full_calendar'   => true,
            'can_view_public_schedule' => true,
            'can_cathedral_sched'      => $isAdmin,
            'can_chapel_sched'         => ($isAdmin || $isChapelAdmin || ($isStaff && $this->chapelId !== null && (int)$this->chapelId > 0)),
            'can_approve_events'       => ($isAdmin || $isChapelAdmin), // Maker-Checker: Staff cannot self-approve bookings
            'can_update_events'        => ($isAdmin || $isChapelAdmin),
            'can_delete_events'        => ($isAdmin || $isChapelAdmin),
            'can_request_event'        => !$isGuest,

            // Clergy Pastoral Duty
            'can_pastor_prefs'     => ($isPriest || $isAdmin),
            'can_priest_prefs'     => ($isPriest || $isAdmin),
            'can_pastor_dss'       => ($isPriest || $isAdmin),
            'can_priest_dss'       => ($isPriest || $isAdmin),

            // Stewardship & Finances
            'can_donations'        => ($isAdmin || $isChapelAdmin || $isStaff), // Staff enters offerings & issues receipts
            'can_manage_donations' => $isAdmin,
            'can_finance_reports'  => $isAdmin,
            'can_reports'          => ($isAdmin || $isChapelAdmin), // Staff cannot view executive financial reports

            // Parish Community & Desk
            'can_bulletin'         => true,
            'can_post_bulletin'    => ($isAdmin || $isChapelAdmin || $isPriest),
            'can_manage_inquiries' => ($isAdmin || $isChapelAdmin || $isStaff),
            'parish_info'          => $isAdmin,
            'can_parish_info'      => $isAdmin,
            'can_manage_services'  => $isAdmin,
            'can_view_services'    => true
        ];
    }

    protected function flash($type, $msg) {
        $_SESSION['flash'] = $msg;
        $_SESSION['flash_type'] = $type;
    }

    protected function redirect($url) {
        header("Location: " . $url);
        exit();
    }
}
