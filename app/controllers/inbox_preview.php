<?php
/**
 * Inbox & Notification Preview AJAX Endpoint
 * Returns latest system_notifications for all authenticated non-Guest roles,
 * plus scoped public_inquiries for Admin / Cathedral Admin / Chapel Admin / Staff.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../models/Inquiry.php';
require_once __DIR__ . '/../models/SystemNotification.php';
require_once __DIR__ . '/BaseController.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function formatRelativeTime($datetimeStr) {
    if (empty($datetimeStr)) return 'Just now';
    $ts = strtotime($datetimeStr);
    if (!$ts) return 'Recently';
    $diff = time() - $ts;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) {
        $m = floor($diff / 60);
        return $m . 'm ago';
    }
    if ($diff < 86400) {
        $h = floor($diff / 3600);
        return $h . 'h ago';
    }
    if ($diff < 604800) {
        $d = floor($diff / 86400);
        return $d . 'd ago';
    }
    return date('M j', $ts);
}

function getInquiryVisuals($type, $cat) {
    $type = strtolower(trim($type));
    $cat = strtolower(trim($cat));
    if (strpos($type, 'cert') !== false) {
        return ['icon' => 'fa-file-invoice', 'class' => 'inbox-icon-cert'];
    }
    if (strpos($type, 'merch') !== false) {
        return ['icon' => 'fa-store', 'class' => 'inbox-icon-merch'];
    }
    if (strpos($type, 'event') !== false || strpos($cat, 'mass') !== false) {
        return ['icon' => 'fa-calendar-day', 'class' => 'inbox-icon-event'];
    }
    if (in_array($cat, ['baptism', 'wedding', 'funeral', 'confirmation'])) {
        return ['icon' => 'fa-hands-praying', 'class' => 'inbox-icon-sacrament'];
    }
    return ['icon' => 'fa-circle-question', 'class' => 'inbox-icon-general'];
}

function mapSystemNotificationItem(array $n, string $role): array {
    $type = strtolower(trim((string)($n['type'] ?? 'event')));
    $icon = 'fa-bell';
    $iconClass = 'inbox-icon-event';
    if (strpos($type, 'cert') !== false) {
        $icon = 'fa-file-invoice';
        $iconClass = 'inbox-icon-cert';
    } elseif (strpos($type, 'security') !== false) {
        $icon = 'fa-shield-halved';
        $iconClass = 'inbox-icon-general';
    } elseif (strpos($type, 'account') !== false) {
        $icon = 'fa-user-check';
        $iconClass = 'inbox-icon-cert';
    } elseif (strpos($type, 'merch') !== false || strpos($type, 'inquiry') !== false) {
        $icon = 'fa-inbox';
        $iconClass = 'inbox-icon-merch';
    } elseif (strpos($type, 'approved') !== false) {
        $icon = 'fa-circle-check';
        $iconClass = 'inbox-icon-cert';
    } elseif (strpos($type, 'rejected') !== false) {
        $icon = 'fa-circle-xmark';
        $iconClass = 'inbox-icon-general';
    }

    $refId = !empty($n['reference_id']) ? (int)$n['reference_id'] : 0;
    $isStaffAdmin = in_array($role, ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff'], true);

    if ($type === 'security') {
        $targetSection = 'my_profile';
        $targetUrl = 'dashboard.php?section=my_profile';
    } elseif ($type === 'account') {
        $targetSection = $isStaffAdmin ? 'users' : 'my_profile';
        $targetUrl = 'dashboard.php?section=' . $targetSection;
    } elseif (strpos($type, 'cert') !== false) {
        $targetSection = 'request_certificate';
        $targetUrl = 'dashboard.php?section=request_certificate';
    } elseif ($type === 'inquiry') {
        $targetSection = 'public_inquiries';
        $targetUrl = $refId > 0 ? ('dashboard.php?section=public_inquiries&inq_id=' . $refId) : 'dashboard.php?section=public_inquiries';
    } elseif ($type === 'payment_recorded') {
        $targetSection = 'request_event';
        $targetUrl = 'dashboard.php?section=request_event';
    } elseif ($type === 'merch') {
        $targetSection = $isStaffAdmin ? 'public_inquiries' : 'merchandise';
        $targetUrl = 'dashboard.php?section=' . $targetSection;
    } elseif (strpos($type, 'submitted') !== false) {
        $targetSection = $isStaffAdmin ? 'event_requests' : 'request_event';
        $targetUrl = 'dashboard.php?section=' . $targetSection;
    } elseif (strpos($type, 'rejected') !== false) {
        $targetSection = $isStaffAdmin ? 'event_requests' : 'request_event';
        $targetUrl = 'dashboard.php?section=' . $targetSection;
    } elseif (strpos($type, 'event') !== false || strpos($type, 'approved') !== false) {
        $targetSection = 'events';
        $targetUrl = $refId > 0 ? ('dashboard.php?section=events&event_id=' . $refId) : 'dashboard.php?section=events';
    } else {
        $targetSection = 'events';
        $targetUrl = 'dashboard.php?section=events';
    }

    $isUnread = empty($n['is_read']);
    return [
        'id'             => (int)$n['id'],
        'item_kind'      => 'notification',
        'reference_id'   => $refId,
        'name'           => (string)($n['title'] ?? 'System Notice'),
        'email'          => '',
        'request_type'   => ucfirst($type ?: 'Notice'),
        'category'       => 'Notification',
        'chapel_name'    => defined('PARISH_NAME') ? PARISH_NAME : 'Parish Office',
        'snippet'        => (string)($n['message'] ?? ''),
        'status'         => $isUnread ? 'New' : 'Read',
        'is_pending'     => $isUnread,
        'is_unread'      => $isUnread,
        'created_at'     => $n['created_at'] ?? '',
        'created_ts'     => !empty($n['created_at']) ? (int)strtotime((string)$n['created_at']) : 0,
        'time_ago'       => formatRelativeTime($n['created_at'] ?? ''),
        'icon'           => $icon,
        'icon_class'     => $iconClass,
        'target_section' => $targetSection,
        'target_url'     => $targetUrl
    ];
}

if (empty($_SESSION['user_id']) || (($_SESSION['role'] ?? '') === 'Guest')) {
    header('Content-Type: application/json', true, 401);
    echo json_encode([
        'success'       => false,
        'error'         => 'Unauthenticated',
        'pending_count' => 0,
        'total'         => 0,
        'items'         => []
    ]);
    exit();
}

try {
    $base = new BaseController($conn, true, true);
    $perms = $base->getPermissions();
    $role = $base->getRole();
    $chapelId = $base->getChapelId();
    $userId = (int)$_SESSION['user_id'];

    $isMember = ($role === 'Member');
    $canManageInquiries = (bool)($perms['can_manage_inquiries'] ?? false);
    $isNotifOnly = ($isMember || !$canManageInquiries);

    if ($role === 'Guest' || $userId <= 0) {
        header('Content-Type: application/json', true, 403);
        echo json_encode([
            'success'       => false,
            'error'         => 'Forbidden',
            'pending_count' => 0,
            'total'         => 0,
            'items'         => []
        ]);
        exit();
    }

    if (($_REQUEST['action'] ?? '') !== 'mark_read' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $notifModel = new SystemNotification($conn);

    // Action: Mark notification or inbox item as read (POST + CSRF required)
    if (($_REQUEST['action'] ?? '') === 'mark_read') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Content-Type: application/json', true, 405);
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            exit();
        }
        $csrfToken = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!$base->validateCsrf($csrfToken)) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'error' => 'Invalid security token']);
            exit();
        }

        $notifId  = (int)($_POST['id'] ?? ($_GET['id'] ?? 0));
        $itemKind = trim((string)($_POST['item_kind'] ?? ''));

        if ($notifId > 0) {
            if ($itemKind === 'notification' || $isNotifOnly) {
                $notifModel->markAsRead($notifId, $userId);
            } else {
                if (!isset($_SESSION['inbox_seen_ids']) || !is_array($_SESSION['inbox_seen_ids'])) {
                    $_SESSION['inbox_seen_ids'] = [];
                }
                if (!in_array($notifId, $_SESSION['inbox_seen_ids'], true)) {
                    $_SESSION['inbox_seen_ids'][] = $notifId;
                }
            }
        } else {
            // Mark ALL notifications read in DB
            $notifModel->markAllAsRead($userId);

            // Also mark listed inquiries seen in session for staff/admin
            if ($canManageInquiries) {
                if (!isset($_SESSION['inbox_seen_ids']) || !is_array($_SESSION['inbox_seen_ids'])) {
                    $_SESSION['inbox_seen_ids'] = [];
                }
                $idsRaw = $_POST['ids'] ?? '';
                if ($idsRaw !== '') {
                    foreach (explode(',', (string)$idsRaw) as $rawId) {
                        $iid = (int)trim($rawId);
                        if ($iid > 0 && !in_array($iid, $_SESSION['inbox_seen_ids'], true)) {
                            $_SESSION['inbox_seen_ids'][] = $iid;
                        }
                    }
                } else {
                    $chapelFilterTmp = in_array($role, ['Admin', 'Cathedral Admin'], true)
                        ? null
                        : (!empty($chapelId) && (int)$chapelId > 0 ? (int)$chapelId : ($role === 'Chapel Admin' ? -1 : 'cathedral'));
                    $inqTmp = new Inquiry($conn);
                    $resTmp = $inqTmp->getAll(['chapel_id' => $chapelFilterTmp, 'sort' => 'date_desc'], 1, 25);
                    foreach (($resTmp['records'] ?? []) as $rowTmp) {
                        $iid = (int)$rowTmp['inquiry_id'];
                        if ($iid > 0 && !in_array($iid, $_SESSION['inbox_seen_ids'], true)) {
                            $_SESSION['inbox_seen_ids'][] = $iid;
                        }
                    }
                }
            }
        }

        $remainingUnread = $notifModel->getUnreadCount($userId);
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'unread_count' => $remainingUnread]);
        exit();
    }

    // Load persisted user notifications for ALL non-Guest roles
    $notifications = $notifModel->getByUserId($userId, 15);
    $sysUnread = $notifModel->getUnreadCount($userId);
    $items = [];
    foreach ($notifications as $n) {
        $items[] = mapSystemNotificationItem($n, $role);
    }

    $pendingInqCount = 0;
    $unreadInqCount = 0;
    if ($canManageInquiries) {
        $inquiryModel = new Inquiry($conn);
        if (in_array($role, ['Admin', 'Cathedral Admin'], true)) {
            $chapelFilter = null;
        } elseif (!empty($chapelId) && (int)$chapelId > 0) {
            $chapelFilter = (int)$chapelId;
        } elseif ($role === 'Chapel Admin') {
            $chapelFilter = -1;
        } else {
            $chapelFilter = 'cathedral';
        }
        $res = $inquiryModel->getAll(['chapel_id' => $chapelFilter, 'sort' => 'date_desc'], 1, 10);
        $records = $res['records'] ?? [];
        $pendingInqCount = $inquiryModel->getActiveCount($chapelFilter);
        $seenIds = isset($_SESSION['inbox_seen_ids']) && is_array($_SESSION['inbox_seen_ids']) ? $_SESSION['inbox_seen_ids'] : [];

        foreach ($records as $row) {
            $visuals = getInquiryVisuals((string)($row['request_type'] ?? ''), (string)($row['service_category'] ?? ''));
            $status = $row['status'] ?: 'Pending';
            $isPending = ($status === 'Pending');
            $inqId = (int)$row['inquiry_id'];
            $isUnread = $isPending && !in_array($inqId, $seenIds, true);
            if ($isUnread) {
                $unreadInqCount++;
            }

            $rawDetails = strip_tags((string)($row['details'] ?? ''));
            $snippet = mb_strimwidth($rawDetails, 0, 75, '...');
            if (empty($snippet)) {
                $snippet = 'No additional notes provided.';
            }

            $items[] = [
                'id'           => $inqId,
                'item_kind'    => 'inquiry',
                'name'         => (string)($row['full_name'] ?? 'Parishioner'),
                'email'        => (string)($row['email'] ?? ''),
                'request_type' => (string)($row['request_type'] ?? 'General Inquiry'),
                'category'     => (string)($row['service_category'] ?? 'Inquiry'),
                'chapel_name'  => (string)($row['chapel_name'] ?? ''),
                'snippet'      => (string)$snippet,
                'status'       => (string)$status,
                'is_pending'   => $isPending,
                'is_unread'    => $isUnread,
                'created_at'   => $row['created_at'] ?? '',
                'created_ts'   => !empty($row['created_at']) ? (int)strtotime((string)$row['created_at']) : 0,
                'time_ago'     => formatRelativeTime($row['created_at'] ?? ''),
                'icon'         => $visuals['icon'],
                'icon_class'   => $visuals['class'],
            ];
        }

        usort($items, static fn(array $a, array $b): int => ($b['created_ts'] ?? 0) <=> ($a['created_ts'] ?? 0));
        $items = array_slice($items, 0, 20);
    }

    $totalUnread = $sysUnread + ($canManageInquiries ? $unreadInqCount : 0);
    $totalBadge  = $sysUnread + ($canManageInquiries ? $pendingInqCount : 0);

    header('Content-Type: application/json');
    echo json_encode([
        'success'              => true,
        'is_member'            => $isNotifOnly,
        'can_manage_inquiries' => $canManageInquiries,
        'total'                => count($items),
        'pending_count'        => (int)$totalBadge,
        'unread_count'         => (int)$totalUnread,
        'notifications_unread' => (int)$sysUnread,
        'inquiries_pending'    => (int)$pendingInqCount,
        'items'                => $items,
        'timestamp'            => date('H:i:s')
    ]);
} catch (Throwable $e) {
    header('Content-Type: application/json', true, 500);
    echo json_encode([
        'success'       => false,
        'error'         => 'Server error',
        'pending_count' => 0,
        'total'         => 0,
        'items'         => []
    ]);
}
