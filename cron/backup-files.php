<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$root = dirname(__DIR__);
$dir = $root . '/storage/backups';
umask(0077);
if (!is_dir($dir) && !mkdir($dir, 0770, true)) exit(1);
$lock = fopen($dir . '/files.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(1);
$target = $dir . '/files_' . gmdate('Y-m-d_H-i-s') . '.tar.gz';
$tmp = $target . '.partial';
passthru('tar -czf ' . escapeshellarg($tmp) . ' -C ' . escapeshellarg($root) . ' uploads', $status);
if ($status !== 0 || !is_file($tmp) || !rename($tmp, $target)) { @unlink($tmp); exit(1); }
foreach (glob($dir . '/files_*.tar.gz') ?: [] as $file) {
    if (filemtime($file) < time() - 14 * 86400) unlink($file);
}
echo "Local uploads backup saved: " . basename($target) . "\n";
