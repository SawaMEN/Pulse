<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
if (is_user_muted($me)) {
    json_response(['ok' => false, 'error' => 'Вы в режиме «только чтение» (мут).'], 403);
}
if (!check_rate_limit($pdo, 'repost', 'u_' . $me['id'], 15, 600)) {
    json_response(['ok' => false, 'error' => 'Слишком много репостов подряд.'], 429);
}

$originId = (int)($_POST['post_id'] ?? 0);
require_visible_post($pdo, (int)$me['id'], $originId);
$comment = mb_substr(trim((string)($_POST['content'] ?? '')), 0, 1500, 'UTF-8');
if ($bad = contains_banned_words($pdo, $comment)) {
    json_response(['ok' => false, 'error' => 'Текст отклонен автофильтром (' . $bad . ')'], 422);
}

$origStmt = $pdo->prepare('SELECT p.id, p.user_id, u.is_private FROM posts p JOIN users u ON u.id = p.user_id WHERE p.id = ? AND u.is_banned = 0');
$origStmt->execute([$originId]);
$orig = $origStmt->fetch();

if (!$orig || !empty($orig['is_private']) || is_blocked_between($pdo, (int)$me['id'], (int)$orig['user_id'])) {
    json_response(['ok' => false, 'error' => 'Этот пост нельзя репостнуть (возможно, аккаунт закрыт).'], 403);
}

$pdo->prepare('INSERT INTO posts (user_id, content, repost_of_id) VALUES (?, ?, ?)')
    ->execute([(int)$me['id'], $comment, $originId]);
$newPostId = (int)$pdo->lastInsertId();
recalc_post_stats($pdo, $originId);
recalc_post_stats($pdo, $newPostId);

if ($comment !== '') {
    sync_post_hashtags($pdo, $newPostId, $comment);
    notify_mentions($pdo, (int)$me['id'], $comment, $newPostId);
}
create_notification($pdo, (int)$orig['user_id'], (int)$me['id'], 'repost', $newPostId);

$cnt = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE repost_of_id = ?');
$cnt->execute([$originId]);
json_response(['ok' => true, 'post_id' => $newPostId, 'count' => (int)$cnt->fetchColumn()]);
