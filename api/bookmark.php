<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$postId = (int)($_POST['post_id'] ?? 0);
require_visible_post($pdo, (int)$me['id'], $postId);

$del = $pdo->prepare('DELETE FROM bookmarks WHERE user_id = ? AND post_id = ?');
$del->execute([$me['id'], $postId]);
if ($del->rowCount() > 0) {
    json_response(['ok' => true, 'bookmarked' => false]);
}

$pdo->prepare('INSERT IGNORE INTO bookmarks (user_id, post_id) VALUES (?, ?)')->execute([$me['id'], $postId]);
json_response(['ok' => true, 'bookmarked' => true]);
