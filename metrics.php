<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';

// Защита метрик Prometheus: либо Bearer-токен из PULSE_METRICS_TOKEN, либо доступ только с localhost/внутренней сети Docker
$token = trim((string)($config['metrics_token'] ?? ''));
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$isLocal = in_array($ip, ['127.0.0.1', '::1'], true) || str_starts_with($ip, '172.') || str_starts_with($ip, '10.');
$authHdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');

if ($token !== '') {
    if (!hash_equals('Bearer ' . $token, trim($authHdr))) {
        http_response_code(403);
        exit('Forbidden');
    }
} elseif (!$isLocal) {
    http_response_code(403);
    exit('Metrics restricted to localhost');
}

header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
if (!$pdo) {
    echo "pulse_up 0\n";
    exit;
}

$m = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM users) AS users_total,
        (SELECT COUNT(*) FROM users WHERE last_seen >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)) AS users_online,
        (SELECT COUNT(*) FROM posts WHERE status = 'published') AS posts_total,
        (SELECT COUNT(*) FROM comments) AS comments_total,
        (SELECT COUNT(*) FROM messages) AS messages_total,
        (SELECT COUNT(*) FROM `groups`) AS groups_total,
        (SELECT COUNT(*) FROM stories WHERE expires_at > NOW()) AS stories_active,
        (SELECT COUNT(*) FROM jobs WHERE status = 'pending') AS jobs_pending,
        (SELECT COUNT(*) FROM jobs WHERE status = 'failed') AS jobs_failed,
        (SELECT COUNT(*) FROM reports WHERE status = 'open') AS reports_open,
        (SELECT COUNT(*) FROM ban_appeals WHERE status = 'open') AS appeals_open
")->fetch() ?: [];

$freeBytes = (int)(@disk_free_space(__DIR__) ?: 0);

echo "# HELP pulse_up Application availability\n# TYPE pulse_up gauge\npulse_up 1\n";
foreach ($m as $k => $v) {
    echo "# TYPE pulse_{$k} gauge\npulse_{$k} " . (int)$v . "\n";
}
echo "# TYPE pulse_disk_free_bytes gauge\npulse_disk_free_bytes {$freeBytes}\n";
