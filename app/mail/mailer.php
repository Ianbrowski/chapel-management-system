<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

foreach ([
    __DIR__ . '/../../src/Exception.php',
    __DIR__ . '/../../src/PHPMailer.php',
    __DIR__ . '/../../src/SMTP.php',
] as $dependency) {
    if (!is_file($dependency)) {
        throw new RuntimeException('Missing mail dependency: ' . $dependency);
    }
    require_once $dependency;
}

function detectEmailApiProvider(string $explicitProvider, string $apiKey): string {
    $p = strtolower(trim($explicitProvider));
    if (in_array($p, ['brevo', 'resend', 'sendgrid'], true)) {
        return $p;
    }
    if ($p === '' && $apiKey !== '') {
        if (strpos($apiKey, 'xkeysib-') === 0) return 'brevo';
        if (strpos($apiKey, 're_') === 0) return 'resend';
        if (strpos($apiKey, 'SG.') === 0) return 'sendgrid';
    }
    return '';
}

function sendViaEmailApi(string $provider, string $apiKey, array $params, string $baseUrlOverride = ''): bool {
    $provider = strtolower(trim($provider));
    $apiKey   = trim($apiKey);
    if ($apiKey === '') {
        $GLOBALS['lastMailError'] = 'Email API key is empty.';
        return false;
    }
    if (!function_exists('curl_init')) {
        $GLOBALS['lastMailError'] = 'cURL extension is not available.';
        return false;
    }

    $toEmail   = trim((string)($params['to'] ?? ''));
    $toName    = trim((string)($params['to_name'] ?? ''));
    $subject   = (string)($params['subject'] ?? '');
    $html      = (string)($params['html'] ?? '');
    $text      = (string)($params['text'] ?? '');
    $fromName  = trim((string)($params['from_name'] ?? 'IFI Cathedral System')) ?: 'IFI Cathedral System';
    $fromEmail = trim((string)($params['from_email'] ?? ''));
    $replyTo   = trim((string)($params['reply_to'] ?? ''));

    // Resend supports sandbox sender onboarding@resend.dev if no verified domain sender is set
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        if ($provider === 'resend') {
            $fromEmail = 'onboarding@resend.dev';
        } else {
            $GLOBALS['lastMailError'] = ucfirst($provider) . ' requires a verified Sender "From" Email (set EMAIL_FROM_EMAIL or Sender Email in Parish Settings).';
            error_log('Church API mailer skipped: ' . $GLOBALS['lastMailError']);
            return false;
        }
    }

    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    $endpoint = '';
    $payload = [];

    switch ($provider) {
        case 'brevo':
            $endpoint = $baseUrlOverride !== '' ? $baseUrlOverride : 'https://api.brevo.com/v3/smtp/email';
            $headers[] = 'api-key: ' . $apiKey;
            $toObj = ['email' => $toEmail];
            if ($toName !== '') $toObj['name'] = $toName;
            $payload = [
                'sender'      => ['name' => $fromName, 'email' => $fromEmail],
                'to'          => [$toObj],
                'subject'     => $subject,
                'htmlContent' => $html,
                'textContent' => $text !== '' ? $text : $subject,
            ];
            if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                $payload['replyTo'] = ['email' => $replyTo, 'name' => $fromName];
            }
            break;

        case 'resend':
            $endpoint = $baseUrlOverride !== '' ? $baseUrlOverride : 'https://api.resend.com/emails';
            $headers[] = 'Authorization: Bearer ' . $apiKey;
            $safeName = str_replace(['"', '<', '>'], '', $fromName);
            $fromHeader = $safeName !== '' ? "{$safeName} <{$fromEmail}>" : $fromEmail;
            $payload = [
                'from'    => $fromHeader,
                'to'      => [$toEmail],
                'subject' => $subject,
                'html'    => $html,
                'text'    => $text,
            ];
            if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                $payload['reply_to'] = $replyTo;
            }
            break;

        case 'sendgrid':
            $endpoint = $baseUrlOverride !== '' ? $baseUrlOverride : 'https://api.sendgrid.com/v3/mail/send';
            $headers[] = 'Authorization: Bearer ' . $apiKey;
            $toObj = ['email' => $toEmail];
            if ($toName !== '') $toObj['name'] = $toName;
            $content = [];
            if ($text !== '') $content[] = ['type' => 'text/plain', 'value' => $text];
            $content[] = ['type' => 'text/html', 'value' => $html];
            $payload = [
                'personalizations' => [['to' => [$toObj]]],
                'from'             => ['email' => $fromEmail, 'name' => $fromName],
                'subject'          => $subject,
                'content'          => $content,
            ];
            if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                $payload['reply_to'] = ['email' => $replyTo, 'name' => $fromName];
            }
            break;

        default:
            $GLOBALS['lastMailError'] = 'Unsupported email API provider: ' . $provider;
            return false;
    }

    $ch = curl_init();
    if ($ch === false) {
        $GLOBALS['lastMailError'] = 'Failed to initialize cURL session.';
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => $headers,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        $GLOBALS['lastMailError'] = ucfirst($provider) . ' cURL error: ' . ($curlErr ?: 'Request failed');
        error_log('Church API mail failed: ' . $GLOBALS['lastMailError']);
        return false;
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $decoded = json_decode((string)$response, true);
        $apiMsg = '';
        if (is_array($decoded)) {
            if (!empty($decoded['message'])) {
                $apiMsg = (string)$decoded['message'];
            } elseif (!empty($decoded['error']['message'])) {
                $apiMsg = (string)$decoded['error']['message'];
            } elseif (!empty($decoded['errors'][0]['message'])) {
                $apiMsg = (string)$decoded['errors'][0]['message'];
            }
        }
        $GLOBALS['lastMailError'] = ucfirst($provider) . " API HTTP {$httpCode}" . ($apiMsg !== '' ? ": {$apiMsg}" : '');
        error_log('Church API mail failed: ' . $GLOBALS['lastMailError']);
        return false;
    }

    $GLOBALS['lastMailTransport'] = strtoupper($provider) . ' API';
    return true;
}

