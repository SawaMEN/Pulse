<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/cache.php';

$checks = [
    'mysql' => false,
    'redis' => 'skipped',
    'disk'  => true,
    'jobs'  => ['pending' => 0, 'failed' => 0],
];

$httpCode = 200;
try {
    if ($pdo && $pdo->query('SELECT 1')->fetchColumn() == 1) {
        $checks['mysql'] = true;
        $jRow = $pdo->query("
            SELECT
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
            FROM jobs
        ")->fetch();
        $checks['jobs'] = ['pending' => (int)($jRow['pending'] ?? 0), 'failed' => (int)($jRow['failed'] ?? 0)];
    } else {
        $httpCode = 503;
    }
} catch (Throwable $e) {
    $httpCode = 503;
}

if (($config['cache_driver'] ?? 'file') === 'redis') {
    $r = cache_redis_client($config);
    $checks['redis'] = ($r !== null);
    if (!$checks['redis']) {
        $httpCode = 503;
    }
}

$freeBytes = @disk_free_space(__DIR__);
$freeMb = $freeBytes !== false ? (int)round($freeBytes / 1048576) : -1;
$checks['disk_free_mb'] = $freeMb;
if ($freeMb >= 0 && $freeMb < 100) {
    $checks['disk'] = false;
    $httpCode = 503;
}

http_response_code($httpCode);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'status' => $httpCode === 200 ? 'ok' : 'degraded',
    'time'   => gmdate('c'),
    'checks' => $checks,
], JSON_UNESCAPED_UNICODE);
