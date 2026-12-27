<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$postId = (int)($_POST['post_id'] ?? 0);

$stmt = $pdo->prepare('SELECT user_id FROM posts WHERE id = ?');
$stmt->execute([$postId]);
$ownerId = $stmt->fetchColumn();

if (!$ownerId || ((int)$ownerId !== (int)$me['id'] && !is_admin($me))) {
    json_response(['ok' => false, 'error' => 'Нет прав на удаление'], 403);
}

delete_post_completely($pdo, $postId);
json_response(['ok' => true]);
