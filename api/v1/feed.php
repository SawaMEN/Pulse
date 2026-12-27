<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';

$me = null;
if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $me = require_bearer_auth($pdo);
}
$viewerId = $me ? (int)$me['id'] : 0;
$mode = $_GET['mode'] ?? 'all';
$beforeId = max(0, (int)($_GET['before_id'] ?? 0));
$offset = max(0, (int)($_GET['offset'] ?? 0));
$limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

if ($mode === 'following' && !$me) {
    json_response(['ok' => false, 'error' => 'Bearer token required for following feed'], 401);
}

$posts = match ($mode) {
    'popular'   => fetch_posts($pdo, $viewerId, '1=1', [], $limit, 0, false, true, $offset),
    'following' => fetch_posts($pdo, $viewerId, "(p.user_id = :m1 OR p.user_id IN (SELECT following_id FROM follows WHERE follower_id = :m2 AND status = 'accepted'))", [':m1' => $viewerId, ':m2' => $viewerId], $limit, $beforeId),
    default     => fetch_posts($pdo, $viewerId, '1=1', [], $limit, $beforeId),
};

$items = array_map(static fn(array $p): array => [
    'id'             => (int)$p['id'],
    'content'        => $p['content'],
    'media'          => array_map(static fn($m) => absolute_url(ltrim(media_url($m), '/')), $p['media'] ?? []),
    'video'          => !empty($p['video_path']) ? absolute_url(ltrim(media_url($p['video_path']), '/')) : null,
    'likes_count'    => (int)$p['likes_count'],
    'comments_count' => (int)$p['comments_count'],
    'reposts_count'  => (int)$p['reposts_count'],
    'hot_score'      => (float)$p['hot_score'],
    'user_reaction'  => $p['user_reaction'],
    'created_at'     => $p['created_at'],
    'author'         => [
        'id'          => (int)$p['user_id'],
        'username'    => $p['username'],
        'full_name'   => $p['full_name'],
        'is_verified' => (bool)$p['is_verified'],
    ],
], $posts);

json_response([
    'ok'             => true,
    'items'          => $items,
    'next_before_id' => $posts ? (int)end($posts)['id'] : 0,
    'next_offset'    => $offset + count($items),
]);
