<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$dir = __DIR__ . '/../storage';
$lock = fopen($dir . '/scheduler.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { exit(1); }
$tasks = ['publish' => 60, 'cleanup' => 3600, 'backup' => 86400, 'backup-files' => 86400];
$once = in_array('--once', $argv ?? [], true);
do {
    foreach ($tasks as $task => $interval) {
        $stamp = $dir . '/scheduler-' . $task . '.stamp';
        clearstatcache(true, $stamp);
        if (is_file($stamp) && time() - filemtime($stamp) < $interval) continue;
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $task . '.php'), $status);
        if ($status === 0) touch($stamp);
        else error_log('Scheduled task failed: ' . $task);
    }
    if (!$once) sleep(60);
} while (!$once);
