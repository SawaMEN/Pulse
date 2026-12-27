<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/crypto.php';
if (!$pdo || strlen((string)($config['app_key'] ?? '')) < 32) { fwrite(STDERR, "Configure database and APP_KEY first.\n"); exit(1); }
$apply = in_array('--apply', $argv, true);
$rows = $pdo->query("SELECT id, totp_secret FROM users WHERE totp_secret IS NOT NULL AND totp_secret <> '' AND totp_secret NOT LIKE 'enc:v1:%'");
$count = 0;
$update = $pdo->prepare('UPDATE users SET totp_secret = ? WHERE id = ? AND totp_secret = ?');
foreach ($rows as $row) {
    if ($apply) { $update->execute([app_encrypt($row['totp_secret']), $row['id'], $row['totp_secret']]); $count += $update->rowCount(); }
    else $count++;
}
echo ($apply ? 'Migrated: ' : 'Pending (dry run): ') . $count . PHP_EOL;
