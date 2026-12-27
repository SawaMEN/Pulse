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
$lock = fopen($backupDir.'/database.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(1);
$finalFile = $backupDir.'/pulse_'.gmdate('Y-m-d_H-i-s').'_'.bin2hex(random_bytes(3)).'.sql.gz';
$tmp = $finalFile.'.partial';
$out = gzopen($tmp,'wb6');
if (!$out) throw new RuntimeException('Cannot open backup');
$write = static function(string $sql) use ($out): void {
    if (gzwrite($out,$sql)!==strlen($sql)) throw new RuntimeException('Incomplete backup write');
};
try {
    // All application tables are InnoDB. Stream rows from one consistent snapshot.
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec("SET time_zone='+00:00'");
    $pdo->beginTransaction();
    $write("SET NAMES utf8mb4; SET time_zone='+00:00'; SET FOREIGN_KEY_CHECKS=0; SET sql_mode='NO_AUTO_VALUE_ON_ZERO';\n");
    $tables=$pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('users',$tables,true)) throw new RuntimeException('Missing Pulse schema');
    $pdo->setAttribute(PHP_VERSION_ID >= 80500 ? constant("Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY") : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    foreach ($tables as $table) {
        $name='`'.str_replace('`','``',$table).'`';
        $query=$pdo->query("SHOW CREATE TABLE $name");
        $create=$query->fetchColumn(1);
        $query->closeCursor();
        $write("DROP TABLE IF EXISTS $name;\n$create;\n");
        $rows=$pdo->query("SELECT * FROM $name");
        while ($row=$rows->fetch(PDO::FETCH_NUM)) {
            $values=array_map(static fn($v)=>$v===null?'NULL':$pdo->quote((string)$v),$row);
            $write("INSERT INTO $name VALUES (".implode(',',$values).");\n");
        }
        $rows->closeCursor();
    }
    $pdo->commit();
    $write("SET FOREIGN_KEY_CHECKS=1;\n");
    if (!gzclose($out) || !rename($tmp,$finalFile)) throw new RuntimeException('Backup finalization failed');
} finally {
    if (is_resource($out)) gzclose($out);
    if (is_file($tmp)) unlink($tmp);
}

// Опциональная выгрузка в S3
if (($config['storage_driver'] ?? 'local') === 's3') {
    if (!s3_request($config, 'PUT', 'backups/' . basename($finalFile), (string)file_get_contents($finalFile), 'application/gzip')) throw new RuntimeException("S3 backup upload failed");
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