function resolvePublicHttpsWebhook(string $url, ?string &$errorMsg = null): ?array {
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        $errorMsg = 'Invalid Email Webhook URL.';
        return null;
    }

    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $port = (int)(parse_url($url, PHP_URL_PORT) ?: 443);
    if ($scheme !== 'https' || $host === '' || $port <= 0 || $port > 65535) {
        $errorMsg = 'Email Webhook URL must use https://.';
        return null;
    }

    // Block loopback, private, and link-local destinations to prevent SSRF
    $resolvedIps = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $resolvedIps[] = $host;
    } else {
        $aRecords = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($aRecords)) {
            foreach ($aRecords as $rec) {
                if (!empty($rec['ip'])) $resolvedIps[] = $rec['ip'];
                if (!empty($rec['ipv6'])) $resolvedIps[] = $rec['ipv6'];
            }
        }
        $fallbackIp = @gethostbyname($host);
        if ($fallbackIp && $fallbackIp !== $host) {
            $resolvedIps[] = $fallbackIp;
        }
    }

    $publicIps = [];
    foreach (array_unique($resolvedIps) as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $errorMsg = 'Email Webhook URL cannot target private or internal network addresses.';
            error_log('Church webhook mailer blocked SSRF target IP: ' . $ip);
            return null;
        }
        $publicIps[] = $ip;
    }

    if (empty($publicIps)) {
        $errorMsg = 'Unable to resolve a public IP address for Email Webhook host.';
        error_log('Church webhook mailer failed closed on unresolvable host: ' . $host);
        return null;
    }

    $pinnedIp = null;
    foreach ($publicIps as $candidateIp) {
        if (filter_var($candidateIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $pinnedIp = $candidateIp;
            break;
        }
    }
    if ($pinnedIp === null && !empty($publicIps)) {
        $pinnedIp = $publicIps[0];
    }

    return [
        'host' => $host,
        'port' => $port,
        'ip'   => $pinnedIp,
    ];
}

function isPublicHttpsWebhookUrl(string $url, ?string &$errorMsg = null, ?array &$resolvedInfo = null): bool {
    $resolvedInfo = resolvePublicHttpsWebhook($url, $errorMsg);
    return $resolvedInfo !== null;
}

