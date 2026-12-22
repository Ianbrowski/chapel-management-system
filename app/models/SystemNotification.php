<?php
/**
 * SystemNotification Model
 * Manages role- and user-targeted in-app notifications with deduplication
 * and strict branch/chapel isolation.
 */
class SystemNotification
{
    private $conn;

    public function __construct($conn)
    {
        $this->conn = $conn;
    }

    /**
     * Create a notification specifically targeted to a user.
     */
    public function create(int $userId, string $title, string $message, string $type = 'event', ?int $referenceId = null): bool
    {
        if ($userId <= 0 || trim($title) === '') {
            return false;
        }

        $stmt = $this->conn->prepare("INSERT INTO system_notifications (user_id, title, message, type, reference_id, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param("isssi", $userId, $title, $message, $type, $referenceId);
        $res = $stmt->execute();
        $stmt->close();

        return $res;
    }

    /**
     * Create a notification while preventing duplicate unread or rapid duplicate entries
     * for the exact same user, title, type, and reference_id.
     */
    public function createUnique(int $userId, string $title, string $message, string $type = 'event', ?int $referenceId = null, int $dedupSeconds = 120): bool
    {
        if ($userId <= 0 || trim($title) === '') {
            return false;
        }

        if ($referenceId !== null) {
            $sql = "SELECT id FROM system_notifications
                     WHERE user_id = ? AND type = ? AND title = ? AND reference_id = ?
                       AND (is_read = 0 OR created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))
                     LIMIT 1";
            $chk = $this->conn->prepare($sql);
            if ($chk) {
                $chk->bind_param("issii", $userId, $type, $title, $referenceId, $dedupSeconds);
                $chk->execute();
                $exists = (bool)$chk->get_result()->fetch_row();
                $chk->close();
                if ($exists) {
                    return true; // Deduplicated cleanly
                }
            }
        } else {
            $sql = "SELECT id FROM system_notifications
                     WHERE user_id = ? AND type = ? AND title = ? AND reference_id IS NULL
                       AND (is_read = 0 OR created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))
                     LIMIT 1";
            $chk = $this->conn->prepare($sql);
            if ($chk) {
                $chk->bind_param("issi", $userId, $type, $title, $dedupSeconds);
                $chk->execute();
                $exists = (bool)$chk->get_result()->fetch_row();
                $chk->close();
                if ($exists) {
                    return true;
                }
            }
        }

