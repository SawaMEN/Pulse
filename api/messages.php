<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? 'send';

if ($action === 'edit') {
    $msgId = (int)($_POST['message_id'] ?? 0);
    $content = trim((string)($_POST['content'] ?? ''));
    if ($content === '' || mb_strlen($content, 'UTF-8') > 2000) {
        json_response(['ok' => false, 'error' => 'Сообщение должно быть от 1 до 2000 символов'], 422);
    }
    if ($bad = contains_banned_words($pdo, $content)) {
        json_response(['ok' => false, 'error' => 'Отклонено автофильтром (' . $bad . ')'], 422);
    }
    $upd = $pdo->prepare('UPDATE messages SET content = ?, updated_at = NOW() WHERE id = ? AND sender_id = ? AND is_deleted = 0');
    $upd->execute([$content, $msgId, $me['id']]);
    if ($upd->rowCount() === 0) {
        json_response(['ok' => false, 'error' => 'Сообщение не найдено или нет прав'], 403);
    }
    json_response(['ok' => true, 'content' => $content, 'html' => nl2br(e($content))]);
}

if ($action === 'delete') {
    $msgId = (int)($_POST['message_id'] ?? 0);
    $st = $pdo->prepare('SELECT attachment_path FROM messages WHERE id = ? AND sender_id = ?');
    $st->execute([$msgId, $me['id']]);
    $row = $st->fetch();
    if (!$row) {
        json_response(['ok' => false, 'error' => 'Нет прав на удаление'], 403);
    }
    delete_uploaded_file($row['attachment_path'] ?? null);
    $pdo->prepare("UPDATE messages SET content = '', attachment_path = NULL, attachment_name = NULL, attachment_type = NULL, is_deleted = 1, updated_at = NOW() WHERE id = ?")
        ->execute([$msgId]);
    json_response(['ok' => true]);
}

if ($action === 'react') {
    $msgId = (int)($_POST['message_id'] ?? 0);
    $emoji = trim((string)($_POST['emoji'] ?? '❤️'));
    if (!in_array($emoji, ['❤️', '👍', '🔥', '😂', '😮', '😢'], true)) {
        $emoji = '❤️';
    }
    $chk = $pdo->prepare('SELECT 1 FROM messages WHERE id = ? AND (sender_id = ? OR receiver_id = ?) AND is_deleted = 0');
    $chk->execute([$msgId, $me['id'], $me['id']]);
    if (!$chk->fetchColumn()) {
        json_response(['ok' => false, 'error' => 'Сообщение не найдено'], 404);
    }
    $cur = $pdo->prepare('SELECT emoji FROM message_reactions WHERE message_id = ? AND user_id = ?');
    $cur->execute([$msgId, $me['id']]);
    $existing = $cur->fetchColumn();
    if ($existing === $emoji) {
        $pdo->prepare('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?')->execute([$msgId, $me['id']]);
    } else {
        $pdo->prepare('INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)')
            ->execute([$msgId, $me['id'], $emoji]);
    }
    $all = $pdo->prepare('SELECT emoji, COUNT(*) FROM message_reactions WHERE message_id = ? GROUP BY emoji');
    $all->execute([$msgId]);
    json_response(['ok' => true, 'reactions' => array_map('intval', $all->fetchAll(PDO::FETCH_KEY_PAIR))]);
}

// Отправка нового сообщения
if (is_user_muted($me)) {
    json_response(['ok' => false, 'error' => 'Вы находитесь в режиме «только чтение» (мут).'], 403);
}
if (!check_rate_limit($pdo, 'chat_msg', 'u_' . $me['id'], 60, 60)) {
    json_response(['ok' => false, 'error' => 'Слишком частая отправка сообщений.'], 429);
}

$partnerId = (int)($_POST['partner_id'] ?? 0);
$replyToId = (int)($_POST['reply_to_id'] ?? 0);
$content = trim((string)($_POST['content'] ?? ''));

if ($partnerId <= 0 || $partnerId === (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Некорректный получатель'], 422);
}
if (is_blocked_between($pdo, (int)$me['id'], $partnerId)) {
    json_response(['ok' => false, 'error' => 'Нельзя отправить сообщение этому пользователю'], 403);
}
if ($bad = contains_banned_words($pdo, $content)) {
    json_response(['ok' => false, 'error' => 'Сообщение отклонено автофильтром (' . $bad . ')'], 422);
}

if (mb_strlen($content, 'UTF-8') > 2000) {
    json_response(['ok' => false, 'error' => 'Message too long'], 422);
}
$recipient = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND is_banned = 0');
$recipient->execute([$partnerId]);
if (!$recipient->fetchColumn()) {
    json_response(['ok' => false, 'error' => 'Recipient unavailable'], 404);
}
$attach = upload_chat_attachment($_FILES['attachment'] ?? []);
if (!$attach['ok']) {
    json_response(['ok' => false, 'error' => $attach['error']], 422);
}
if ($content === '' && empty($attach['path'])) {
    json_response(['ok' => false, 'error' => 'Введите сообщение или прикрепите файл'], 422);
}
if (mb_strlen($content, 'UTF-8') > 2000) {
    json_response(['ok' => false, 'error' => 'Сообщение не может превышать 2000 символов'], 422);
}

$validReplyId = null;
$replyAuthor = null;
$replySnippet = null;
if ($replyToId > 0) {
    $rStmt = $pdo->prepare('SELECT m.id, m.content, u.full_name FROM messages m JOIN users u ON u.id = m.sender_id WHERE m.id = ? AND ((m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?)) LIMIT 1');
    $rStmt->execute([$replyToId, $me['id'], $partnerId, $partnerId, $me['id']]);
    if ($rRow = $rStmt->fetch()) {
        $validReplyId = (int)$rRow['id'];
        $replyAuthor = $rRow['full_name'];
        $replySnippet = mb_strimwidth((string)$rRow['content'], 0, 80, '…');
    }
}

$pdo->prepare(
    'INSERT INTO messages (sender_id, receiver_id, reply_to_id, content, attachment_path, attachment_name, attachment_type) VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([$me['id'], $partnerId, $validReplyId, $content, $attach['path'], $attach['name'], $attach['type']]);
$msgId = (int)$pdo->lastInsertId();

$pdo->prepare('DELETE FROM typing_status WHERE user_id = ? AND partner_id = ?')->execute([$me['id'], $partnerId]);

$msgPayload = [
    'id'              => $msgId,
    'sender_id'       => (int)$me['id'],
    'reply_to_id'     => $validReplyId,
    'reply_author'    => $replyAuthor,
    'reply_content'   => $replySnippet,
    'content'         => $content,
    'attachment_url'  => !empty($attach['path']) ? media_url($attach['path']) : null,
    'attachment_name' => $attach['name'],
    'attachment_type' => $attach['type'],
    'is_read'         => 0,
    'time_str'        => date('H:i'),
];

realtime_publish('user#' . $partnerId, 'direct_message', $msgPayload);
json_response(['ok' => true, 'message' => $msgPayload]);
