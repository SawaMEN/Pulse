<?php
declare(strict_types=1);

// Менеджер миграций БД: php bin/migrate.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config/db.php';
if (!$pdo) {
    fwrite(STDERR, "Database not configured.\n");
    exit(1);
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `schema_migrations` (
        `version` VARCHAR(64) NOT NULL,
        `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`version`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$applied = array_flip($pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
$files = glob(__DIR__ . '/../migrations/*.sql') ?: [];
sort($files);

$ran = 0;
foreach ($files as $file) {
    $ver = pathinfo($file, PATHINFO_FILENAME);
    if (isset($applied[$ver])) {
        continue;
    }
    echo "Applying migration {$ver}... ";
    $sql = (string)file_get_contents($file);
    $sqlClean = (string)preg_replace('/^--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sqlClean))) as $stmt) {
        if ($stmt === '') {
            continue;
        }
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            // Игнорируем дубли колонок/ключей при повторном накате на частично обновлённую БД
            if (!in_array((int)($e->errorInfo[1] ?? 0), [1060, 1061, 1050], true)) {
                fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
                exit(1);
            }
        }
    }
    $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute([$ver]);
    echo "OK\n";
    $ran++;
}

echo $ran > 0 ? "Applied {$ran} migration(s).\n" : "Database is up to date.\n";