        return $this->create($userId, $title, $message, $type, $referenceId);
    }

    /**
     * Send deduplicated notifications to active users matching roles & branch/chapel scope.
     * Enforces branch isolation: Chapel Admin / branch Staff receive notifications ONLY
     * for their own assigned chapel_id.
     */
    public function notifyRoles(?int $chapelId, array $roles, string $title, string $message, string $type = 'event', ?int $referenceId = null, ?int $excludeUserId = null): int
    {
        if (empty($roles) || trim($title) === '') {
            return 0;
        }

        $chapelIdNorm = ($chapelId !== null && (int)$chapelId > 0) ? (int)$chapelId : null;
        $sentCount = 0;
        $targetUserIds = [];

        // SQL-filter active users by matching roles and chapel scope to avoid full-table scans
        $roleList = array_values(array_unique(array_filter(array_map('strval', $roles))));
        if (empty($roleList)) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($roleList), '?'));
        $typesStr = str_repeat('s', count($roleList));
        $params = $roleList;

        $sql = "SELECT id, role, chapel_id FROM users WHERE status = 'active' AND role IN ({$placeholders})";
        $stmtU = $this->conn->prepare($sql);
        if (!$stmtU) {
            return 0;
        }
        $stmtU->bind_param($typesStr, ...$params);
        $stmtU->execute();
        $res = $stmtU->get_result();

        while ($u = $res->fetch_assoc()) {
            $uid = (int)($u['id'] ?? 0);
            $uRole = (string)($u['role'] ?? '');
            $uChapel = isset($u['chapel_id']) && (int)$u['chapel_id'] > 0 ? (int)$u['chapel_id'] : null;

            if ($uid <= 0 || ($excludeUserId !== null && $uid === $excludeUserId)) {
                continue;
            }

            if (in_array($uRole, ['Admin', 'Cathedral Admin'], true)) {
                $targetUserIds[$uid] = true;
            } elseif (in_array($uRole, ['Chapel Admin', 'Staff'], true)) {
                if ($chapelIdNorm !== null) {
                    if ($uChapel === $chapelIdNorm) {
                        $targetUserIds[$uid] = true;
                    }
                } elseif ($uRole === 'Staff' && $uChapel === null) {
                    $targetUserIds[$uid] = true;
                }
            } else {
                if ($chapelIdNorm === null || $uChapel === null || $uChapel === $chapelIdNorm) {
                    $targetUserIds[$uid] = true;
                }
            }
        }
        $stmtU->close();

        $uidList = array_keys($targetUserIds);
        if (empty($uidList)) {
            return 0;
        }

        // Batch-check existing unread or recent duplicates for targeted users in one query
        $existingMap = [];
        $uidIn = implode(',', array_map('intval', $uidList));
        $dedupSeconds = 120;
        if ($referenceId !== null) {
            $dupSql = "SELECT user_id FROM system_notifications
                        WHERE user_id IN ({$uidIn}) AND type = ? AND title = ? AND reference_id = ?
                          AND (is_read = 0 OR created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))";
            $dupSt = $this->conn->prepare($dupSql);
            if ($dupSt) {
                $dupSt->bind_param('ssii', $type, $title, $referenceId, $dedupSeconds);
                $dupSt->execute();
                $dupRes = $dupSt->get_result();
                while ($dr = $dupRes->fetch_assoc()) {
                    $existingMap[(int)$dr['user_id']] = true;
                }
                $dupSt->close();
            }
        } else {
            $dupSql = "SELECT user_id FROM system_notifications
                        WHERE user_id IN ({$uidIn}) AND type = ? AND title = ? AND reference_id IS NULL
                          AND (is_read = 0 OR created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND))";
            $dupSt = $this->conn->prepare($dupSql);
            if ($dupSt) {
                $dupSt->bind_param('ssi', $type, $title, $dedupSeconds);
                $dupSt->execute();
                $dupRes = $dupSt->get_result();
                while ($dr = $dupRes->fetch_assoc()) {
                    $existingMap[(int)$dr['user_id']] = true;
                }
                $dupSt->close();
            }
        }

        $insSt = $this->conn->prepare("INSERT INTO system_notifications (user_id, title, message, type, reference_id, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
        if (!$insSt) {
            return 0;
        }
        $insUid = 0;
        $insSt->bind_param('isssi', $insUid, $title, $message, $type, $referenceId);
        foreach ($uidList as $uid) {
            if (isset($existingMap[(int)$uid])) {
                continue;
            }
            $insUid = (int)$uid;
            if ($insSt->execute()) {
                $sentCount++;
            }
        }
        $insSt->close();

        return $sentCount;
    }

    /**
     * Find an active registered user's ID by email (for member notification routing).
     */
    public function findActiveUserIdByEmail(string $email): ?int
    {
        $clean = strtolower(trim($email));
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = $this->conn->prepare("SELECT id FROM users WHERE email = ? AND status = 'active' LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("s", $clean);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (int)$row['id'] : null;
    }

    /**
     * Retrieve notifications for a specific user.
     */
    public function getByUserId(int $userId, int $limit = 15, int $offset = 0): array
    {
        if ($userId <= 0) {
            return [];
        }

        $stmt = $this->conn->prepare("SELECT id, user_id, title, message, type, reference_id, is_read, created_at FROM system_notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
        if (!$stmt) {
            return [];
        }

        $stmt->bind_param("iii", $userId, $limit, $offset);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * Count total notifications (read + unread) for pagination.
     */
    public function getTotalCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $stmt = $this->conn->prepare("SELECT COUNT(*) AS c FROM system_notifications WHERE user_id = ?");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['c'] ?? 0);
    }

    /**
     * Count unread notifications for a specific user.
     */
    public function getUnreadCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $stmt = $this->conn->prepare("SELECT COUNT(*) AS c FROM system_notifications WHERE user_id = ? AND is_read = 0");
        if (!$stmt) {
            return 0;
        }

        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return (int)($row['c'] ?? 0);
    }

    /**
     * Mark a specific notification as read.
     */
    public function markAsRead(int $id, int $userId): bool
    {
        $stmt = $this->conn->prepare("UPDATE system_notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param("ii", $id, $userId);
        $res = $stmt->execute();
        $stmt->close();

        return $res;
    }

    /**
     * Mark all notifications for a user as read.
     */
    public function markAllAsRead(int $userId): bool
    {
        $stmt = $this->conn->prepare("UPDATE system_notifications SET is_read = 1 WHERE user_id = ?");
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param("i", $userId);
        $res = $stmt->execute();
        $stmt->close();

        return $res;
    }
}
