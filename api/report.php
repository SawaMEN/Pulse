<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
if (!check_rate_limit($pdo, 'report', 'u_' . $me['id'], 10, 3600)) {
    json_response(['ok' => false, 'error' => 'Слишком много жалоб за последний час.'], 429);
}

$postId = (int)($_POST['post_id'] ?? 0);
$reason = trim((string)($_POST['reason'] ?? ''));
if ($postId <= 0 || $reason === '') {
    json_response(['ok' => false, 'error' => 'Укажите причину жалобы.'], 422);
}

$chk = $pdo->prepare('SELECT user_id FROM posts WHERE id = ?');
$chk->execute([$postId]);
$ownerId = $chk->fetchColumn();
if (!$ownerId) {
    json_response(['ok' => false, 'error' => 'Пост не найден'], 404);
}
if ((int)$ownerId === (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Нельзя пожаловаться на свой пост'], 422);
}

$pdo->prepare('INSERT INTO reports (reporter_id, post_id, reason) VALUES (?, ?, ?)')
    ->execute([(int)$me['id'], $postId, mb_substr($reason, 0, 255, 'UTF-8')]);
json_response(['ok' => true, 'message' => 'Жалоба отправлена модераторам.']);
