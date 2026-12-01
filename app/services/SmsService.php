<?php

/**
 * SmsService
 *
 * Handles automated SMS notifications.
 * Defaults to mock mode and can be switched to a PH provider such as Semaphore.
 */
class SmsService
{
    private static string $lastError = '';
    private static string $lastProvider = '';

    public static function getLastError(): string
    {
        return self::$lastError;
    }

    public static function getLastProvider(): string
    {
        return self::$lastProvider;
    }

    private static function getLogPath(): string
    {
        return (defined('BASE_PATH') ? BASE_PATH : (__DIR__ . '/../..')) . '/storage/logs/sms_preview.log';
    }

    /**
     * Generic send method
     */
    public static function send(string $to, string $message): bool
    {
        self::$lastError = '';
        $provider = strtolower(trim((string) self::getConfig('sms_provider', 'mock')));
        self::$lastProvider = $provider;

        if (trim($to) === '') {
            self::$lastError = 'No recipient phone number provided.';
            return false;
        }

        $normalizedNumber = self::normalizePhoneNumber($to);
        if ($normalizedNumber === '') {
            self::$lastError = 'Invalid recipient phone number format.';
            return false;
        }

        if ($provider === 'semaphore') {
            return self::sendViaSemaphore($normalizedNumber, $message);
        }

        if ($provider === 'iprog_tech') {
            return self::sendViaIprogTech($normalizedNumber, $message);
        }

        $timestamp = date('Y-m-d H:i:s');
        $logEntry = "[{$timestamp}] TO: {$normalizedNumber}\nMESSAGE: \"{$message}\"\nSTATUS: MOCK_SENT\nPROVIDER: {$provider}\n" . str_repeat('-', 40) . "\n";

        $dir = dirname(self::getLogPath());
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $ok = file_put_contents(self::getLogPath(), $logEntry, FILE_APPEND) !== false;
        if (!$ok) {
            self::$lastError = 'Failed to write SMS preview log.';
        }
        return $ok;
    }

    /**
     * Notify user that a pending event or certificate request was received.
     */
    public static function sendEventReceived(mysqli $conn, int $eventId, bool $isCert = false): bool
    {
        self::$lastError = '';
        $event = self::fetchEvent($conn, $eventId);
        $phone = $event ? self::resolveSmsRecipientPhone($event) : '';
        if (!$event || $phone === '') {
            self::$lastError = 'No requester phone number on event.';
            return false;
        }

        $name = self::resolveSmsRecipientName($event);
        $title = $event['title'];
        $date = $isCert
            ? date('M d, Y', strtotime($event['start_time']))
            : date('M d, Y @ h:i A', strtotime($event['start_time']));
        $noun = $isCert ? 'certificate application' : 'event request';

        $msg = "Hi {$name}! We received your {$noun} '{$title}' ({$date}). You will be notified once the Parish Office reviews it.";

        return self::send($phone, $msg);
    }

    /**
     * Notify user of Event Approval
     */
    public static function sendEventApproved(mysqli $conn, int $eventId, string $pastorName = ''): bool
    {
        self::$lastError = '';
        $event = self::fetchEvent($conn, $eventId);
        $phone = $event ? self::resolveSmsRecipientPhone($event) : '';
        if (!$event || $phone === '') {
            self::$lastError = 'No requester phone number on event.';
            return false;
        }

        $name = self::resolveSmsRecipientName($event);
        $title = $event['title'];
        $date = date('M d, Y @ h:i A', strtotime($event['start_time']));
        
        $msg = "Hi {$name}! Great news, your request for '{$title}' on {$date} has been APPROVED by the Cathedral Admin. See you there!";
        
        return self::send($phone, $msg);
    }

    /**
     * Notify user of Event Rejection
     */
    public static function sendEventRejected(mysqli $conn, int $eventId, string $reason = ''): bool
    {
        self::$lastError = '';
        $event = self::fetchEvent($conn, $eventId);
        $phone = $event ? self::resolveSmsRecipientPhone($event) : '';
        if (!$event || $phone === '') {
            self::$lastError = 'No requester phone number on event.';
            return false;
        }

        $name = self::resolveSmsRecipientName($event);
        $title = $event['title'];
        $reasonText = $reason ? " Reason: {$reason}" : "";

        $msg = "Hello {$name}. Regretfully, your request for '{$title}' was NOT approved at this time.{$reasonText} Please contact the office for details.";

        return self::send($phone, $msg);
    }

