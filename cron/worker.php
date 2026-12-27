<?php
declare(strict_types=1);

// Фоновый воркер очереди задач (отправка SMTP-писем, Web Push).
// Cron (каждую минуту): * * * * * php /var/www/html/cron/worker.php --once
// Или демон: php /var/www/html/cron/worker.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/functions.php';

$once = in_array('--once', $argv ?? [], true);
$processed = 0;

do {
    $stmt = $pdo->query("SELECT * FROM jobs WHERE status = 'pending' AND available_at <= NOW() ORDER BY id ASC LIMIT 20");
    $jobs = $stmt->fetchAll();

    foreach ($jobs as $job) {
        $id = (int)$job['id'];
        $lock = $pdo->prepare("UPDATE jobs SET status = 'processing', attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
        $lock->execute([$id]);
        if ($lock->rowCount() === 0) {
            continue;
        }

        $payload = json_decode((string)$job['payload'], true) ?: [];
        try {
            $ok = queue_execute_job($pdo, $config, (string)$job['type'], $payload);
            if ($ok) {
                $pdo->prepare("UPDATE jobs SET status = 'done', last_error = NULL WHERE id = ?")->execute([$id]);
            } else {
                throw new RuntimeException('Job handler returned false');
            }
        } catch (Throwable $e) {
            $attempts = (int)$job['attempts'] + 1;
            $newStatus = $attempts >= 3 ? 'failed' : 'pending';
            $pdo->prepare('UPDATE jobs SET status = ?, last_error = ?, available_at = DATE_ADD(NOW(), INTERVAL 60 SECOND) WHERE id = ?')
                ->execute([$newStatus, mb_substr($e->getMessage(), 0, 250, 'UTF-8'), $id]);
        }
        $processed++;
    }

    if (!$once && !$jobs) {
        sleep(2);
    }
} while (!$once);

echo sprintf("[%s] Worker finished. Processed jobs: %d\n", date('Y-m-d H:i:s'), $processed);
