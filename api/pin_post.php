<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$postId = (int)($_POST['post_id'] ?? 0);

$stmt = $pdo->prepare("SELECT id, user_id, group_id, is_pinned FROM posts WHERE id = ? AND status = 'published'");
$stmt->execute([$postId]);
$post = $stmt->fetch();
if (!$post || (int)$post['user_id'] !== (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Нет прав на закрепление этого поста'], 403);
}

$newPinned = empty($post['is_pinned']) ? 1 : 0;
if ($newPinned === 1) {
    if (!empty($post['group_id'])) {
        $pdo->prepare('UPDATE posts SET is_pinned = 0 WHERE group_id = ?')->execute([$post['group_id']]);
    } else {
        $pdo->prepare('UPDATE posts SET is_pinned = 0 WHERE user_id = ? AND group_id IS NULL')->execute([$me['id']]);
    }
}
$pdo->prepare('UPDATE posts SET is_pinned = ? WHERE id = ?')->execute([$newPinned, $postId]);

json_response(['ok' => true, 'pinned' => (bool)$newPinned]);
