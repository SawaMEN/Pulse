<?php
declare(strict_types=1);

// Скрипт автоматической очистки просроченных историй, токенов сброса и rate_limits.
// Добавьте в crontab: 0 * * * * php /var/www/html/cron/cleanup.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/functions.php';

$result = run_system_cleanup($pdo);
echo sprintf(
    "[%s] Cleanup done: stories=%d, resets=%d, rate_limits=%d, typing=%d\n",
    date('Y-m-d H:i:s'),
    $result['stories'],
    $result['resets'],
    $result['rate_limits'],
    $result['typing']
);
