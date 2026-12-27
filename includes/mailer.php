<?php
declare(strict_types=1);

function send_app_mail(array $config, string $to, string $subject, string $htmlBody): bool
{
    $driver = strtolower((string)($config['mail_driver'] ?? 'log'));
    $from = (string)($config['mail_from'] ?? 'noreply@pulse.local');
    $siteName = (string)($config['site_name'] ?? 'Пульс');

    if ($driver === 'log' || ($driver === 'smtp' && empty($config['smtp_host']))) {
        $logDir = __DIR__ . '/../storage';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $entry = sprintf(
            "[%s] TO: %s | SUBJECT: %s\n%s\n%s\n",
            date('Y-m-d H:i:s'),
            $to,
            $subject,
            strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $htmlBody)),
            str_repeat('-', 60)
        );
        return @file_put_contents($logDir . '/mail.log', $entry, FILE_APPEND | LOCK_EX) !== false;
    }

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $encodedFrom = '=?UTF-8?B?' . base64_encode($siteName) . '?=' . " <{$from}>";

    if ($driver === 'mail') {
        return @mail(
            $to,
            $encodedSubject,
            $htmlBody,
            "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: {$encodedFrom}"
        );
    }

    $host = (string)$config['smtp_host'];
    $port = (int)($config['smtp_port'] ?? 587);
    $secure = strtolower((string)($config['smtp_secure'] ?? 'tls'));
    $user = (string)($config['smtp_user'] ?? '');
    $pass = (string)($config['smtp_pass'] ?? '');

    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "{$host}:{$port}", $errno, $errstr, 12);
    if (!$fp) {
        error_log("Pulse SMTP error: {$errstr} ({$errno})");
        return false;
    }
    stream_set_timeout($fp, 12);

    $read = static function ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 515)) !== false) {
            $resp .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        return $resp;
    };
    $cmd = static function ($fp, string $command, int $expect) use ($read): bool {
        fwrite($fp, $command . "\r\n");
        return str_starts_with($read($fp), (string)$expect);
    };

    try {
        if (!str_starts_with($read($fp), '220')) {
            return false;
        }
        $ehlo = $_SERVER['SERVER_NAME'] ?? 'localhost';
        if (!$cmd($fp, "EHLO {$ehlo}", 250)) {
            return false;
        }
        if ($secure === 'tls') {
            if (!$cmd($fp, 'STARTTLS', 220) || !@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) || !$cmd($fp, "EHLO {$ehlo}", 250)) {
                return false;
            }
        }
        if ($user !== '' && (!$cmd($fp, 'AUTH LOGIN', 334) || !$cmd($fp, base64_encode($user), 334) || !$cmd($fp, base64_encode($pass), 235))) {
            return false;
        }
        if (!$cmd($fp, "MAIL FROM:<{$from}>", 250) || !$cmd($fp, "RCPT TO:<{$to}>", 250) || !$cmd($fp, 'DATA', 354)) {
            return false;
        }

        $msg = "Date: " . date('r') . "\r\n"
             . "From: {$encodedFrom}\r\n"
             . "To: <{$to}>\r\n"
             . "Subject: {$encodedSubject}\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($htmlBody)) . "\r\n.";

        if (!$cmd($fp, $msg, 250)) {
            return false;
        }
        fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        fclose($fp);
    }
}