    /**
     * Notify user of Document Pickup
     */
    public static function sendPickupNotice(string $phone, string $name, string $docType): bool
    {
        $msg = "Hi {$name}! Your requested {$docType} is now ready for pickup at the Parish Office. Please bring your valid ID.";
        return self::send($phone, $msg);
    }

    /**
     * Notify requester that their public inquiry has been updated.
     */
    public static function sendInquiryUpdated(mysqli $conn, int $inquiryId, string $status): bool
    {
        self::$lastError = '';
        $stmt = $conn->prepare("SELECT full_name, phone, service_category FROM public_inquiries WHERE inquiry_id = ? LIMIT 1");
        if (!$stmt) {
            self::$lastError = 'Failed to load inquiry phone record.';
            return false;
        }
        $stmt->bind_param('i', $inquiryId);
        $stmt->execute();
        $inq = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$inq || empty($inq['phone'])) {
            self::$lastError = 'No phone number on inquiry.';
            return false;
        }

        $name = trim($inq['full_name'] ?: 'Parishioner');
        $cat = $inq['service_category'] ?: 'request';
        $statusLabel = strtoupper($status);

        $msg = "Hi {$name}! Your {$cat} inquiry at our Parish Office is now {$statusLabel}. Thank you!";
        
        return self::send($inq['phone'], $msg);
    }

    private static function resolveSmsRecipientPhone(array $event): string
    {
        $phone = trim((string)($event['requester_phone'] ?? ''));
        if ($phone !== '') {
            return $phone;
        }
        $staffRoles = ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff'];
        $isStaffEncoded = in_array((string)($event['role'] ?? ''), $staffRoles, true);
        if (!$isStaffEncoded && !empty($event['user_phone'])) {
            return trim((string)$event['user_phone']);
        }
        return '';
    }

    private static function resolveSmsRecipientName(array $event): string
    {
        $staffRoles = ['Admin', 'Cathedral Admin', 'Chapel Admin', 'Staff'];
        $isStaffEncoded = in_array((string)($event['role'] ?? ''), $staffRoles, true);

        if (!empty($event['requester_name'])) {
            return trim((string)$event['requester_name']);
        }
        if (!empty($event['cert_person_name'])) {
            return trim((string)$event['cert_person_name']);
        }
        if (!$isStaffEncoded && !empty($event['account_name'])) {
            return trim((string)$event['account_name']);
        }
        return 'Parishioner';
    }

    private static function fetchEvent(mysqli $conn, int $eventId): ?array
    {
        $stmt = $conn->prepare(
            "SELECT e.*,
                    u.role,
                    u.phone AS user_phone,
                    COALESCE(NULLIF(u.full_name, ''), u.user) AS account_name
             FROM events e
             LEFT JOIN users u ON u.id = e.requested_by
             WHERE e.event_id = ? LIMIT 1"
        );
        if (!$stmt) return null;
        $stmt->bind_param('i', $eventId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private static function isAllowedSmsEndpoint(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $recs = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($recs)) {
                foreach ($recs as $r) {
                    if (!empty($r['ip'])) $ips[] = $r['ip'];
                    if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
                }
            }
            $fb = @gethostbyname($host);
            if ($fb && $fb !== $host) {
                $ips[] = $fb;
            }
        }
        foreach (array_unique($ips) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        return true;
    }

    private static function sendViaSemaphore(string $to, string $message): bool
    {
        $apiKey = trim((string) self::getConfig('sms_api_key', ''));
        if ($apiKey === '') {
            self::$lastError = 'Semaphore SMS API key is empty.';
            return false;
        }
        if (!function_exists('curl_init')) {
            self::$lastError = 'cURL extension is not available.';
            return false;
        }

        $senderName = (string) self::getConfig('sms_sender_name', 'SEMAPHORE');
        $endpoint = trim((string) self::getConfig('sms_base_url', 'https://api.semaphore.co/api/v4/messages'));
        if (!self::isAllowedSmsEndpoint($endpoint)) {
            self::$lastError = 'SMS endpoint URL must use public HTTPS.';
            return false;
        }

        $ch = curl_init();
        if ($ch === false) {
            self::$lastError = 'Failed to initialize cURL session.';
            return false;
        }

        $payload = http_build_query([
            'apikey' => $apiKey,
            'number' => $to,
            'message' => $message,
            'sendername' => $senderName,
        ]);

        $curlOpts = [
            CURLOPT_URL => $endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ];
        if (defined('CURLPROTO_HTTPS')) {
            $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $curlOpts);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            self::$lastError = 'Semaphore cURL error: ' . ($curlErr ?: 'Request failed');
            error_log($selfErr = 'Semaphore SMS failed: ' . self::$lastError);
            return false;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            self::$lastError = "Semaphore API returned HTTP {$httpCode}.";
            error_log('Semaphore SMS failed: ' . self::$lastError);
            return false;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || !isset($decoded[0]['status'])) {
            self::$lastError = 'Semaphore API returned an unexpected response.';
            return false;
        }

        $ok = in_array(strtolower((string) $decoded[0]['status']), ['queued', 'pending', 'sent'], true);
        if (!$ok) {
            self::$lastError = 'Semaphore status: ' . (string) $decoded[0]['status'];
        }
        return $ok;
    }

    private static function sendViaIprogTech(string $to, string $message): bool
    {
        $apiKey = trim((string) self::getConfig('sms_api_key', ''));
        if ($apiKey === '') {
            self::$lastError = 'IPROG SMS API key is empty.';
            return false;
        }
        if (!function_exists('curl_init')) {
            self::$lastError = 'cURL extension is not available.';
            return false;
        }

        $endpoint = trim((string) self::getConfig('sms_base_url', 'https://sms.iprogtech.com/api/v1/sms_messages'));
        if (!self::isAllowedSmsEndpoint($endpoint)) {
            self::$lastError = 'SMS endpoint URL must use public HTTPS.';
            return false;
        }

        $ch = curl_init();
        if ($ch === false) {
            self::$lastError = 'Failed to initialize cURL session.';
            return false;
        }

        $payload = json_encode([
            'api_token' => $apiKey,
            'phone_number' => $to,
            'message' => $message,
            'sms_provider' => 0 // Explicitly set to default provider
        ]);

        $curlOpts = [
            CURLOPT_URL => $endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ];
        if (defined('CURLPROTO_HTTPS')) {
            $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $curlOpts);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        if ($response === false) {
            self::$lastError = 'IPROG SMS cURL error: ' . ($curlErr ?: 'Request failed');
            error_log("IPROG SMS CURL Error: " . $curlErr);
            curl_close($ch);
            return false;
        }
        curl_close($ch);

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            self::$lastError = "IPROG SMS HTTP {$httpCode}: Invalid JSON response.";
            error_log("IPROG SMS Error: Invalid JSON response: " . $response);
            return false;
        }

        // IPROG returns { "status": 200, "message": "...", "message_id": "..." }
        $status = (int)($decoded['status'] ?? 0);
        if ($status !== 200 && $status !== 201) {
            $apiMsg = (string)($decoded['message'] ?? 'Unknown Error');
            self::$lastError = "IPROG SMS rejected (status {$status}): {$apiMsg}";
            error_log("IPROG SMS Error: Status {$status} - " . $apiMsg);
            return false;
        }
        return true;
    }

    private static function normalizePhoneNumber(string $number): string
    {
        $number = preg_replace('/[^\d+]/', '', trim($number)) ?? '';
        if ($number === '') {
            return '';
        }

        if (strpos($number, '+63') === 0) {
            return '63' . substr($number, 3);
        }

        if (strpos($number, '09') === 0 && strlen($number) === 11) {
            return '63' . substr($number, 1);
        }

        if (strpos($number, '9') === 0 && strlen($number) === 10) {
            return '63' . $number;
        }

        return ltrim($number, '+');
    }

    private static function getConfig(string $key, $default = null)
    {
        $envKey = strtoupper($key);
        $envValue = getenv($envKey);
        if ($envValue !== false && $envValue !== '') {
            return $envValue;
        }

        $globalMap = [
            'sms_provider' => 'smsProvider',
            'sms_api_key' => 'smsApiKey',
            'sms_sender_name' => 'smsSenderName',
            'sms_base_url' => 'smsBaseUrl',
            'sms_country' => 'smsCountry',
        ];

        $globalKey = $globalMap[$key] ?? $key;
        return $GLOBALS[$globalKey] ?? $GLOBALS[$key] ?? $default;
    }
}
