<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../config/db.php';
if (!$pdo || $argc !== 2 || !preg_match('/^[a-z0-9_]{3,24}$/', $argv[1])) {
    fwrite(STDERR, "Usage: php bin/promote-admin.php username\n"); exit(1);
}
$stmt = $pdo->prepare('SELECT id FROM users WHERE username = ?');
$stmt->execute([$argv[1]]);
$id = $stmt->fetchColumn();
if (!$id) { fwrite(STDERR, "User not found\n"); exit(1); }
$pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$id]);
echo "Administrator role granted.\n";
