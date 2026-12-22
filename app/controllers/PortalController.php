<?php
require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../models/Inquiry.php';

/**
 * PortalController — Handles public-facing landing pages and service requests.
 * Eliminates the 'public_requests.php' monolith.
 */
class PortalController extends BaseController {
    private $inquiryModel;

    public function __construct($conn) {
        // Public pages don't require authentication
        parent::__construct($conn, false);
        $this->inquiryModel = new Inquiry($this->conn);
        require_once __DIR__ . '/../models/Chapel.php';
        $this->chapelModel = new Chapel($this->conn);
    }

    /**
     * Entry point for public request processing and rendering.
     */
    public function handlePortalRequest() {
        $flash = $_SESSION['portal_flash'] ?? null;
        $flash_type = $_SESSION['portal_flash_type'] ?? 'success';
        unset($_SESSION['portal_flash'], $_SESSION['portal_flash_type']);

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $res = $this->submitRequest();
            $_SESSION['portal_flash'] = $res['message'];
            $_SESSION['portal_flash_type'] = $res['type'];
            
            $allowedTargets = ['public_requests.php', 'portal_request.php', 'request.php', 'index.php'];
            $selfName = basename((string)($_SERVER['PHP_SELF'] ?? 'public_requests.php'));
            $target = in_array($selfName, $allowedTargets, true) ? $selfName : 'public_requests.php';
            header("Location: " . $target);
            exit();
        }

        // Prepare View Data
        $is_logged_in = !empty($_SESSION['user_id']) && (($_SESSION['role'] ?? '') !== 'Guest');
        $portal_member = ['full_name' => '', 'email' => '', 'phone' => ''];
        if ($is_logged_in) {
            $uSt = $this->conn->prepare("SELECT full_name, user, email, phone, status FROM users WHERE id = ? LIMIT 1");
            if ($uSt) {
                $uid = (int)$_SESSION['user_id'];
                $uSt->bind_param('i', $uid);
                $uSt->execute();
                if ($uRow = $uSt->get_result()->fetch_assoc()) {
                    $portal_member = [
                        'full_name' => (string)($uRow['full_name'] ?: $uRow['user'] ?: ''),
                        'email'     => (string)($uRow['email'] ?? ''),
                        'phone'     => (string)($uRow['phone'] ?? ''),
                        'status'    => (string)($uRow['status'] ?? 'active'),
                    ];
                }
                $uSt->close();
            }
        }
        $csrf = $this->generateCsrf(); // Ensure CSRF protection even for public forms
        $chapels = $this->chapelModel->getAll(null, false, true);
        