function sendViaEmailWebhook($webhookUrl, $secret, array $payload) {
    $webhookUrl = trim((string)$webhookUrl);
    $validationErr = null;
    $resolvedTarget = null;
    if (!isPublicHttpsWebhookUrl($webhookUrl, $validationErr, $resolvedTarget)) {
        $GLOBALS['lastMailError'] = $validationErr ?: 'Invalid Email Webhook URL.';
        error_log('Church webhook mailer skipped: ' . $GLOBALS['lastMailError']);
        return false;
    }

    if (!function_exists('curl_init')) {
        $GLOBALS['lastMailError'] = 'cURL extension is not available.';
        error_log('Church webhook mailer failed: curl_init unavailable.');
        return false;
    }

    if ($secret !== '') {
        $payload['secret'] = $secret;
    }

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $currentUrl = $webhookUrl;
    $method = 'POST';
    $response = false;
    $httpCode = 0;

    // Manually validate & DNS-pin each redirect target so Google Apps Script 302 works without DNS-rebinding TOCTOU
    for ($hop = 0; $hop <= 3; $hop++) {
        $ch = curl_init();
        if ($ch === false) {
            $GLOBALS['lastMailError'] = 'Failed to initialize cURL session.';
            return false;
        }

        $opts = [
            CURLOPT_URL             => $currentUrl,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_TIMEOUT         => 20,
            CURLOPT_CONNECTTIMEOUT  => 8,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_HTTPHEADER      => ['Accept: application/json'],
        ];
        if (defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if (!empty($resolvedTarget['ip']) && !filter_var($resolvedTarget['host'], FILTER_VALIDATE_IP)) {
            $pinAddr = strpos($resolvedTarget['ip'], ':') !== false ? ('[' . $resolvedTarget['ip'] . ']') : $resolvedTarget['ip'];
            $opts[CURLOPT_RESOLVE] = ["{$resolvedTarget['host']}:{$resolvedTarget['port']}:{$pinAddr}"];
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $json;
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }

        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirectUrl = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            $GLOBALS['lastMailError'] = 'Webhook cURL error: ' . ($curlErr ?: 'Request failed');
            error_log('Church webhook mail failed: ' . $GLOBALS['lastMailError']);
            return false;
        }

        if (in_array($httpCode, [301, 302, 303, 307, 308], true) && $redirectUrl !== '') {
            if ($hop >= 3) {
                $GLOBALS['lastMailError'] = 'Webhook exceeded maximum safe redirect limit.';
                error_log('Church webhook mail failed: ' . $GLOBALS['lastMailError']);
                return false;
            }
            $redirErr = null;
            $nextTarget = null;
            if (!isPublicHttpsWebhookUrl($redirectUrl, $redirErr, $nextTarget)) {
                $GLOBALS['lastMailError'] = $redirErr ?: 'Webhook redirect target blocked.';
                error_log('Church webhook mail failed: blocked redirect URL');
                return false;
            }
            $resolvedTarget = $nextTarget;
            $method = in_array($httpCode, [307, 308], true) ? 'POST' : 'GET';
            $currentUrl = $redirectUrl;
            continue;
        }

        break;
    }

    if ($httpCode < 200 || $httpCode >= 400) {
        $GLOBALS['lastMailError'] = "Webhook returned HTTP {$httpCode}.";
        error_log("Church webhook mail failed: HTTP {$httpCode}");
        return false;
    }

    $trimmed = ltrim((string)$response);
    $decoded = json_decode($trimmed, true);
    if (is_array($decoded)) {
        if ((isset($decoded['ok']) && !$decoded['ok']) || (isset($decoded['success']) && !$decoded['success'])) {
            $errMsg = (string)($decoded['error'] ?? $decoded['message'] ?? 'Webhook rejected request');
            $GLOBALS['lastMailError'] = 'Webhook error: ' . $errMsg;
            error_log('Church webhook mail rejected: ' . $errMsg);
            return false;
        }
        $GLOBALS['lastMailTransport'] = 'HTTPS Webhook';
        return true;
    }

    // Detect Google Sign-In / HTML error page when Apps Script deployment isn't set to "Anyone"
    if (stripos($trimmed, '<html') !== false || stripos($trimmed, '<!doctype') !== false) {
        if (stripos($trimmed, 'ServiceLogin') !== false || stripos($trimmed, 'accounts.google.com') !== false) {
            $GLOBALS['lastMailError'] = 'Google Apps Script access must be set to "Anyone" (received sign-in page).';
        } else {
            $GLOBALS['lastMailError'] = 'Webhook returned HTML instead of JSON response. Ensure Apps Script returns ContentService JSON.';
        }
        error_log('Church webhook mail failed: ' . $GLOBALS['lastMailError']);
        return false;
    }

    $GLOBALS['lastMailTransport'] = 'HTTPS Webhook';
    return true;
}

