<?php
class SacramentalCertificateService
{
    private mysqli $conn;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
    }

    public function logCertificateIssuance(int $recordId, string $issuedTo, string $purpose, int $issuedBy, callable $auditLogger): int|false
    {
        $this->conn->begin_transaction();
        try {
            $certNo = $this->generateCertNo($recordId);
            $issuedByVal = ($issuedBy > 0) ? $issuedBy : null;

            $stmt = $this->conn->prepare(
                "INSERT INTO certificate_issuances (record_id, issued_to, purpose, issued_by, certificate_no)
                 VALUES (?,?,?,?,?)"
            );
            if (!$stmt) {
                $this->conn->rollback();
                return false;
            }
            $stmt->bind_param('issis', $recordId, $issuedTo, $purpose, $issuedByVal, $certNo);
            $ok = $stmt->execute();
            $issuanceId = $ok ? (int) $this->conn->insert_id : false;
            $stmt->close();

            if (!$ok) {
                $this->conn->rollback();
                return false;
            }

            $this->conn->commit();
            $auditLogger($recordId, 'printed', $issuedBy, null, ['issued_to' => $issuedTo, 'cert_no' => $certNo]);
            return $issuanceId;
        } catch (Throwable $e) {
            $this->conn->rollback();
            return false;
        }
    }

    public function getCertificateHistory(int $recordId): array
    {
        $sql = "SELECT ci.*, u.user AS issued_by_name
                FROM certificate_issuances ci
                LEFT JOIN users u ON u.id = ci.issued_by
                WHERE ci.record_id = ?
                ORDER BY ci.issued_at DESC";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param('i', $recordId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $stmt->close();
        return $rows;
    }

    private function generateCertNo(int $recordId): string
    {
        $prefixPattern = 'CERT-' . $recordId . '-%';
        $stmt = $this->conn->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(certificate_no, '-', -1) AS UNSIGNED)), 0) + 1 AS nxt FROM certificate_issuances WHERE record_id = ? OR certificate_no LIKE ? FOR UPDATE");
        $next = 1;
        if ($stmt) {
            $stmt->bind_param('is', $recordId, $prefixPattern);
            $stmt->execute();
            $next = (int)($stmt->get_result()->fetch_assoc()['nxt'] ?? 1);
            $stmt->close();
        }
        return 'CERT-' . $recordId . '-' . sprintf('%03d', max(1, $next));
    }
}
