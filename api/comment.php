<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);

if (($_POST['action'] ?? 'create') === 'delete') {
    $commentId = (int)($_POST['comment_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id, post_id, user_id FROM comments WHERE id = ?');
    $stmt->execute([$commentId]);
    $c = $stmt->fetch();
    if (!$c || ((int)$c['user_id'] !== (int)$me['id'] && !is_admin($me))) {
        json_response(['ok' => false, 'error' => 'Нет прав на удаление'], 403);
    }
    $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([$commentId]);
    recalc_post_stats($pdo, (int)$c['post_id']);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ?');
    $cnt->execute([$c['post_id']]);
    json_response(['ok' => true, 'count' => (int)$cnt->fetchColumn()]);
}

if (is_user_muted($me)) {
    json_response(['ok' => false, 'error' => 'Вы в режиме «только чтение» (мут).'], 403);
}
if (!check_rate_limit($pdo, 'comment', 'u_' . $me['id'], 30, 300)) {
    json_response(['ok' => false, 'error' => 'Слишком много комментариев. Подождите пару минут.'], 429);
}

$postId = (int)($_POST['post_id'] ?? 0);
require_visible_post($pdo, (int)$me['id'], $postId);
$parentId = (int)($_POST['parent_id'] ?? 0);
$content = trim((string)($_POST['content'] ?? ''));

if ($bad = contains_banned_words($pdo, $content)) {
    json_response(['ok' => false, 'error' => 'Комментарий отклонен автофильтром (' . $bad . ')'], 422);
}
if ($content === '' || mb_strlen($content, 'UTF-8') > 1000) {
    json_response(['ok' => false, 'error' => 'Комментарий должен быть от 1 до 1000 символов'], 422);
}

$postStmt = $pdo->prepare('SELECT id, user_id FROM posts WHERE id = ?');
$postStmt->execute([$postId]);
$post = $postStmt->fetch();
if (!$post || is_blocked_between($pdo, (int)$me['id'], (int)$post['user_id'])) {
    json_response(['ok' => false, 'error' => 'Пост не найден или доступ ограничен'], 404);
}

$validParent = null;
$parentAuthorId = null;
if ($parentId > 0) {
    $pChk = $pdo->prepare('SELECT id, user_id, parent_id FROM comments WHERE id = ? AND post_id = ?');
    $pChk->execute([$parentId, $postId]);
    if ($pRow = $pChk->fetch()) {
        $validParent = !empty($pRow['parent_id']) ? (int)$pRow['parent_id'] : (int)$pRow['id'];
        $parentAuthorId = (int)$pRow['user_id'];
    }
}

$pdo->prepare('INSERT INTO comments (post_id, user_id, parent_id, content) VALUES (?, ?, ?, ?)')
    ->execute([$postId, $me['id'], $validParent, $content]);
$commentId = (int)$pdo->lastInsertId();
recalc_post_stats($pdo, $postId);

create_notification($pdo, (int)$post['user_id'], (int)$me['id'], 'comment', $postId);
if ($parentAuthorId && $parentAuthorId !== (int)$post['user_id']) {
    create_notification($pdo, $parentAuthorId, (int)$me['id'], 'comment', $postId);
}
notify_mentions($pdo, (int)$me['id'], $content, $postId);

$cnt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ?');
$cnt->execute([$postId]);

$cmData = [
    'id'          => $commentId,
    'user_id'     => (int)$me['id'],
    'username'    => $me['username'],
    'full_name'   => $me['full_name'],
    'avatar'      => $me['avatar'],
    'cover_color' => $me['cover_color'],
    'is_verified' => $me['is_verified'],
    'content'     => $content,
    'created_at'  => '',
    'likes_count' => 0,
    'is_liked'    => false,
];

$inner = render_comment_html($cmData, $postId, $me, (bool)$validParent);
$html = $validParent ? $inner : ('<div class="comment-thread" data-comment-id="' . $commentId . '">' . $inner . '</div>');

json_response([
    'ok'        => true,
    'html'      => $html,
    'parent_id' => $validParent,
    'count'     => (int)$cnt->fetchColumn(),
]);
