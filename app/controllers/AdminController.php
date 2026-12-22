<?php
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Chapel.php';
require_once __DIR__ . '/../models/AuditLogger.php';
require_once __DIR__ . '/../models/ParishInfo.php';

/**
 * AdminController — System administration (Users, Roles, Audit Logs, Chapels).
 */
class AdminController extends BaseController {
    private $userModel;
    private $chapelModel;
    private $parishModel;

    public function __construct($conn) {
        parent::__construct($conn);
        $this->userModel = new User($this->conn);
        $this->chapelModel = new Chapel($this->conn);
        $this->parishModel = new ParishInfo($this->conn);
    }

    public function handleRequest() {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'POST') return;

        $section = $_POST['form_section'] ?? '';
        $action  = $_POST['action'] ?? '';
        
        if (!$this->validateCsrf()) {
            $this->flash('error', 'Security session expired. Please refresh.');
            $this->redirect('dashboard.php');
        }

        switch ($section) {
            case 'users':       $this->handleUserActions($action); break;
            case 'chapels':     $this->handleChapelActions($action); break;
            case 'parish_info': $this->handleParishInfoActions($action); break;
            case 'my_profile':  $this->updateProfile(); break;
        }
    }

    private function countOtherActiveAdmins(int $excludeUserId): int {
        $st = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM users WHERE role = 'Admin' AND LOWER(COALESCE(status, 'active')) = 'active' AND id != ?");
        if (!$st) return 0;
        $st->bind_param('i', $excludeUserId);
        $st->execute();
        $cnt = (int)($st->get_result()->fetch_assoc()['cnt'] ?? 0);
        $st->close();
        return $cnt;
    }

    private function handleUserActions($action) {
        if (!$this->permissions['can_manage_users']) return;
        
        $id = (int)($_POST['id'] ?? ($_POST['from_pastor_id'] ?? 0));
        $user = trim((string)($_POST['user'] ?? ''));
        $role = trim((string)($_POST['role'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        $fullName = isset($_POST['full_name']) ? trim((string)$_POST['full_name']) : null;
        $chapelId = !empty($_POST['chapel_id']) ? (int)$_POST['chapel_id'] : null;

        if (in_array($action, ['create', 'update'], true)) {
            $allowedRoles = ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff', 'Priest', 'Pastor', 'Member'];
            if (!in_array($role, $allowedRoles, true)) {
                $this->flash('error', 'Invalid role selected.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if ($user === '') {
                $this->flash('error', 'Username cannot be empty.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if (mb_strlen($user) < 3 || mb_strlen($user) > 50 || !preg_match('/^[a-zA-Z0-9_.\-]+$/', $user)) {
                $this->flash('error', 'Username must be 3-50 characters and contain only letters, numbers, dots, underscores, or hyphens.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if ($fullName !== null && mb_strlen($fullName) > 100) {
                $this->flash('error', 'Full Name cannot exceed 100 characters.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if (!empty($_POST['email']) && mb_strlen((string)$_POST['email']) > 100) {
                $this->flash('error', 'Email address cannot exceed 100 characters.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if ($action === 'update' && $pass !== '') {
                $this->flash('error', 'Passwords can only be changed by the account owner via My Profile or Forgot Password.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if ($action === 'create') {
                if (trim($pass) === '') {
                    $this->flash('error', 'Initial temporary password is required when creating a user.');
                    $this->redirect('dashboard.php?section=users');
                    return;
                }
                require_once __DIR__ . '/../helpers/PasswordPolicy.php';
                $pwErr = PasswordPolicy::validate($pass, $user);
                if ($pwErr !== null) {
                    $this->flash('error', $pwErr);
                    $this->redirect('dashboard.php?section=users');
                    return;
                }
            }
        }

        if ($role === 'Chapel Admin' && !$chapelId) {
             $this->flash('error', 'Chapel Admins MUST be assigned to exactly one chapel. Assignment cannot be empty.');
             $this->redirect('dashboard.php?section=users');
             return;
        }
        if ($chapelId !== null) {
            $chkChapel = $this->conn->prepare("SELECT 1 FROM chapels WHERE chapel_id = ? LIMIT 1");
            if (!$chkChapel) {
                $this->flash('error', 'Unable to validate chapel assignment.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            $chkChapel->bind_param('i', $chapelId);
            $chkChapel->execute();
            $chapelFound = (bool)$chkChapel->get_result()->fetch_row();
            $chkChapel->close();
            if (!$chapelFound) {
                $this->flash('error', 'Selected chapel does not exist.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
        }

        // Security Guard: Cathedral Admin can manage staff, members, priests, and chapel admins,
        // but cannot create, elevate, modify, or delete root System Admin accounts.
        if ($this->role === 'Cathedral Admin') {
            if ($role === 'Admin') {
                $this->flash('error', 'Cathedral Admins cannot create or promote users to System Admin.');
                $this->redirect('dashboard.php?section=users');
                return;
            }
            if ($id > 0) {
                $target = $this->userModel->getById($id);
                if ($target && $target['role'] === 'Admin') {
                    $this->flash('error', 'Cathedral Admins cannot modify System Administrator accounts.');
                    $this->redirect('dashboard.php?section=users');
                    return;
                }
            }
        }

        $emailNormalized = $email !== '' ? strtolower(trim($email)) : null;
        if ($emailNormalized !== null && !filter_var($emailNormalized, FILTER_VALIDATE_EMAIL)) {
            $this->flash('error', 'Please enter a valid email address.');
            $this->redirect('dashboard.php?section=users');
            return;
        }
        if ($emailNormalized !== null && in_array($action, ['create', 'update'], true)) {
            if ($action === 'update' && $id > 0) {
                $chkEmail = $this->conn->prepare("SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(?) AND (status IS NULL OR status != 'rejected') AND id != ? LIMIT 1");
                if ($chkEmail) {
                    $chkEmail->bind_param('si', $emailNormalized, $id);
                }
            } else {
                $chkEmail = $this->conn->prepare("SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(?) AND (status IS NULL OR status != 'rejected') LIMIT 1");
                if ($chkEmail) {
                    $chkEmail->bind_param('s', $emailNormalized);
                }
            }
            if (!empty($chkEmail)) {
                $chkEmail->execute();
                $dupEmail = $chkEmail->get_result()->num_rows > 0;
                $chkEmail->close();
                if ($dupEmail) {
                    $this->flash('error', 'An active account with this email address already exists.');
                    $this->redirect('dashboard.php?section=users');
                    return;
                }
            }
        }

        switch ($action) {
            case 'create':
                $reservedUsernames = [
                    'admin', 'superadmin', 'administrator', 'root', 'system', 'guest',
                    'staff', 'priest', 'pastor', 'chapeladmin', 'cathedraladmin', 'cathedral',
                    'support', 'moderator', 'null', 'undefined'
                ];
                if (in_array(strtolower($user), $reservedUsernames, true)) {
                    $this->flash('error', 'That username is reserved for system use. Please choose another.');
                    break;
                }
                if ($role === 'Member' && ($emailNormalized === null || $emailNormalized === '')) {
                    $this->flash('error', 'Email address is required when creating a Member account.');
                    break;
                }
                if ($this->userModel->exists($user)) {
                    $this->flash('error', 'Username already exists.');
                } else {
                    $hashed = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
                    if ($this->userModel->create($user, $hashed, $role, $emailNormalized, $chapelId, $fullName)) {
                        $newUid = (int)$this->conn->insert_id;
                        if ($newUid > 0) {
                            // Always require user to choose their own private password on first login
                            $this->setMustChangePasswordFlag($newUid, true);
                            require_once __DIR__ . '/../models/SystemNotification.php';
                            $notifM = new SystemNotification($this->conn);
                            $notifM->createUnique(
                                $newUid,
                                'Account Created — Set Private Password',
                                'Your parish portal account has been provisioned. Please complete your personal password setup in My Profile.',
                                'security',
                                $newUid
                            );
                        }
                        $newData = [
                            'username' => $user,
                            'role' => $role,
                            'email' => $emailNormalized,
                            'chapel_id' => $chapelId,
                            'full_name' => $fullName
                        ];
                        AuditLogger::logFromSession($this->conn, 'created', 'Users', "Created user: {$user}", null, $newData);
                        $this->flash('success', 'User created. They will be prompted to set their private password on first login.');
                    } else {
                        $this->flash('error', 'Failed to create user.');
                    }
                }
                break;
            case 'update':
                if ($this->userModel->exists($user, $id)) {
                    $this->flash('error', 'Username already exists. Please choose a different one.');
                    break;
                }
                
                $oldData = $this->userModel->getById($id);
                if (!$oldData) {
                    $this->flash('error', 'User not found.');
                    break;
                }
                if ($id === (int)$this->userId && ($oldData['role'] ?? '') !== $role) {
                    $this->flash('error', 'You cannot change your own role while logged in.');
                    break;
                }
                if (($oldData['role'] ?? '') === 'Admin' && strtolower((string)($oldData['status'] ?? 'active')) === 'active' && $role !== 'Admin' && $this->countOtherActiveAdmins($id) <= 0) {
                    $this->flash('error', 'Cannot demote the last remaining active System Admin account.');
                    break;
                }
                if (in_array($oldData['role'] ?? '', ['Priest', 'Pastor'], true) && !in_array($role, ['Priest', 'Pastor'], true)) {
                    $evCounts = $this->userModel->getPriestEventCounts($id);
                    if ($evCounts['upcoming_active'] > 0) {
                        $this->flash('error', "Cannot change role away from Priest: @{$user} still has {$evCounts['upcoming_active']} upcoming active event(s). Reassign those events first.");
                        break;
                    }
                }
                // Passwords can NEVER be modified from administrative user management
                if ($this->userModel->update($id, $user, $role, null, $emailNormalized, $chapelId, $fullName)) {
                    $newData = [
                        'username' => $user,
                        'role' => $role,
                        'email' => $emailNormalized,
                        'chapel_id' => $chapelId,
                        'full_name' => $fullName
                    ];
                    // Don't log the password hash in the audit trail for security
                    if ($oldData) unset($oldData['password']);
                    
                    AuditLogger::logFromSession($this->conn, 'updated', 'Users', "Updated user: {$user}", $oldData, $newData);
                    $this->flash('success', 'User updated.');
                } else {
                    $this->flash('error', 'Failed to update user.');
                }
                break;
            case 'approve':
                if (!$id) {
                    $this->flash('error', 'Invalid user ID.');
                    break;
                }
                $targetUser = $this->userModel->getById($id);
                if (!$targetUser) {
                    $this->flash('error', 'User not found.');
                    break;
                }
                if (($targetUser['role'] ?? '') !== 'Member') {
                    $this->flash('error', 'Only Member registrations can be approved through this queue.');
                    break;
                }
                if ($this->userModel->approveUser($id)) {
                    require_once __DIR__ . '/../models/SystemNotification.php';
                    $notifM = new SystemNotification($this->conn);
                    $notifM->createUnique(
                        $id,
                        'Membership Account Approved',
                        'Your IFI Cathedral parishioner account is now active. You may now submit event, certificate, and parish item reservations.',
                        'account',
                        $id
                    );
                    if (!empty($targetUser['email']) && filter_var($targetUser['email'], FILTER_VALIDATE_EMAIL)) {
                        require_once __DIR__ . '/../mail/mailer.php';
                        $dn = trim((string)($targetUser['full_name'] ?: $targetUser['user']));
                        $chapArg = isset($targetUser['chapel_id']) && (int)$targetUser['chapel_id'] > 0 ? (int)$targetUser['chapel_id'] : null;
                        $body = "<p>Peace be with you, <strong>" . htmlspecialchars($dn) . "</strong>.</p>"
                              . "<p>Your IFI Cathedral Portal parishioner account (<strong>@" . htmlspecialchars($targetUser['user']) . "</strong>) has been verified and <strong>approved</strong>.</p>"
                              . "<p>You may now sign in to book church events, request certificates, and reserve parish items.</p>";
                        @sendChurchEmail($targetUser['email'], $dn, 'IFI Cathedral — Membership Account Approved', $body, $chapArg);
                    }
                    AuditLogger::logFromSession(
                        $this->conn,
                        'approved',
                        'Users',
                        "Verified and approved member account: @{$targetUser['user']} (" . ($targetUser['full_name'] ?: 'No Name') . ")",
                        ['status' => $targetUser['status'] ?? 'pending'],
                        ['status' => 'active']
                    );
                    $this->flash('success', "Member account @{$targetUser['user']} has been verified and approved.");
                } else {
                    $this->flash('error', 'Failed to approve member account.');
                }
                break;
            case 'reject':
                if (!$id) {
                    $this->flash('error', 'Invalid user ID.');
                    break;
                }
                $targetUser = $this->userModel->getById($id);
                if (!$targetUser) {
                    $this->flash('error', 'User not found.');
                    break;
                }
                if (($targetUser['role'] ?? '') !== 'Member') {
                    $this->flash('error', 'Only Member registrations can be declined through this queue.');
                    break;
                }
                if ($this->userModel->rejectUser($id)) {
                    $this->invalidatePasswordResetsAndLockout($id, false);
                    require_once __DIR__ . '/../models/SystemNotification.php';
                    $notifM = new SystemNotification($this->conn);
                    $notifM->createUnique(
                        $id,
                        'Membership Registration Declined',
                        'Your member registration was declined by the parish office. Please contact the Cathedral parish office for clarification.',
                        'account',
                        $id
                    );
                    AuditLogger::logFromSession(
                        $this->conn,
                        'rejected',
                        'Users',
                        "Declined member registration: @{$targetUser['user']} (" . ($targetUser['full_name'] ?: 'No Name') . ")",
                        ['status' => $targetUser['status'] ?? 'pending'],
                        ['status' => 'rejected']
                    );
                    $this->flash('success', "Member registration @{$targetUser['user']} has been declined.");
                } else {
                    $this->flash('error', 'Failed to decline member registration.');
                }
                break;
            case 'deactivate':
                if ($id <= 0) {
                    $this->flash('error', 'Invalid user ID.');
                    break;
                }
                if ($id === (int)$this->userId) {
                    $this->flash('error', 'Cannot deactivate your own logged-in account.');
                    break;
                }
                $target = $this->userModel->getById($id);
                if (!$target) {
                    $this->flash('error', 'User not found.');
                    break;
                }
                if (($target['role'] ?? '') === 'Admin' && strtolower((string)($target['status'] ?? 'active')) === 'active' && $this->countOtherActiveAdmins($id) <= 0) {
                    $this->flash('error', 'Cannot deactivate the last remaining active System Admin account.');
                    break;
                }
                if ($this->userModel->setUserStatus($id, 'inactive')) {
                    $this->invalidatePasswordResetsAndLockout($id, false);
                    $isPriestTarget = in_array($target['role'] ?? '', ['Priest', 'Pastor'], true);
                    $evCounts = $isPriestTarget ? $this->userModel->getPriestEventCounts($id) : ['upcoming_active' => 0, 'past_or_closed' => 0, 'total' => 0];
                    AuditLogger::logFromSession(
                        $this->conn,
                        'deactivated',
                        'Users',
                        "Deactivated account @{$target['user']} ({$target['role']})",
                        ['status' => $target['status'] ?? 'active'],
                        ['status' => 'inactive', 'upcoming_events' => $evCounts['upcoming_active']]
                    );
                    if ($evCounts['upcoming_active'] > 0) {
                        $this->flash('success', "Account @{$target['user']} deactivated (login blocked & hidden from new assignments). Reminder: {$evCounts['upcoming_active']} upcoming event(s) still remain assigned until reassigned.");
                    } else {
                        $this->flash('success', "Account @{$target['user']} deactivated. Historical records remain preserved and editable.");
                    }
                } else {
                    $this->flash('error', 'Failed to deactivate account.');
                }
                break;
            case 'reactivate':
                if ($id <= 0) {
                    $this->flash('error', 'Invalid user ID.');
                    break;
                }
                $target = $this->userModel->getById($id);
                if (!$target) {
                    $this->flash('error', 'User not found.');
                    break;
                }
                if ($this->userModel->setUserStatus($id, 'active')) {
                    require_once __DIR__ . '/../models/SystemNotification.php';
                    $notifM = new SystemNotification($this->conn);
                    $notifM->createUnique(
                        $id,
                        'Account Reactivated',
                        'Your IFI Cathedral Portal account has been reactivated by an administrator.',
                        'account',
                        $id
                    );
                    AuditLogger::logFromSession(
                        $this->conn,
                        'reactivated',
                        'Users',
                        "Reactivated account @{$target['user']} ({$target['role']})",
                        ['status' => $target['status'] ?? 'inactive'],
                        ['status' => 'active']
                    );
                    $this->flash('success', "Account @{$target['user']} reactivated.");
                } else {
                    $this->flash('error', 'Failed to reactivate account.');
                }
                break;
            case 'reassign_events':
                $fromId = (int)($_POST['from_pastor_id'] ?? $id);
                $toRaw = trim((string)($_POST['to_pastor_id'] ?? ''));
                $toId = ($toRaw !== '' && (int)$toRaw > 0) ? (int)$toRaw : null;
                $deactivateAfter = !empty($_POST['deactivate_after']);

                if ($fromId <= 0) {
                    $this->flash('error', 'Invalid source priest account.');
                    break;
                }
                $fromUser = $this->userModel->getById($fromId);
                if (!$fromUser || !in_array($fromUser['role'] ?? '', ['Priest', 'Pastor'], true)) {
                    $this->flash('error', 'Source account is not a Priest.');
                    break;
                }
                if ($this->role === 'Cathedral Admin' && $fromUser['role'] === 'Admin') {
                    $this->flash('error', 'Cathedral Admins cannot modify System Administrator accounts.');
                    break;
                }
                try {
                    $moved = $this->userModel->reassignUpcomingEvents($fromId, $toId);
                    $toName = 'Unassigned (Pending Assignment)';
                    if ($toId !== null) {
                        $toUser = $this->userModel->getById($toId);
                        $toName = $toUser ? (!empty($toUser['full_name']) ? $toUser['full_name'] : $toUser['user']) : ('Priest #' . $toId);
                    }
                    $fromName = !empty($fromUser['full_name']) ? $fromUser['full_name'] : $fromUser['user'];
                    $extraMsg = '';
                    if ($deactivateAfter && $fromId !== (int)$this->userId && $fromUser['role'] !== 'Admin') {
                        if ($this->userModel->setUserStatus($fromId, 'inactive')) {
                            $this->invalidatePasswordResetsAndLockout($fromId, false);
                            $extraMsg = ' Account deactivated.';
                        }
                    }
                    if ($toId !== null && $moved > 0) {
                        require_once __DIR__ . '/../models/SystemNotification.php';
                        $notifM = new SystemNotification($this->conn);
                        $notifM->createUnique(
                            $toId,
                            'Liturgical Events Reassigned to You',
                            "{$moved} upcoming active liturgical event(s) previously under {$fromName} have been assigned to your schedule.",
                            'event',
                            $toId
                        );
                    }
                    AuditLogger::logFromSession(
                        $this->conn,
                        'reassigned_events',
                        'Users',
                        "Bulk reassigned {$moved} upcoming active event(s) from {$fromName} to {$toName}" . ($extraMsg ? ' and deactivated account' : ''),
                        ['from_pastor_id' => $fromId],
                        ['to_pastor_id' => $toId, 'moved_count' => $moved, 'deactivated' => (bool)$extraMsg]
                    );
                    $this->flash('success', "Reassigned {$moved} upcoming active event(s) from {$fromName} to {$toName}.{$extraMsg}");
                } catch (Exception $e) {
                    $this->flash('error', $e->getMessage());
                }
                break;
            case 'delete':
                if ($id <= 0) {
                    $this->flash('error', 'Invalid user ID.');
                    break;
                }
                if ($id === (int)$this->userId) {
                    $this->flash('error', 'Cannot delete: You cannot delete your own logged-in account.');
                    break;
                }
                try {
                    $oldData = $this->userModel->getById($id);
                    if (!$oldData) {
                        $this->flash('error', 'User not found.');
                        break;
                    }
                    if (($oldData['role'] ?? '') === 'Admin' && strtolower((string)($oldData['status'] ?? 'active')) === 'active' && $this->countOtherActiveAdmins($id) <= 0) {
                        $this->flash('error', 'Cannot delete the last remaining active System Admin account.');
                        break;
                    }
                    if ($this->userModel->delete($id)) {
                        if ($oldData) unset($oldData['password']);
                        AuditLogger::logFromSession($this->conn, 'deleted', 'Users', "Deleted user ID: {$id}", $oldData, null);
                        $this->flash('success', 'User deleted.');
                    } else {
                        $this->flash('error', 'Failed to delete user.');
                    }
                } catch (Exception $e) {
                    $this->flash('error', $e->getMessage());
                }
                break;
        }
        $this->redirect('dashboard.php?section=users');
    }

    private function handleChapelActions($action) {
        if (!$this->permissions['can_manage_chapels']) {
            $this->flash('error', 'Unauthorized: You do not have permission to manage chapels.');
            $this->redirect('dashboard.php');
            return;
        }
        $id       = (int)($_POST['id'] ?? 0);
        $name     = trim((string)($_POST['chapel_name'] ?? ''));
        $loc      = trim((string)($_POST['location'] ?? ''));
        $patron   = trim((string)($_POST['patron_saint'] ?? ''));
        $capacity = max(1, min(10000, (int)($_POST['seating_capacity'] ?? 50)));
        $coord    = trim((string)($_POST['coordinator_name'] ?? ''));
        $phone    = trim((string)($_POST['coordinator_phone'] ?? ''));
        $rawStatus = trim((string)($_POST['status'] ?? 'Active'));
        $status   = in_array($rawStatus, ['Active', 'Maintenance', 'Inactive'], true) ? $rawStatus : 'Active';
        $sundayServiceTime = trim((string)($_POST['sunday_service_time'] ?? 'Check Parish Schedule')) ?: 'Check Parish Schedule';
        $rawColor = trim((string)($_POST['theme_color'] ?? '#4f46e5'));
        $themeColor = preg_match('/^#[0-9a-fA-F]{6}$/', $rawColor) ? $rawColor : '#4f46e5';

        $rawFromEmail = trim((string)($_POST['from_email'] ?? ''));
        if ($rawFromEmail !== '' && !filter_var($rawFromEmail, FILTER_VALIDATE_EMAIL)) {
            $this->flash('error', 'Chapel Sender Email must be a valid email address (or leave blank).');
            $this->redirect('dashboard.php?section=chapels');
            return;
        }
        $rawFromName = preg_replace('/[\r\n]+/', ' ', trim((string)($_POST['from_name'] ?? '')));
        $rawPort = !empty($_POST['smtp_port']) ? (int)$_POST['smtp_port'] : null;
        if ($rawPort !== null && ($rawPort < 1 || $rawPort > 65535)) {
            $this->flash('error', 'SMTP Port must be between 1 and 65535.');
            $this->redirect('dashboard.php?section=chapels');
            return;
        }

        $smtp = [
            'host'       => $_POST['smtp_host'] ?? null,
            'port'       => $rawPort,
            'user'       => $_POST['smtp_user'] ?? null,
            'pass'       => $_POST['smtp_pass'] ?? null,
            'secure'     => in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl'], true) ? $_POST['smtp_secure'] : 'tls',
            'from_email' => $rawFromEmail !== '' ? $rawFromEmail : null,
            'from_name'  => $rawFromName !== '' ? $rawFromName : null
        ];

        if ($this->role === 'Chapel Admin') {
            if ($action !== 'update' || $this->chapelId === null || (int)$this->chapelId <= 0 || $id !== (int)$this->chapelId) {
                $this->flash('error', 'Chapel Admins can only update their assigned chapel.');
                $this->redirect('dashboard.php?section=chapels');
                return;
            }
        }

        if (in_array($action, ['create', 'update'], true) && $name === '') {
            $this->flash('error', 'Chapel name is required.');
            $this->redirect('dashboard.php?section=chapels');
            return;
        }

        // 1. Handle Chapel Image Upload
        $uploadError = '';
        $imagePath = $this->handleImageUpload('chapel_image', 'uploads/chapels/', 'chapel_', 5 * 1024 * 1024, $uploadError);

        // 2. Collect Multi-Fiestas
        $fiestas = [];
        $fNames  = $_POST['fiesta_names'] ?? [];
        $fMonths = $_POST['fiesta_months'] ?? [];
        $fDays   = $_POST['fiesta_days'] ?? [];
        foreach ($fNames as $i => $fn) {
            $month = $fMonths[$i] ?? '';
            $day   = $fDays[$i] ?? '';
            if (!empty($fn) && !empty($month) && !empty($day)) {
                $fiestas[] = ['name' => $fn, 'date' => "$month $day"];
            }
        }

        switch ($action) {
            case 'create':
                if ($this->chapelModel->create($name, $loc, $patron, $capacity, $coord, $phone, $fiestas, $sundayServiceTime, $themeColor, $imagePath, $smtp, $status)) {
                    $newData = [
                        'name' => $name,
                        'location' => $loc,
                        'patron' => $patron,
                        'capacity' => $capacity,
                        'coordinator' => $coord,
                        'fiestas' => $fiestas,
                        'smtp_host' => $smtp['host']
                    ];
                    AuditLogger::logFromSession($this->conn, 'created', 'Chapels', "Created chapel: {$name}", null, $newData);
                    $this->flash('success', "Chapel added.{$uploadError}");
                } else {
                    $this->flash('error', 'Failed to add chapel.');
                }
                break;
            case 'update':
                $oldData = $this->sanitizeAuditRow($this->chapelModel->getById($id));
                if ($oldData) {
                    $oldData['fiestas'] = $this->chapelModel->getFiestas($id);
                }
                
                if ($this->chapelModel->update($id, $name, $loc, $patron, $capacity, $coord, $phone, $status, $sundayServiceTime, $fiestas, $themeColor, $imagePath, $smtp)) {
                    $newData = [
                        'name' => $name,
                        'location' => $loc,
                        'status' => $status,
                        'fiestas' => $fiestas,
                        'smtp_host' => $smtp['host']
                    ];
                    AuditLogger::logFromSession($this->conn, 'updated', 'Chapels', "Updated chapel: {$name}", $oldData, $newData);
                    $this->flash('success', "Chapel updated.{$uploadError}");
                } else {
                    $this->flash('error', 'Failed to update chapel.');
                }
                break;
            case 'delete':
                try {
                    $oldData = $this->sanitizeAuditRow($this->chapelModel->getById($id));
                    if ($this->chapelModel->delete($id)) {
                        AuditLogger::logFromSession($this->conn, 'deleted', 'Chapels', "Deleted chapel ID: {$id}", $oldData, null);
                        $this->flash('success', 'Chapel removed.');
                    } else {
                        $this->flash('error', 'Failed to remove chapel.');
                    }
                } catch (Exception $e) {
                    $this->flash('error', $e->getMessage());
                }
                break;
        }
        $this->redirect('dashboard.php?section=chapels');
    }

    private function handleParishInfoActions($action) {
        if (!$this->permissions['can_parish_info']) return;

        switch ($action) {
            case 'update_contact':
                $name = $_POST['parish_name'] ?? 'IFI Cathedral';
                $patron = $_POST['patron_saint'] ?? '';
                $cname = $_POST['coordinator_name'] ?? '';
                $cphone = $_POST['coordinator_phone'] ?? '';
                $addr = $_POST['address'] ?? '';
                $ph   = $_POST['phone'] ?? '';
                $em   = $_POST['email'] ?? '';
                $hrs  = $_POST['office_hours'] ?? '';
                $map  = trim($_POST['map_embed_url'] ?? '');
                if (preg_match('/src=["\']([^"\']+)["\']/i', $map, $mapMatches)) {
                    $map = trim($mapMatches[1]);
                }
                if ($map !== '') {
                    $parsedMap = parse_url($map);
                    if (!$parsedMap || strtolower((string)($parsedMap['scheme'] ?? '')) !== 'https' || empty($parsedMap['host'])) {
                        $this->flash('error', 'Map embed URL must be a valid HTTPS URL.');
                        $this->redirect('dashboard.php?section=parish_info');
                        return;
                    }
                }

                $uploadMsg = '';
                $imagePath = $this->handleImageUpload('cathedral_image', 'uploads/chapels/', 'cathedral_', 5 * 1024 * 1024, $uploadMsg);

                $oldData = $this->sanitizeAuditRow($this->parishModel->getContactInfo());
                $targetInfoId = (int)($oldData['info_id'] ?? 1);
                $sql = "UPDATE parish_contact_info SET parish_name=?, address=?, phone=?, email=?, office_hours=?, map_embed_url=?, updated_by=?, patron_saint=?, coordinator_name=?, coordinator_phone=?";
                if ($imagePath) $sql .= ", cathedral_image=?";
                $sql .= " WHERE info_id=?";

                $stmt = $this->conn->prepare($sql);
                if (!$stmt) {
                    $this->flash('error', 'Failed to update contact info.');
                    break;
                }
                if ($imagePath) {
                    $stmt->bind_param('ssssssissssi', $name, $addr, $ph, $em, $hrs, $map, $this->userId, $patron, $cname, $cphone, $imagePath, $targetInfoId);
                } else {
                    $stmt->bind_param('ssssssisssi', $name, $addr, $ph, $em, $hrs, $map, $this->userId, $patron, $cname, $cphone, $targetInfoId);
                }
                
                if ($stmt->execute()) {
                    $newData = [
                        'parish_name' => $name,
                        'patron' => $patron,
                        'coordinator' => $cname,
                        'address' => $addr
                    ];
                    AuditLogger::logFromSession($this->conn, 'updated', 'Records', "Updated Cathedral contact info", $oldData, $newData);
                    $this->flash('success', 'Contact info updated.' . $uploadMsg);
                } else {
                    $this->flash('error', 'Failed to update contact info.');
                }
                $stmt->close();
                break;

            case 'save_mass':
                $id = (int)($_POST['id'] ?? 0);
                $day = $_POST['day_type'] ?? '';
                $tm = $_POST['schedule_time'] ?? '';
                $srt = (int)($_POST['sort_order'] ?? 0);
                $act = isset($_POST['is_active']) ? 1 : 0;

                if ($id) {
                    $oldData = [];
                    $ores = $this->conn->query("SELECT * FROM mass_schedules WHERE schedule_id=$id");
                    if($ores) $oldData = $ores->fetch_assoc();

                    $stmt = $this->conn->prepare("UPDATE mass_schedules SET day_type=?, schedule_time=?, sort_order=?, is_active=? WHERE schedule_id=?");
                    if (!$stmt) {
                        $this->flash('error', 'Failed to save schedule.');
                        break;
                    }
                    $stmt->bind_param('ssiii', $day, $tm, $srt, $act, $id);
                    if ($stmt->execute()) {
                        $newData = ['day' => $day, 'time' => $tm, 'active' => $act];
                        AuditLogger::logFromSession($this->conn, 'updated', 'Records', "Updated mass schedule: $day", $oldData, $newData);
                        $this->flash('success', 'Schedule saved.');
                    }
                } else {
                    $stmt = $this->conn->prepare("INSERT INTO mass_schedules (day_type, schedule_time, sort_order, is_active) VALUES (?,?,?,?)");
                    if (!$stmt) {
                        $this->flash('error', 'Failed to save schedule.');
                        break;
                    }
                    $stmt->bind_param('ssii', $day, $tm, $srt, $act);
                    if ($stmt->execute()) {
                        $newData = ['day' => $day, 'time' => $tm, 'active' => $act];
                        AuditLogger::logFromSession($this->conn, 'created', 'Records', "Added mass schedule: $day", null, $newData);
                        $this->flash('success', 'Schedule saved.');
                    }
                }
                $stmt->close();
                break;
            
            case 'update_email_settings':
                $webhookUrl = trim((string)($_POST['email_webhook_url'] ?? ''));
                if ($webhookUrl !== '') {
                    if (!filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
                        $this->flash('error', 'Please enter a valid Email Webhook URL (or leave it empty).');
                        break;
                    }
                    $parsedWebhook = parse_url($webhookUrl);
                    $whScheme = strtolower((string)($parsedWebhook['scheme'] ?? ''));
                    $whHost = strtolower((string)($parsedWebhook['host'] ?? ''));
                    if ($whScheme !== 'https' || $whHost === '') {
                        $this->flash('error', 'Email Webhook URL must begin with https:// (e.g. https://script.google.com/macros/s/.../exec).');
                        break;
                    }
                    if (in_array($whHost, ['localhost', '127.0.0.1', '::1'], true) || preg_match('/\.(local|internal|localhost)$/i', $whHost)) {
                        $this->flash('error', 'Email Webhook URL cannot point to local or internal network hostnames.');
                        break;
                    }
                    $whIps = filter_var($whHost, FILTER_VALIDATE_IP) ? [$whHost] : [];
                    if (empty($whIps)) {
                        $dnsRecs = @dns_get_record($whHost, DNS_A | DNS_AAAA);
                        if (is_array($dnsRecs)) {
                            foreach ($dnsRecs as $rec) {
                                if (!empty($rec['ip'])) $whIps[] = $rec['ip'];
                                if (!empty($rec['ipv6'])) $whIps[] = $rec['ipv6'];
                            }
                        }
                        $resolved = @gethostbyname($whHost);
                        if ($resolved && $resolved !== $whHost) {
                            $whIps[] = $resolved;
                        }
                    }
                    foreach (array_unique($whIps) as $whIp) {
                        if (!filter_var($whIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                            $this->flash('error', 'Email Webhook URL cannot point to private, loopback, or reserved network addresses.');
                            break 2;
                        }
                    }
                }
                $fromEmail = trim((string)($_POST['from_email'] ?? ''));
                if ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                    $this->flash('error', 'Sender / Reply-To Email must be a valid email address (or leave blank).');
                    break;
                }
                $fromName = preg_replace('/[\r\n]+/', ' ', trim((string)($_POST['from_name'] ?? '')));
                $emailProvider = strtolower(trim((string)($_POST['email_provider'] ?? '')));
                if (!in_array($emailProvider, ['', 'brevo', 'resend', 'sendgrid', 'webhook', 'smtp'], true)) {
                    $emailProvider = '';
                }
                $backupEmailProvider = strtolower(trim((string)($_POST['backup_email_provider'] ?? '')));
                if (!in_array($backupEmailProvider, ['', 'brevo', 'resend', 'sendgrid'], true)) {
                    $backupEmailProvider = '';
                }
                $backupFromEmail = trim((string)($_POST['backup_from_email'] ?? ''));
                if ($backupFromEmail !== '' && !filter_var($backupFromEmail, FILTER_VALIDATE_EMAIL)) {
                    $this->flash('error', 'Backup Sender Email must be a valid email address (or leave blank).');
                    break;
                }
                $data = [
                    'smtp_host'                    => trim((string)($_POST['smtp_host'] ?? '')),
                    'smtp_port'                    => (int)($_POST['smtp_port'] ?? 0),
                    'smtp_user'                    => trim((string)($_POST['smtp_user'] ?? '')),
                    'smtp_pass'                    => (string)($_POST['smtp_pass'] ?? ''),
                    'clear_smtp_pass'              => !empty($_POST['clear_smtp_pass']),
                    'smtp_secure'                  => in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl'], true) ? $_POST['smtp_secure'] : 'tls',
                    'from_email'                   => $fromEmail,
                    'from_name'                    => $fromName,
                    'email_provider'               => $emailProvider,
                    'email_api_key'                => (string)($_POST['email_api_key'] ?? ''),
                    'clear_email_api_key'          => !empty($_POST['clear_email_api_key']),
                    'backup_email_provider'        => $backupEmailProvider,
                    'backup_email_api_key'         => (string)($_POST['backup_email_api_key'] ?? ''),
                    'clear_backup_email_api_key'   => !empty($_POST['clear_backup_email_api_key']),
                    'backup_from_email'            => $backupFromEmail,
                    'email_webhook_url'            => $webhookUrl,
                    'email_webhook_secret'         => (string)($_POST['email_webhook_secret'] ?? ''),
                    'clear_email_webhook_secret'   => !empty($_POST['clear_email_webhook_secret']),
                ];
                if ($this->parishModel->updateEmailSettings($data)) {
                    AuditLogger::logFromSession($this->conn, 'updated', 'System', 'Global Email Settings updated', null, null);
                    $this->flash('success', 'Cathedral email settings updated.');
                } else {
                    $this->flash('error', 'Failed to update email settings.');
                }
                break;

            case 'send_test_email':
                $testEmail = trim((string)($_POST['test_email'] ?? ''));
                if ($testEmail === '' || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                    $this->flash('error', 'Please enter a valid recipient email address for the test.');
                    break;
                }
                require_once __DIR__ . '/../mail/mailer.php';
                $sentAt = date('F j, Y \a\t g:i:s A');
                $testSubject = 'IFI Cathedral System — Email Delivery Test';
                $testBody = '<div style="font-family:Arial,sans-serif;padding:20px;background:#f8fafc;border-radius:8px;border:1px solid #e2e8f0;">'
                    . '<h2 style="margin:0 0 10px;color:#1e293b;">Email Delivery Test Successful</h2>'
                    . '<p style="margin:0 0 8px;color:#334155;">This message confirms that outgoing email delivery from your IFI Cathedral Management System is working properly.</p>'
                    . '<p style="margin:0;font-size:12px;color:#64748b;">Sent on: ' . htmlspecialchars($sentAt, ENT_QUOTES, 'UTF-8') . ' (Asia/Manila)</p>'
                    . '</div>';
                $sent = sendChurchEmail($testEmail, 'Test Recipient', $testSubject, $testBody, null);
                $transport = $GLOBALS['lastMailTransport'] ?? '';
                $errDetail = $GLOBALS['lastMailError'] ?? '';
                if ($sent) {
                    $via = $transport !== '' ? " via {$transport}" : '';
                    AuditLogger::logFromSession($this->conn, 'updated', 'System', "Sent test email to {$testEmail}{$via}");
                    $this->flash('success', "Test email sent successfully to {$testEmail}{$via}.");
                } else {
                    $reason = $errDetail !== '' ? " ({$errDetail})" : '';
                    $this->flash('error', "Test email failed for {$testEmail}{$reason}.");
                }
                break;

            case 'delete_mass':
                $id = (int)($_POST['id'] ?? 0);
                $stmt = $this->conn->prepare("DELETE FROM mass_schedules WHERE schedule_id=?");
                if (!$stmt) {
                    $this->flash('error', 'Failed to delete schedule.');
                    break;
                }
                $stmt->bind_param('i', $id);
                if (!$stmt->execute()) {
                    $this->flash('error', 'Failed to delete schedule.');
                    $stmt->close();
                    break;
                }
                $stmt->close();
                $this->flash('success', 'Schedule deleted.');
                AuditLogger::logFromSession($this->conn, 'deleted', 'Records', "Deleted mass schedule ID: {$id}");
                
                break;

            case 'update_history_intro':
                $intro = $_POST['intro'] ?? '';
                if ($this->parishModel->updateHistoryIntro($intro, $this->userId)) {
                    $this->flash('success', 'History intro updated.');
                } else {
                    $this->flash('error', 'Failed to update intro.');
                }
                break;

            case 'save_history':
                $id = (int)($_POST['id'] ?? 0);
                $year = mb_substr(trim((string)($_POST['year'] ?? '')), 0, 30);
                $title = $_POST['title'] ?? '';
                $desc = $_POST['description'] ?? '';
                $sort = (int)($_POST['sort_order'] ?? 0);
                $active = isset($_POST['is_active']) ? 1 : 0;
                $credit = mb_substr(trim((string)($_POST['image_credit'] ?? '')), 0, 150);

                $oldData = $id ? $this->parishModel->getHistoryItemById($id) : null;
                $uploadMsg = '';
                $imagePath = $this->handleImageUpload('history_image', 'uploads/history/', 'history_', 5 * 1024 * 1024, $uploadMsg);
                if ($imagePath === null && isset($_POST['preset_image_path'])) {
                    $preset = trim((string)$_POST['preset_image_path']);
                    if ($preset === '__clear__') {
                        $imagePath = '';
                    } elseif ($preset !== '' && (str_starts_with($preset, 'assets/img/history/') || str_starts_with($preset, 'storage/uploads/'))) {
                        $cand = realpath(BASE_PATH . '/' . $preset);
                        $baseHist = realpath(BASE_PATH . '/assets/img/history');
                        $baseUpl  = realpath(BASE_PATH . '/storage/uploads');
                        $inAllowedDir = ($cand !== false && is_file($cand)) && (
                            ($baseHist !== false && str_starts_with($cand, $baseHist . DIRECTORY_SEPARATOR))
                            || ($baseUpl !== false && str_starts_with($cand, $baseUpl . DIRECTORY_SEPARATOR))
                        );
                        if ($inAllowedDir) {
                            $imagePath = $preset;
                        }
                    }
                }

                if ($this->parishModel->saveHistory($id, $year, $title, $desc, $sort, $active, $this->userId, $imagePath, $credit)) {
                    $newData = ['year' => $year, 'title' => $title, 'active' => $active, 'image_path' => $imagePath ?? ($oldData['image_path'] ?? null)];
                    $action = $id ? 'updated' : 'created';
                    AuditLogger::logFromSession($this->conn, $action, 'Records', "History item: $year - $title", $oldData, $newData);
                    $this->flash('success', 'History item saved.' . $uploadMsg);
                } else {
                    $this->flash('error', 'Failed to save history item.');
                }
                break;

            case 'delete_history':
                $id = (int)($_POST['id'] ?? 0);
                $oldData = $this->parishModel->getHistoryItemById($id);
                if ($this->parishModel->deleteHistory($id)) {
                    AuditLogger::logFromSession($this->conn, 'deleted', 'Records', "Deleted history item ID: $id", $oldData, null);
                    $this->flash('success', 'History item deleted.');
                } else {
                    $this->flash('error', 'Failed to delete history item.');
                }
                break;

            case 'update_leadership_intro':
                $intro = $_POST['intro'] ?? '';
                if ($this->parishModel->updateLeadershipIntro($intro, $this->userId)) {
                    $this->flash('success', 'Leadership intro updated.');
                } else {
                    $this->flash('error', 'Failed to update intro.');
                }
                break;

            case 'save_leader':
                $id = (int)($_POST['id'] ?? 0);
                $name = $_POST['name'] ?? '';
                $title = $_POST['title'] ?? '';
                $allowedLeaderTypes = ['bishop', 'parish_priest', 'assistant', 'deacon', 'council', 'sectoral', 'executive', 'coordinator'];
                $rawType = trim((string)($_POST['position_type'] ?? ''));
                if (!in_array($rawType, $allowedLeaderTypes, true)) {
                    $this->flash('error', 'Invalid leadership position type.');
                    break;
                }
                $type = $rawType;
                $subtitle = $_POST['subtitle'] ?? '';
                $sort = (int)($_POST['sort_order'] ?? 0);
                $active = isset($_POST['is_active']) ? 1 : 0;

                $oldData = $id ? $this->parishModel->getLeaderById($id) : null;
                $uploadMsg = '';
                $imagePath = $this->handleImageUpload('leader_image', 'uploads/leaders/', 'leader_', 5 * 1024 * 1024, $uploadMsg);

                if ($this->parishModel->saveLeader($id, $name, $title, $type, $subtitle, $sort, $active, $this->userId, $imagePath)) {
                    $newData = ['name' => $name, 'title' => $title, 'type' => $type, 'active' => $active];
                    $action = $id ? 'updated' : 'created';
                    AuditLogger::logFromSession($this->conn, $action, 'Records', "Parish Leader: $name", $oldData, $newData);
                    $this->flash('success', 'Leader saved.' . $uploadMsg);
                } else {
                    $this->flash('error', 'Failed to save leader.');
                }
                break;

            case 'delete_leader':
                $id = (int)($_POST['id'] ?? 0);
                $oldData = $this->parishModel->getLeaderById($id);
                if ($this->parishModel->deleteLeader($id)) {
                    AuditLogger::logFromSession($this->conn, 'deleted', 'Records', "Deleted parish leader ID: $id", $oldData, null);
                    $this->flash('success', 'Leader deleted.');
                } else {
                    $this->flash('error', 'Failed to delete leader.');
                }
                break;
        }
        $redirectTab = preg_replace('/[^a-z0-9_-]/i', '', (string)($_POST['redirect_tab'] ?? ($_GET['tab'] ?? 'contact'))) ?: 'contact';
        $this->redirect('dashboard.php?section=parish_info&tab=' . $redirectTab);
    }

    /**
     * Provides data arrays directly to the Dashboard view, removing bulk from DashboardController.
     */
    public function getAdminViewData($section) {
        $data = [];
        $page = (int)($_GET['page'] ?? 1);
        $perPage = 30;

        if ($section === 'users') {
            $chapelFilter = $this->resolveScopedChapelFilter();
            $result = $this->userModel->getPaginated($page, $perPage, $chapelFilter);
            $data['users'] = $result['records'];
            $data['total_pages'] = $result['pages'];
            $data['current_page'] = $result['page'];
            $data['total_count'] = $result['total'];
            $data['user_stats'] = $this->userModel->getMemberStats($chapelFilter);
            $data['pending_count'] = $this->userModel->getPendingCount($chapelFilter);
            $data['user_event_counts'] = $this->userModel->getEventStatsByUserIds(array_column($data['users'], 'id'));
            $data['active_priests_list'] = $this->userModel->getPriestsWithPrefs(true);
        } elseif ($section === 'chapels') {
            $chapelFilter = $this->resolveScopedChapelFilter();
            // Include non-password SMTP config fields for Admin editing (chapels.php unsets smtp_pass in modal JSON)
            $data['chapels'] = $this->enrichChapelsWithFiesta($this->chapelModel->getAll($chapelFilter, true));
        } elseif ($section === 'parish_info') {
            $data['contact_info'] = $this->parishModel->getContactInfo();
            $data['mass_schedules'] = $this->parishModel->getMassSchedules(true);
            $data['history_intro'] = $this->parishModel->getHistoryIntro();
            $data['history_items'] = $this->parishModel->getHistoryItems(true);
            $data['leadership_intro'] = $this->parishModel->getLeadershipIntro();
            $data['leaders'] = $this->parishModel->getAllLeaders();
        }
        return $data;
    }

    private function updateProfile()
    {
        try {
            $name = trim($_POST['full_name'] ?? '');
            if (mb_strlen($name) > 100) {
                $name = mb_substr($name, 0, 100);
            }
            if (empty($name)) {
                $me = $this->userModel->getById($this->userId);
                if (is_array($me)) {
                    $name = $me['full_name'] ?? $me['user'] ?? 'User';
                } else {
                    $name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
                }
            }

            $curPwd     = (string)($_POST['current_password'] ?? '');
            $newPwd     = (string)($_POST['new_password'] ?? '');
            $confirmPwd = (string)($_POST['confirm_password'] ?? '');

            $uploadMsg = '';
            $profilePicPath = null;

            if ($newPwd !== '' || $curPwd !== '' || $confirmPwd !== '') {
                if ($newPwd === '') {
                    $this->flash('error', 'Please enter your new password and confirm it.');
                    $this->redirect('dashboard.php?section=my_profile');
                    return;
                }
                $meRow = $this->userModel->getById($this->userId);
                $myUsername = is_array($meRow) ? (string)($meRow['user'] ?? '') : (string)($_SESSION['username'] ?? '');
                require_once __DIR__ . '/../helpers/PasswordPolicy.php';
                $pwErr = PasswordPolicy::validate($newPwd, $myUsername);
                if ($pwErr !== null) {
                    $this->flash('error', $pwErr);
                    $this->redirect('dashboard.php?section=my_profile');
                    return;
                }
                if ($confirmPwd === '' || $confirmPwd !== $newPwd) {
                    $this->flash('error', 'New password and confirmation password do not match.');
                    $this->redirect('dashboard.php?section=my_profile');
                    return;
                }
                $hash = $this->userModel->getMyPasswordHash($this->userId);
                if ($curPwd !== '' && $hash && password_verify($curPwd, $hash)) {
                    if ($newPwd === $curPwd) {
                        $this->flash('error', 'Please choose a new password different from your current password.');
                        $this->redirect(!empty($_SESSION['must_change_password']) ? 'dashboard.php?section=my_profile&notice=must_change_password' : 'dashboard.php?section=my_profile');
                        return;
                    }
                    $profilePicPath = $this->handleImageUpload('profile_pic', 'uploads/profiles/', '', 2 * 1024 * 1024, $uploadMsg);
                    $newHash = password_hash($newPwd, PASSWORD_BCRYPT, ['cost' => 12]);
                    $this->userModel->updateProfileAndPassword($this->userId, $name, $profilePicPath, $newHash);
                    $_SESSION['full_name'] = $name;
                    if ($profilePicPath !== null) {
                        $_SESSION['profile_pic'] = $profilePicPath;
                    }
                    $this->setMustChangePasswordFlag((int)$this->userId, false);
                    $this->invalidatePasswordResetsAndLockout((int)$this->userId, true);
                    unset($_SESSION['must_change_password']);
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_regenerate_id(true);
                    }
                    AuditLogger::logFromSession($this->conn, 'password_changed', 'Auth', "User updated their own password");
                    require_once __DIR__ . '/../models/SystemNotification.php';
                    $notifM = new SystemNotification($this->conn);
                    $notifM->createUnique(
                        (int)$this->userId,
                        'Password Updated',
                        'Your account password was changed from My Profile. If you did not authorize this change, contact the parish office immediately.',
                        'security',
                        (int)$this->userId
                    );
                    if (is_array($meRow) && !empty($meRow['email']) && filter_var($meRow['email'], FILTER_VALIDATE_EMAIL)) {
                        require_once __DIR__ . '/../mail/mailer.php';
                        $chapArg = isset($meRow['chapel_id']) && (int)$meRow['chapel_id'] > 0 ? (int)$meRow['chapel_id'] : null;
                        $alertBody = "<p>Peace be with you, <strong>" . htmlspecialchars($name) . "</strong>.</p>"
                                   . "<p>Your IFI Cathedral Portal password for <strong>@" . htmlspecialchars($myUsername) . "</strong> was updated.</p>"
                                   . "<p>If you did not make this change, contact the Cathedral Parish Office immediately.</p>";
                        @sendChurchEmail($meRow['email'], $name, 'IFI Cathedral — Security Notice: Password Changed', $alertBody, $chapArg);
                    }
                    $this->flash('success', 'Profile and password updated.' . $uploadMsg);
                } else {
                    $this->flash('error', 'Current password is incorrect.');
                }
            } elseif (!empty($_SESSION['must_change_password'])) {
                $this->flash('error', 'Please enter and confirm a new password before continuing.');
            } else {
                $profilePicPath = $this->handleImageUpload('profile_pic', 'uploads/profiles/', '', 2 * 1024 * 1024, $uploadMsg);
                $this->userModel->updateProfile($this->userId, $name, $profilePicPath);
                $_SESSION['full_name'] = $name;
                if ($profilePicPath !== null) {
                    $_SESSION['profile_pic'] = $profilePicPath;
                }
                $this->flash('success', 'Profile updated.' . $uploadMsg);
            }
        } catch (Exception $e) {
            $this->flash('error', 'Update Error: ' . $e->getMessage());
        }

        $this->redirect('dashboard.php?section=my_profile');
    }

    private function setMustChangePasswordFlag(int $targetUserId, bool $required): void {
        require_once __DIR__ . '/AuthController.php';
        $auth = new AuthController($this->conn);
        if (!$auth->supportsMustChangePassword()) {
            return;
        }
        $val = $required ? 1 : 0;
        $stmt = $this->conn->prepare('UPDATE users SET must_change_password = ? WHERE id = ?');
        if ($stmt) {
            $stmt->bind_param('ii', $val, $targetUserId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Invalidate outstanding password reset tokens (and optionally clear DB lockout counters)
     * after a password change, reset, deactivation, or decline.
     */
    private function invalidatePasswordResetsAndLockout(int $targetUserId, bool $clearLock = true): void {
        if ($targetUserId <= 0) {
            return;
        }
        $pr = @$this->conn->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
        if ($pr) {
            $pr->bind_param('i', $targetUserId);
            $pr->execute();
            $pr->close();
        }
        if ($clearLock) {
            $lk = @$this->conn->prepare('UPDATE users SET login_attempts = 0, locked_until = NULL WHERE id = ?');
            if ($lk) {
                $lk->bind_param('i', $targetUserId);
                $lk->execute();
                $lk->close();
            }
        }
    }

    private function handleImageUpload(string $field, string $relativeDir, string $prefix, int $maxBytes, string &$uploadMsg): ?string {
        if (!isset($_FILES[$field])) {
            return null;
        }
        $file = $_FILES[$field];
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $uploadMsg = ' (Upload failed)';
            return null;
        }

        $tmpName = $file['tmp_name'] ?? '';
        if (!is_uploaded_file($tmpName)) {
            $uploadMsg = ' (Invalid upload source)';
            return null;
        }
        if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
            $mb = max(1, (int)round($maxBytes / (1024 * 1024)));
            $uploadMsg = " (Image too large, max {$mb}MB)";
            return null;
        }
        if (!class_exists('finfo')) {
            $uploadMsg = ' (Server MIME inspector unavailable)';
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpName) ?: '';
        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($allowed[$mime]) || @getimagesize($tmpName) === false) {
            $uploadMsg = ' (Invalid image format)';
            return null;
        }

        $ext = $allowed[$mime];
        $bytesLen = ($prefix === '') ? 16 : 8;
        $filename = $prefix . bin2hex(random_bytes($bytesLen)) . '.' . $ext;
        $rel = trim($relativeDir, '/\\') . '/';
        $absDir = BASE_PATH . '/storage/' . $rel;

        if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            $uploadMsg = ' (Upload storage error)';
            return null;
        }

        if (move_uploaded_file($tmpName, $absDir . $filename)) {
            require_once __DIR__ . '/../helpers/MediaStorage.php';
            MediaStorage::storeFile($this->conn, $rel . $filename, $absDir . $filename, $mime);
            return $rel . $filename;
        }

        $uploadMsg = ' (Upload failed)';
        return null;
    }

    /**
     * Pre-enriches a chapels array with a boolean `is_near_fiesta` flag (within 7 days).
     * Moved from DashboardController to AdminController.
     */
    public function enrichChapelsWithFiesta(array $chapels): array
    {
        $today = new DateTime('today');
        foreach ($chapels as &$ch) {
            $ch['is_near_fiesta'] = false;
            $fjson = json_decode($ch['fiestas_json'] ?? '[]', true);
            if (!is_array($fjson)) continue;
            foreach ($fjson as $fj) {
                $fdate = DateTime::createFromFormat('Y-m-d', $fj['date'] ?? '');
                if (!$fdate) $fdate = @date_create(($fj['date'] ?? '') . ' ' . $today->format('Y'));
                if (!$fdate) continue;
                $fdate->setTime(0, 0, 0);
                // If already passed this year, roll to next year
                if ($fdate < $today) $fdate->modify('+1 year');
                $diff = (int) $today->diff($fdate)->format('%r%a');
                if ($diff >= 0 && $diff <= 7) {
                    $ch['is_near_fiesta'] = true;
                    break;
                }
            }
        }
        unset($ch); // Break reference
        return $chapels;
    }

    /**
     * Strip credentials and secret tokens before persisting row snapshots to audit logs.
     */
    private function sanitizeAuditRow(?array $row): ?array {
        if (!is_array($row)) {
            return $row;
        }
        unset(
            $row['password'],
            $row['smtp_pass'],
            $row['smtp_user'],
            $row['email_api_key'],
            $row['backup_email_api_key'],
            $row['email_webhook_secret']
        );
        return $row;
    }
}