function sendViaSmtpTransport(array $smtpCfg, array $params): bool {
    if (empty($smtpCfg['host']) || empty($smtpCfg['user']) || empty($smtpCfg['pass'])) {
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = (string)$smtpCfg['host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = (string)$smtpCfg['user'];
        $mail->Password   = (string)$smtpCfg['pass'];
        $mail->SMTPSecure = (($smtpCfg['secure'] ?? 'tls') === 'ssl') ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = ((int)($smtpCfg['port'] ?? 0) > 0) ? (int)$smtpCfg['port'] : 587;
        $mail->Timeout    = 10;

        $mail->CharSet = 'UTF-8';
        $smtpFromEmail = !empty($smtpCfg['from_email']) ? (string)$smtpCfg['from_email'] : (string)$smtpCfg['user'];
        $smtpFromName  = (string)($smtpCfg['from_name'] ?: ($params['from_name'] ?? 'IFI Cathedral System'));
        $mail->setFrom($smtpFromEmail, $smtpFromName);

        $replyTo = trim((string)($params['reply_to'] ?? ''));
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo($replyTo, $smtpFromName);
        }
        $mail->addAddress((string)$params['to'], (string)($params['to_name'] ?? ''));

        $mail->isHTML(true);
        $mail->Subject = (string)($params['subject'] ?? '');
        $mail->Body    = (string)($params['html'] ?? '');

        $mail->send();
        $GLOBALS['lastMailTransport'] = (string)($smtpCfg['transport_label'] ?? 'SMTP');
        return true;
    } catch (Exception $e) {
        $GLOBALS['lastMailError'] = 'SMTP error: ' . $e->getMessage();
        error_log('Church mail send failed (' . ($smtpCfg['transport_label'] ?? 'SMTP') . '): ' . $GLOBALS['lastMailError']);
        return false;
    }
}

