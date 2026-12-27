<?php
declare(strict_types=1);
require __DIR__.'/../includes/functions.php';
$me=require_api_post($pdo);
$id=(int)($_POST['post_id']??0);
if (is_user_muted($me) || !check_rate_limit($pdo,'publish','u_'.$me['id'],20,600))
    json_response(['ok'=>false,'error'=>'Публикация временно недоступна'],403);
$pdo->beginTransaction();
$q=$pdo->prepare("SELECT content FROM posts WHERE user_id=? AND id=? AND status IN ('draft','scheduled') FOR UPDATE");
$q->execute([$me['id'],$id]);
$content=$q->fetchColumn();
if ($content===false || contains_banned_words($pdo,$content)) {
    $pdo->rollBack();
    json_response(['ok'=>false,'error'=>'Проверьте запись и её статус'],422);
}
$pdo->prepare("UPDATE posts SET status='published',published_at=NOW(),created_at=NOW() WHERE id=?")->execute([$id]);
sync_post_hashtags($pdo,$id,$content);
$pdo->commit();
notify_mentions($pdo,(int)$me['id'],$content,$id);
json_response(['ok'=>true,'redirect'=>post_url($id)]);
