<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$partnerId = (int)($_POST['partner_id'] ?? 0);

if ($partnerId > 0 && $partnerId !== (int)$me['id']) {
    $pdo->prepare(
        'INSERT INTO typing_status (user_id, partner_id, updated_at) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE updated_at = NOW()'
    )->execute([$me['id'], $partnerId]);
}
json_response(['ok' => true]);
