<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? 'subscribe';
$endpoint = trim((string)($_POST['endpoint'] ?? ''));

if ($endpoint === '' || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
    json_response(['ok' => false, 'error' => 'Некорректный endpoint подписки'], 422);
}

$epHash = hash('sha256', $endpoint);
if ($action === 'unsubscribe') {
    $pdo->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?')->execute([$me['id'], $epHash]);
    json_response(['ok' => true]);
}

$p256dh = trim((string)($_POST['p256dh'] ?? ''));
$auth = trim((string)($_POST['auth'] ?? ''));
$pdo->prepare(
    'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth)'
)->execute([$me['id'], mb_substr($endpoint, 0, 500, 'UTF-8'), $epHash, $p256dh, $auth]);

json_response(['ok' => true]);
