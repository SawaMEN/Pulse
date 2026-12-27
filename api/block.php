<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$targetId = (int)($_POST['user_id'] ?? 0);

if ($targetId <= 0 || $targetId === (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Некорректный пользователь'], 422);
}

$del = $pdo->prepare('DELETE FROM blocks WHERE blocker_id = ? AND blocked_id = ?');
$del->execute([$me['id'], $targetId]);
if ($del->rowCount() > 0) {
    json_response(['ok' => true, 'blocked' => false, 'message' => 'Пользователь убран из чёрного списка.']);
}

$pdo->prepare('INSERT IGNORE INTO blocks (blocker_id, blocked_id) VALUES (?, ?)')->execute([$me['id'], $targetId]);
$pdo->prepare('DELETE FROM follows WHERE (follower_id = ? AND following_id = ?) OR (follower_id = ? AND following_id = ?)')
    ->execute([$me['id'], $targetId, $targetId, $me['id']]);

json_response(['ok' => true, 'blocked' => true, 'message' => 'Пользователь добавлен в чёрный список.']);
