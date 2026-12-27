<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$commentId = (int)($_POST['comment_id'] ?? 0);

$chk = $pdo->prepare('SELECT post_id FROM comments WHERE id = ?');
$chk->execute([$commentId]);
$postId=(int)$chk->fetchColumn();
require_visible_post($pdo,(int)$me["id"],$postId);
if (!$postId) {
    json_response(['ok' => false, 'error' => 'Комментарий не найден'], 404);
}

$del = $pdo->prepare('DELETE FROM comment_likes WHERE comment_id = ? AND user_id = ?');
$del->execute([$commentId, $me['id']]);
if ($del->rowCount() > 0) {
    $liked = false;
} else {
    $pdo->prepare('INSERT IGNORE INTO comment_likes (comment_id, user_id) VALUES (?, ?)')->execute([$commentId, $me['id']]);
    $liked = true;
}

$cnt = $pdo->prepare('SELECT COUNT(*) FROM comment_likes WHERE comment_id = ?');
$cnt->execute([$commentId]);
json_response(['ok' => true, 'liked' => $liked, 'count' => (int)$cnt->fetchColumn()]);
