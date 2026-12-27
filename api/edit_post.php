<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$postId = (int)($_POST['post_id'] ?? 0);
$content = trim((string)($_POST['content'] ?? ''));

if ($bad = contains_banned_words($pdo, $content)) {
    json_response(['ok' => false, 'error' => 'Текст отклонен автофильтром (' . $bad . ')'], 422);
}
if (mb_strlen($content, 'UTF-8') > 3000) {
    json_response(['ok' => false, 'error' => 'Пост не может превышать 3000 символов'], 422);
}

$stmt = $pdo->prepare('
    SELECT p.user_id, p.repost_of_id, p.video_path,
           EXISTS(SELECT 1 FROM post_media pm WHERE pm.post_id = p.id) AS has_media,
           EXISTS(SELECT 1 FROM polls pl WHERE pl.post_id = p.id) AS has_poll
    FROM posts p WHERE p.id = ?
');
$stmt->execute([$postId]);
$post = $stmt->fetch();

if (!$post || (int)$post['user_id'] !== (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Нет прав на редактирование'], 403);
}
if ($content === '' && empty($post['has_media']) && empty($post['video_path']) && empty($post['has_poll']) && empty($post['repost_of_id'])) {
    json_response(['ok' => false, 'error' => 'Текст поста не может быть пустым'], 422);
}

$pdo->prepare('UPDATE posts SET content = ?, updated_at = NOW() WHERE id = ?')->execute([$content, $postId]);
sync_post_hashtags($pdo, $postId, $content);
if ($content !== '') {
    require_once __DIR__ . '/../includes/opengraph.php';
    if ($u = og_extract_first_url($content)) {
        og_fetch_and_cache($pdo, $u);
    }
}

json_response(['ok' => true, 'raw' => $content, 'html' => format_post_text($content)]);
