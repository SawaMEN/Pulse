<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;
$mode = $_GET['mode'] ?? 'all';
$beforeId = max(0, (int)($_GET['before_id'] ?? 0));
$offset = max(0, (int)($_GET['offset'] ?? 0));
$perPage = 15;

if (in_array($mode, ['following', 'bookmarks'], true) && !$me) {
    json_response(['ok' => false, 'error' => 'Требуется авторизация'], 401);
}

$posts = match ($mode) {
    'group' => fetch_posts($pdo,$viewerId,'p.group_id = :gid',[':gid'=>(int)($_GET['group_id']??0)],$perPage+1,0,false,false,$offset,true),
    'popular' => fetch_posts($pdo, $viewerId, '1=1', [], $perPage + 1, 0, false, true, $offset),
    'following' => fetch_posts(
        $pdo, $viewerId,
        "(p.user_id = :m1 OR p.user_id IN (SELECT following_id FROM follows WHERE follower_id = :m2 AND status = 'accepted') OR p.group_id IN (SELECT group_id FROM group_members WHERE user_id = :m3))",
        [':m1' => $viewerId, ':m2' => $viewerId, ':m3' => $viewerId], $perPage + 1, $beforeId
    ),
    'user' => fetch_posts($pdo, $viewerId, 'p.user_id = :uid', [':uid' => (int)($_GET['user_id'] ?? 0)], $perPage + 1, 0, false, false, $offset, true),
    'bookmarks' => fetch_posts($pdo, $viewerId, 'p.id IN (SELECT post_id FROM bookmarks WHERE user_id = :buid)', [':buid' => $viewerId], $perPage + 1, $beforeId),
    'tag' => fetch_posts(
        $pdo, $viewerId,
        'p.id IN (SELECT ph.post_id FROM post_hashtags ph JOIN hashtags h ON h.id = ph.hashtag_id WHERE h.tag = :htag)',
        [':htag' => mb_strtolower(ltrim(trim((string)($_GET['tag'] ?? '')), '#'), 'UTF-8')], $perPage + 1, $beforeId
    ),
    'search' => fetch_posts($pdo, $viewerId, 'p.content LIKE :q', [':q' => '%' . trim((string)($_GET['q'] ?? '')) . '%'], $perPage + 1, $beforeId),
    default => fetch_posts($pdo, $viewerId, '1=1', [], $perPage + 1, $beforeId),
};

$hasMore = count($posts) > $perPage;
if ($hasMore) {
    $posts = array_slice($posts, 0, $perPage);
}

ob_start();
foreach ($posts as $post) {
    require __DIR__ . '/../includes/post_card.php';
}
$html = ob_get_clean();

json_response([
    'ok'             => true,
    'html'           => $html,
    'has_more'       => $hasMore,
    'next_before_id' => $posts ? (int)end($posts)['id'] : 0,
    'next_offset'    => $offset + count($posts),
]);
