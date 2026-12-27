<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$postId = (int)($_POST['post_id'] ?? 0);
require_visible_post($pdo, (int)$me['id'], $postId);
$reaction = strtolower(trim((string)($_POST['reaction'] ?? 'heart')));
$emojiMap = reaction_emoji_map();
if (!isset($emojiMap[$reaction])) {
    $reaction = 'heart';
}

$postStmt = $pdo->prepare('SELECT id, user_id FROM posts WHERE id = ?');
$postStmt->execute([$postId]);
$post = $postStmt->fetch();
if (!$post || is_blocked_between($pdo, (int)$me['id'], (int)$post['user_id'])) {
    json_response(['ok' => false, 'error' => 'Пост не найден'], 404);
}

$curStmt = $pdo->prepare('SELECT reaction FROM likes WHERE user_id = ? AND post_id = ?');
$curStmt->execute([$me['id'], $postId]);
$cur = $curStmt->fetchColumn();

if ($cur === $reaction) {
    $pdo->prepare('DELETE FROM likes WHERE user_id = ? AND post_id = ?')->execute([$me['id'], $postId]);
    $userReaction = null;
} elseif ($cur !== false) {
    $pdo->prepare('UPDATE likes SET reaction = ? WHERE user_id = ? AND post_id = ?')->execute([$reaction, $me['id'], $postId]);
    $userReaction = $reaction;
} else {
    $pdo->prepare('INSERT INTO likes (user_id, post_id, reaction) VALUES (?, ?, ?)')->execute([$me['id'], $postId, $reaction]);
    $userReaction = $reaction;
    create_notification($pdo, (int)$post['user_id'], (int)$me['id'], 'like', $postId);
}

recalc_post_stats($pdo, $postId);
$sumStmt = $pdo->prepare('SELECT reaction, COUNT(*) AS cnt FROM likes WHERE post_id = ? GROUP BY reaction');
$sumStmt->execute([$postId]);
$reactions = array_map('intval', $sumStmt->fetchAll(PDO::FETCH_KEY_PAIR));
$total = array_sum($reactions);

json_response([
    'ok'            => true,
    'liked'         => $userReaction !== null,
    'user_reaction' => $userReaction,
    'emoji'         => $userReaction ? $emojiMap[$userReaction] : '🤍',
    'count'         => $total,
    'reactions'     => $reactions,
]);