        include BASE_PATH . '/views/pages/portal_request.php';
    }

    public function apiSubmitRequest() {
        return $this->submitRequest();
    }

    private function submitRequest() {
        if (!$this->validateCsrf($_POST['csrf'] ?? null)) {
            return ['type' => 'error', 'message' => 'Security token expired. Please refresh the page and try again.'];
        }

        $action  = $_POST['action'] ?? '';
        $name    = trim($_POST['full_name'] ?? '');
        $email   = mb_strtolower(trim($_POST['email'] ?? ''));
        $phone   = trim($_POST['phone'] ?? '');
        $type    = $_POST['request_type'] ?? '';
        $category = $_POST['service_category'] ?? '';
        $target_date = $_POST['target_date'] ?? null;
        $chapel_id   = (int)($_POST['target_chapel'] ?? 0);
        $details = trim($_POST['details'] ?? '');
        $chapel_id = $chapel_id > 0 ? $chapel_id : null;

        // Enforce registered & verified member account before ANY reservation submission
        $sessUid  = (int)($_SESSION['user_id'] ?? 0);
        $sessRole = (string)($_SESSION['role'] ?? '');
        $isReservationRequest = ($action === 'reserve_merch') || in_array($type, ['Certificate', 'Event Inquiry', 'Merchandise'], true);

        $authUser = null;
        if ($sessUid > 0 && $sessRole !== 'Guest') {
            $uSt = $this->conn->prepare("SELECT id, user, full_name, email, phone, role, status FROM users WHERE id = ? LIMIT 1");
            if ($uSt) {
                $uSt->bind_param('i', $sessUid);
                $uSt->execute();
                $authUser = $uSt->get_result()->fetch_assoc() ?: null;
                $uSt->close();
            }
        }

        require_once __DIR__ . '/../helpers/RateLimiter.php';
        $ip = RateLimiter::getClientIp();
        $rateKey = $authUser ? ('portal_submit:user_' . (int)$authUser['id']) : ('portal_submit:' . $ip);

        if (RateLimiter::tooManyAttempts($rateKey, 5, 300)) {
            $waitMins = max(1, (int)ceil(RateLimiter::availableIn($rateKey, 300) / 60));
            return ['type' => 'error', 'message' => "Too many submissions. Please wait $waitMins minute(s) before submitting again."];
        }

        // Spam Prevention: Rate Limiting (60-second session cooldown)
        $lastSubmit = $_SESSION['portal_last_submit'] ?? 0;
        if (time() - $lastSubmit < 60) {
            $remaining = 60 - (time() - $lastSubmit);
            return ['type' => 'error', 'message' => "Too many requests. Please wait {$remaining} seconds before submitting another one."];
        }
        RateLimiter::hit($rateKey, 300);

        if ($isReservationRequest) {
            if (!$authUser) {
                return ['type' => 'error', 'message' => 'A verified parish Member account is required before making a reservation. Please register as a Member (register.php) or sign in first.'];
            }
            $uStatus = strtolower(trim((string)($authUser['status'] ?? 'active')));
            if ($uStatus === 'pending') {
                return ['type' => 'error', 'message' => 'Your member registration is still awaiting Parish Office verification. Reservations unlock once approved.'];
            }
            if ($uStatus !== 'active') {
                return ['type' => 'error', 'message' => 'Your account is currently inactive and cannot submit reservations. Please contact the Parish Office.'];
            }
        }

        // Bind authenticated Member submissions to their verified identity to prevent spoofing
        if ($authUser && ($authUser['role'] ?? '') === 'Member') {
            $verifiedEmail = mb_strtolower(trim((string)($authUser['email'] ?? '')));
            if ($verifiedEmail === '' || !filter_var($verifiedEmail, FILTER_VALIDATE_EMAIL)) {
                return ['type' => 'error', 'message' => 'Your Member account does not have a verified email address. Please add a valid email in My Profile before submitting a request.'];
            }
            $email = $verifiedEmail;
            if ($name === '') {
                $name = trim((string)($authUser['full_name'] ?: $authUser['user'] ?: 'Member'));
            }
            if ($phone === '' && !empty($authUser['phone'])) {
                $phone = (string)$authUser['phone'];
            }
        }

        $merchItemId    = null;
        $merchQty       = null;
        $isMerchRequest = ($action === 'reserve_merch' || $type === 'Merchandise');

        // Handle Specialized Merchandise Reservation
        if ($isMerchRequest) {
            $rawQty  = (int)($_POST['quantity'] ?? 1);
            $itemId  = (int)($_POST['item_id'] ?? 0);
            if ($itemId <= 0 || $rawQty < 1) {
                return ['type' => 'error', 'message' => 'Please select a valid item and quantity.'];
            }
            if ($rawQty > 50) {
                return ['type' => 'error', 'message' => 'Online reservations are limited to 50 units per request. Please contact the parish office for bulk orders.'];
            }

            require_once __DIR__ . '/../models/Merchandise.php';
            $merchM = new Merchandise($this->conn);
            $item   = $merchM->getItem($itemId);
            if (!$item) {
                return ['type' => 'error', 'message' => 'The selected merchandise item is no longer available.'];
            }
            $physicalStock  = (int)($item['stock_quantity'] ?? 0);
            $openReserved   = $this->inquiryModel->getOpenMerchReservedQty($itemId);
            $availableStock = max(0, $physicalStock - $openReserved);
            if ($availableStock <= 0) {
                return ['type' => 'error', 'message' => '"' . $item['name'] . '" currently has no unreserved stock available.'];
            }
            if ($rawQty > $availableStock) {
                return ['type' => 'error', 'message' => 'Only ' . $availableStock . ' unreserved unit(s) of "' . $item['name'] . '" are currently available.'];
            }

            $itemName    = (string)$item['name'];
            $merchItemId = (int)$item['id'];
            $merchQty    = $rawQty;
            $type        = 'Merchandise';
            $category    = 'Reservation';
            $details     = "Reservation for {$itemName} x {$merchQty}. (Item ID: {$merchItemId})";
        }

        // 1. Basic Required Fields
        if (!$name || !$email || !$type || !$details) {
            return ['type' => 'error', 'message' => 'Please fill in all required fields.'];
        }

        // 2. Data Integrity: Email Format
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['type' => 'error', 'message' => 'The email address provided is invalid.'];
        }

        // 3. Data Integrity: Type Whitelist
        $allowedTypes = ['Certificate', 'Event Inquiry', 'Merchandise', 'Other'];
        if (!in_array($type, $allowedTypes, true)) {
            return ['type' => 'error', 'message' => 'Invalid request type selected.'];
        }

        // 4. Data Integrity: Length Constraints (Backend Safety)
        if (strlen($name) > 100) $name = substr($name, 0, 100);
        if (strlen($details) > 2000) $details = substr($details, 0, 2000);
        
        // 5. Phone Sanitization
        $phone = preg_replace('/[^0-9+]/', '', $phone);
        if (strlen($phone) > 15) $phone = substr($phone, 0, 15);

        // Spam Prevention: 1 open Merchandise reservation per email; 5 max for other public inquiries
        if ($isMerchRequest) {
            if ($this->inquiryModel->hasOpenMerchOrderByEmail($email)) {
                return ['type' => 'error', 'message' => 'You already have an active item reservation under this email. Please wait for the parish office to process it before placing another.'];
            }
        } else {
            $pendingCount = $this->inquiryModel->getCountByEmailAndStatus($email, 'Pending');
            if ($pendingCount >= 5) {
                return ['type' => 'error', 'message' => 'You already have several pending requests in our queue. Please wait for us to process them before sending more.'];
            }
        }

        // Human Error: Don't allow target dates in the past
        if ($target_date && strtotime($target_date) < strtotime(date('Y-m-d'))) {
            return ['type' => 'error', 'message' => 'The target date cannot be in the past. Please select a future date.'];
        }

        if ($chapel_id !== null && !$this->chapelExists($chapel_id)) {
            return ['type' => 'error', 'message' => 'Please select a valid chapel location.'];
        }
        $originalChapelId = $chapel_id;
        if ($isMerchRequest && $chapel_id !== null) {
            // Merchandise fulfillment is centralized at Main Cathedral; preserve pickup preference in details
            $details .= " Pickup Chapel ID: {$chapel_id}.";
            $chapel_id = null;
        }

        // Duplicate Check: Prevent exact same request within 5 minutes (accidental double-click/refresh)
        $lastRequest = $_SESSION['portal_last_data'] ?? [];
        if (!empty($lastRequest) && 
            $lastRequest['email'] === $email && 
            $lastRequest['category'] === $category && 
            $lastRequest['date'] === $target_date &&
            (time() - ($lastRequest['time'] ?? 0) < 300)) {
            return ['type' => 'error', 'message' => 'It looks like you just submitted this same request a moment ago. Please check your email for the confirmation.'];
        }

        // Save to DB
        $success = $this->inquiryModel->create($name, $email, $phone, $type, $category, $details, $target_date, $chapel_id, $merchItemId, $merchQty);

        if ($success) {
            $newInqId = (int)$this->conn->insert_id;
            $_SESSION['portal_last_submit'] = time();
            $_SESSION['portal_last_data'] = [
                'email' => $email,
                'category' => $category,
                'date' => $target_date,
                'time' => time()
            ];

            require_once BASE_PATH . '/app/models/SystemNotification.php';
            $notifM = new SystemNotification($this->conn);
            $notifScopeChapel = ($type === 'Merchandise') ? null : $chapel_id;
            $notifTitle = ($type === 'Merchandise')
                ? 'New Merchandise Reservation'
                : ($type === 'Other' ? 'New Parish Inquiry' : "New {$type} Request");
            $notifM->notifyRoles(
                $notifScopeChapel,
                ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff'],
                $notifTitle,
                "{$name} submitted a {$type} request" . ($category ? " ({$category})" : '') . ".",
                'inquiry',
                $newInqId ?: null,
                $authUser ? (int)$authUser['id'] : null
            );
            if ($authUser) {
                $notifM->createUnique(
                    (int)$authUser['id'],
                    "{$type} Request Received",
                    "Your {$type} submission has been queued for Parish Office review.",
                    'inquiry',
                    $newInqId ?: null
                );
            }
            
            // Automated Acknowledgment
            require_once BASE_PATH . '/app/mail/InquiryMailer.php';
            InquiryMailer::sendAcknowledgment($email, $name, $category);

            return ['type' => 'success', 'message' => 'Your request has been submitted successfully. Our office staff will review it and contact you shortly.'];
        }

        return ['type' => 'error', 'message' => 'Error submitting request. Please try again later.'];
    }

    private function chapelExists(int $chapelId): bool {
        $stmt = $this->conn->prepare("SELECT 1 FROM chapels WHERE chapel_id = ? AND COALESCE(status, 'Active') = 'Active' LIMIT 1");
        if (!$stmt) return false;
        $stmt->bind_param('i', $chapelId);
        $stmt->execute();
        $exists = (bool)$stmt->get_result()->fetch_row();
        $stmt->close();
        return $exists;
    }
}
