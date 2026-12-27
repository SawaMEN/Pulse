<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$targetId = (int)($_POST['user_id'] ?? 0);

if ($targetId <= 0 || $targetId === (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Некорректный пользователь'], 422);
}
if (is_blocked_between($pdo, (int)$me['id'], $targetId)) {
    json_response(['ok' => false, 'error' => 'Подписка невозможна (пользователь в ЧС)'], 403);
}

$tStmt = $pdo->prepare('SELECT is_private FROM users WHERE id = ? AND is_banned = 0');
$tStmt->execute([$targetId]);
$isPrivate = $tStmt->fetchColumn();
if ($isPrivate === false) {
    json_response(['ok' => false, 'error' => 'Пользователь не найден'], 404);
}

$del = $pdo->prepare('DELETE FROM follows WHERE follower_id = ? AND following_id = ?');
$del->execute([$me['id'], $targetId]);

if ($del->rowCount() > 0) {
    $status = 'none';
} else {
    $status = !empty($isPrivate) ? 'pending' : 'accepted';
    $pdo->prepare('INSERT INTO follows (follower_id, following_id, status) VALUES (?, ?, ?)')
        ->execute([$me['id'], $targetId, $status]);
    create_notification($pdo, $targetId, (int)$me['id'], $status === 'pending' ? 'follow_request' : 'follow');
}

$cnt = $pdo->prepare("SELECT COUNT(*) FROM follows WHERE following_id = ? AND status = 'accepted'");
$cnt->execute([$targetId]);
json_response(['ok' => true, 'status' => $status, 'following' => $status === 'accepted', 'followers_count' => (int)$cnt->fetchColumn()]);
