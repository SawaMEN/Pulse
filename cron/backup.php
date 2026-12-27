<?php
declare(strict_types=1);

// Ежедневный бэкап MySQL в storage/backups/ с ротацией (14 дней) и опциональной отправкой в S3.
// Cron: 30 3 * * * php /var/www/html/cron/backup.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/functions.php';

$keepDays = max(1, (int)($argv[1] ?? 14));
$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0770, true);
}

umask(0077);
$stamp = date('Y-m-d_H-i-s');
$sqlFile = "{$backupDir}/pulse_{$stamp}.sql";
$gzFile = "{$sqlFile}.gz";

// Пробуем mysqldump, иначе делаем резервную копию чистым PHP через PDO
$dumped = false;
$bin = trim((string)shell_exec('command -v mysqldump 2>/dev/null || command -v mariadb-dump 2>/dev/null'));
if ($bin !== '') {
    $cmd = sprintf(
        'MYSQL_PWD=%s %s --single-transaction --quick --no-tablespaces -h %s -P %s -u %s %s > %s 2>/dev/null',
        escapeshellarg((string)$config['db_pass']),
        escapeshellcmd($bin),
        escapeshellarg((string)$config['db_host']),
        escapeshellarg((string)($config['db_port'] ?? '3306')),
        escapeshellarg((string)$config['db_user']),
        escapeshellarg((string)$config['db_name']),
        escapeshellarg($sqlFile)
    );
    exec($cmd, $out, $code);
    $dumped = ($code === 0 && is_file($sqlFile) && filesize($sqlFile) > 0);
}

if (!$dumped) {
    if (is_file($sqlFile)) unlink($sqlFile);
    fwrite(STDERR, "Consistent database dump failed. Install mysqldump and check permissions.\n");
    exit(1);
}

// Сжатие в .gz
if (function_exists('gzopen')) {
    $in = fopen($sqlFile, 'rb');
    $gz = gzopen($gzFile, 'wb9');
    while (!feof($in)) {
        gzwrite($gz, (string)fread($in, 65536));
    }
    fclose($in);
    gzclose($gz);
    unlink($sqlFile);
    $finalFile = $gzFile;
} else {
    $finalFile = $sqlFile;
}

// Опциональная выгрузка в S3
if (($config['storage_driver'] ?? 'local') === 's3') {
    s3_request($config, 'PUT', 'backups/' . basename($finalFile), (string)file_get_contents($finalFile), 'application/gzip');
}

// Ротация старых бэкапов
$cutoff = time() - ($keepDays * 86400);
$removed = 0;
foreach (glob($backupDir . '/pulse_*.sql*') ?: [] as $f) {
    if (filemtime($f) < $cutoff) {
        @unlink($f);
        $removed++;
    }
}

echo sprintf("[%s] Backup saved: %s (%d bytes), rotated: %d\n", date('Y-m-d H:i:s'), basename($finalFile), filesize($finalFile), $removed);