function sendChurchEmail($recipientEmail, $recipientName, $subject, $body, $chapelId = null) {
    global $smtpEnabled, $smtpHost, $smtpUser, $smtpPass, $smtpSecure, $smtpPort, $smtpFromName;
    global $emailProvider, $emailApiKey, $emailFromEmail, $emailFromName, $emailApiBaseUrl;
    global $backupEmailProvider, $backupEmailApiKey, $backupEmailFromEmail, $backupEmailApiBaseUrl;
    global $emailWebhookUrl, $emailWebhookSecret, $conn;

    $GLOBALS['lastMailError'] = '';
    $GLOBALS['lastMailTransport'] = '';
    $GLOBALS['lastMailFallbackUsed'] = false;

    // Default configuration (Global Fallback from config.php / Render env vars)
    $config = [
        'enabled'               => $smtpEnabled,
        'host'                  => $smtpHost,
        'user'                  => $smtpUser,
        'pass'                  => $smtpPass,
        'secure'                => $smtpSecure,
        'port'                  => $smtpPort,
        'from_name'             => !empty($emailFromName) ? $emailFromName : $smtpFromName,
        'from_email'            => (string)($emailFromEmail ?? ''),
        'email_provider'        => (string)($emailProvider ?? ''),
        'email_api_key'         => (string)($emailApiKey ?? ''),
        'api_base_url'          => (string)($emailApiBaseUrl ?? ''),
        'backup_email_provider' => (string)($backupEmailProvider ?? ''),
        'backup_email_api_key'  => (string)($backupEmailApiKey ?? ''),
        'backup_from_email'     => (string)($backupEmailFromEmail ?? ''),
        'backup_api_base_url'   => (string)($backupEmailApiBaseUrl ?? ''),
        'webhook_url'           => (string)($emailWebhookUrl ?? ''),
        'webhook_secret'        => (string)($emailWebhookSecret ?? ''),
    ];

    // Check for Global Database Overrides (Main Cathedral Settings)
    if ($conn) {
        $parishRes = @$conn->query("SELECT * FROM parish_contact_info ORDER BY info_id DESC LIMIT 1");
        if ($parishRes && $row = $parishRes->fetch_assoc()) {
            if (!empty($row['email_provider'])) {
                $config['email_provider'] = strtolower(trim((string)$row['email_provider']));
            }
            if (!empty($row['email_api_key'])) {
                $config['email_api_key'] = trim((string)$row['email_api_key']);
            }
            if (!empty($row['backup_email_provider'])) {
                $config['backup_email_provider'] = strtolower(trim((string)$row['backup_email_provider']));
            }
            if (!empty($row['backup_email_api_key'])) {
                $config['backup_email_api_key'] = trim((string)$row['backup_email_api_key']);
            }
            if (!empty($row['backup_from_email'])) {
                $config['backup_from_email'] = trim((string)$row['backup_from_email']);
            }
            if (!empty($row['email_webhook_url'])) {
                $config['webhook_url'] = trim((string)$row['email_webhook_url']);
            }
            if (!empty($row['email_webhook_secret'])) {
                $config['webhook_secret'] = (string)$row['email_webhook_secret'];
            }
            if (!empty($row['smtp_host']) && !empty($row['smtp_user'])) {
                $dbUser = trim((string)$row['smtp_user']);
                $userChanged = ($dbUser !== '' && strcasecmp($dbUser, (string)$config['user']) !== 0);
                $config['host'] = $row['smtp_host'];
                $config['port'] = ((int)$row['smtp_port'] > 0) ? (int)$row['smtp_port'] : ($config['port'] ?: 587);
                $config['user'] = $dbUser;
                if (!empty($row['smtp_pass'])) {
                    $config['pass'] = $row['smtp_pass'];
                } elseif ($userChanged) {
                    $config['pass'] = '';
                }
                $config['secure'] = $row['smtp_secure'] ?: 'tls';
                if (!empty($row['from_name'])) $config['from_name'] = $row['from_name'];
                if (!empty($row['from_email'])) $config['from_email'] = $row['from_email'];
                $config['enabled'] = !empty($config['host']) && !empty($config['user']) && !empty($config['pass']);
            } else {
                if (!empty($row['from_name'])) $config['from_name'] = $row['from_name'];
                if (!empty($row['from_email'])) $config['from_email'] = $row['from_email'];
            }
        }
    }

    // Check for Chapel-Specific Overrides (kept distinct so Global remains available as fallback)
    $chapelSmtp = null;
    $globalFromEmail    = trim((string)($config['from_email'] ?: $config['user'] ?: ''));
    $effectiveFromName  = (string)($config['from_name'] ?: 'IFI Cathedral System');
    $effectiveFromEmail = $globalFromEmail;
    if ($chapelId !== null && $conn) {
        $stmt = $conn->prepare("SELECT smtp_host, smtp_port, smtp_user, smtp_pass, smtp_secure, from_email, from_name FROM chapels WHERE chapel_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $chapelId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($row && !empty($row['smtp_host']) && !empty($row['smtp_user']) && !empty($row['smtp_pass'])) {
                $chapelSmtp = [
                    'host'            => $row['smtp_host'],
                    'port'            => ((int)$row['smtp_port'] > 0) ? (int)$row['smtp_port'] : 587,
                    'user'            => $row['smtp_user'],
                    'pass'            => $row['smtp_pass'],
                    'secure'          => $row['smtp_secure'] ?: 'tls',
                    'from_name'       => $row['from_name'] ?: $row['from_email'] ?: $effectiveFromName,
                    'from_email'      => $row['from_email'] ?: $row['smtp_user'],
                    'transport_label' => 'Chapel SMTP',
                ];
                if (!empty($row['from_name'])) $effectiveFromName = (string)$row['from_name'];
                if (!empty($row['from_email'])) $effectiveFromEmail = trim((string)$row['from_email']);
            } elseif ($row && (!empty($row['from_name']) || !empty($row['from_email']))) {
                if (!empty($row['from_name'])) $effectiveFromName = (string)$row['from_name'];
                if (!empty($row['from_email'])) $effectiveFromEmail = trim((string)$row['from_email']);
            }
        }
    }

    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        $GLOBALS['lastMailError'] = 'Invalid recipient email address.';
        error_log("Church mailer skipped: invalid recipient email ($recipientEmail)");
        return false;
    }

    $plainText = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)$body), ENT_QUOTES, 'UTF-8')));
    $fromEmail = $effectiveFromEmail;
    $replyTo   = filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? $fromEmail : '';

    $selectedProvider = strtolower(trim((string)$config['email_provider']));
    $apiProvider = detectEmailApiProvider($selectedProvider, (string)$config['email_api_key']);
    $backupApiProvider = detectEmailApiProvider((string)$config['backup_email_provider'], (string)$config['backup_email_api_key']);
    $fallbackErrs = [];

    $recordAttemptFailure = static function (string $err) use (&$fallbackErrs): void {
        $clean = trim($err);
        if ($clean !== '') {
            $fallbackErrs[] = $clean;
        }
    };

    $markSucceeded = static function (string $label, array $errs): bool {
        if (!empty($errs)) {
            $GLOBALS['lastMailFallbackUsed'] = true;
            $GLOBALS['lastMailTransport'] = $label . ' (Backup Fallback)';
        } else {
            $GLOBALS['lastMailTransport'] = $label;
        }
        $GLOBALS['lastMailError'] = '';
        return true;
    };

    // 0. If a Chapel configured its own SMTP server, try Chapel SMTP first; fall back to Global verified sender cascade if it fails
    if ($chapelSmtp !== null && $selectedProvider !== 'webhook') {
        $chapelOk = sendViaSmtpTransport($chapelSmtp, [
            'to'        => $recipientEmail,
            'to_name'   => (string)$recipientName,
            'subject'   => (string)$subject,
            'html'      => (string)$body,
            'from_name' => $effectiveFromName,
            'reply_to'  => $replyTo,
        ]);
        if ($chapelOk) {
            return $markSucceeded('Chapel SMTP', $fallbackErrs);
        }
        $recordAttemptFailure((string)($GLOBALS['lastMailError'] ?? 'Chapel SMTP failed'));
        // Use verified global Cathedral sender for API fallback while keeping Chapel address as Reply-To
        if ($globalFromEmail !== '') {
            $fromEmail = $globalFromEmail;
        }
    }

    $hasDistinctBackupApi = $backupApiProvider !== ''
        && trim((string)$config['backup_email_api_key']) !== ''
        && (
            $backupApiProvider !== $apiProvider
            || trim((string)$config['backup_email_api_key']) !== trim((string)$config['email_api_key'])
        );

    $tryPrimaryApi = static function () use (
        $apiProvider, $config, $recipientEmail, $recipientName, $subject, $body, $plainText,
        $effectiveFromName, $fromEmail, $replyTo, $markSucceeded, $recordAttemptFailure, &$fallbackErrs
    ): bool {
        if ($apiProvider === '') return false;
        $ok = sendViaEmailApi($apiProvider, (string)$config['email_api_key'], [
            'to'         => $recipientEmail,
            'to_name'    => (string)$recipientName,
            'subject'    => (string)$subject,
            'html'       => (string)$body,
            'text'       => $plainText,
            'from_name'  => $effectiveFromName,
            'from_email' => $fromEmail,
            'reply_to'   => $replyTo,
        ], (string)$config['api_base_url']);
        if ($ok) {
            return $markSucceeded((string)($GLOBALS['lastMailTransport'] ?: (strtoupper($apiProvider) . ' API')), $fallbackErrs);
        }
        $recordAttemptFailure((string)($GLOBALS['lastMailError'] ?? (ucfirst($apiProvider) . ' API failed')));
        return false;
    };

    $tryBackupApi = static function () use (
        $hasDistinctBackupApi, $backupApiProvider, $config, $recipientEmail, $recipientName, $subject, $body, $plainText,
        $effectiveFromName, $fromEmail, $replyTo, $markSucceeded, $recordAttemptFailure, &$fallbackErrs
    ): bool {
        if (!$hasDistinctBackupApi) return false;
        $backupFrom = trim((string)($config['backup_from_email'] ?: $fromEmail));
        $ok = sendViaEmailApi($backupApiProvider, (string)$config['backup_email_api_key'], [
            'to'         => $recipientEmail,
            'to_name'    => (string)$recipientName,
            'subject'    => (string)$subject,
            'html'       => (string)$body,
            'text'       => $plainText,
            'from_name'  => $effectiveFromName,
            'from_email' => $backupFrom,
            'reply_to'   => $replyTo,
        ], (string)$config['backup_api_base_url']);
        if ($ok) {
            return $markSucceeded((string)($GLOBALS['lastMailTransport'] ?: (strtoupper($backupApiProvider) . ' API')), $fallbackErrs);
        }
        $recordAttemptFailure('Backup ' . (string)($GLOBALS['lastMailError'] ?? (ucfirst($backupApiProvider) . ' API failed')));
        return false;
    };

    $tryWebhook = static function () use (
        $config, $recipientEmail, $recipientName, $subject, $body, $plainText,
        $effectiveFromName, $replyTo, $markSucceeded, $recordAttemptFailure, &$fallbackErrs
    ): bool {
        if (empty($config['webhook_url'])) return false;
        $ok = sendViaEmailWebhook($config['webhook_url'], $config['webhook_secret'], [
            'to'        => $recipientEmail,
            'to_name'   => (string)$recipientName,
            'subject'   => (string)$subject,
            'html'      => (string)$body,
            'text'      => $plainText,
            'from_name' => $effectiveFromName,
            'reply_to'  => $replyTo,
        ]);
        if ($ok) {
            return $markSucceeded('HTTPS Webhook', $fallbackErrs);
        }
        $recordAttemptFailure((string)($GLOBALS['lastMailError'] ?? 'Webhook failed'));
        return false;
    };

    if ($selectedProvider === 'webhook') {
        if (empty($config['webhook_url']) && !$hasDistinctBackupApi) {
            $GLOBALS['lastMailError'] = 'Webhook transport is selected, but Email Webhook URL is empty.';
            return false;
        }
        if ($tryWebhook()) return true;
        if ($tryBackupApi()) return true;
        if ($tryPrimaryApi()) return true;
    } elseif ($selectedProvider !== 'smtp') {
        // Primary API -> Backup HTTPS API -> HTTPS Webhook
        if ($tryPrimaryApi()) return true;
        if ($tryBackupApi()) return true;
        if ($tryWebhook()) return true;
    }

    // 4. Direct Global SMTP Fallback (tried in Auto mode, explicit smtp mode, or when no HTTPS transport was set)
    $allowGlobalSmtp = ($selectedProvider === '' || $selectedProvider === 'smtp')
        || ($apiProvider === '' && empty($config['webhook_url']) && !$hasDistinctBackupApi);
    if ($allowGlobalSmtp && !empty($config['enabled'])) {
        $smtpOk = sendViaSmtpTransport([
            'host'            => $config['host'],
            'port'            => $config['port'],
            'user'            => $config['user'],
            'pass'            => $config['pass'],
            'secure'          => $config['secure'],
            'from_name'       => $effectiveFromName,
            'from_email'      => $fromEmail ?: $config['user'],
            'transport_label' => 'SMTP',
        ], [
            'to'        => $recipientEmail,
            'to_name'   => (string)$recipientName,
            'subject'   => (string)$subject,
            'html'      => (string)$body,
            'from_name' => $effectiveFromName,
            'reply_to'  => $replyTo,
        ]);
        if ($smtpOk) {
            return $markSucceeded('SMTP', $fallbackErrs);
        }
        $recordAttemptFailure((string)($GLOBALS['lastMailError'] ?? 'SMTP failed'));
    }

    if (!empty($fallbackErrs)) {
        $uniqueErrs = array_values(array_unique($fallbackErrs));
        $GLOBALS['lastMailError'] = count($uniqueErrs) === 1
            ? $uniqueErrs[0]
            : ($uniqueErrs[0] . ' | Fallback: ' . implode(' | ', array_slice($uniqueErrs, 1)));
    } elseif ($GLOBALS['lastMailError'] === '') {
        $GLOBALS['lastMailError'] = 'No outgoing mail transport is configured (set Email API, Backup API, Webhook URL, or SMTP).';
    }
    error_log("Church mailer failed for target (Chapel ID: " . ($chapelId ?: 'Global') . "): " . $GLOBALS['lastMailError']);
    return false;
}
?>
