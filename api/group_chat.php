<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? 'send';

if ($action === 'create') {
    $title = trim((string)($_POST['title'] ?? ''));
    $members = array_map('intval', (array)($_POST['members'] ?? []));
    $members = array_values(array_unique(array_filter($members, static fn($id) => $id > 0 && $id !== (int)$me['id'])));

    if (mb_strlen($title, 'UTF-8') < 2 || mb_strlen($title, 'UTF-8') > 100) {
        json_response(['ok' => false, 'error' => 'Название беседы должно быть от 2 до 100 символов.'], 422);
    }
    if (count($members) < 1) {
        json_response(['ok' => false, 'error' => 'Выберите хотя бы одного участника.'], 422);
    }

    $allowed = $pdo->prepare('SELECT id FROM users WHERE id=? AND is_banned=0');
    foreach (array_slice($members,0,50) as $uid) {
        $allowed->execute([$uid]);
        if (!$allowed->fetchColumn() || is_blocked_between($pdo,(int)$me['id'],$uid))
            json_response(['ok'=>false,'error'=>'Участник недоступен'],422);
    }
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO group_chats (title, owner_id) VALUES (?, ?)')->execute([$title, $me['id']]);
    $chatId = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare('INSERT IGNORE INTO group_chat_members (chat_id, user_id) VALUES (?, ?)');
    $ins->execute([$chatId, $me['id']]);
    foreach (array_slice($members, 0, 50) as $uid) {
        $ins->execute([$chatId, $uid]);
    }
    $pdo->commit();
    json_response(['ok' => true, 'chat_id' => $chatId, 'redirect' => base_url('messages.php?gc=' . $chatId)]);
}

if ($action === 'leave') {
    $chatId = (int)($_POST['chat_id'] ?? 0);
    $pdo->prepare('DELETE FROM group_chat_members WHERE chat_id = ? AND user_id = ?')->execute([$chatId, $me['id']]);
    json_response(['ok' => true, 'redirect' => base_url('messages.php')]);
}

// Отправка сообщения в групповой чат
if (!check_rate_limit($pdo, 'group_chat_msg', 'u_' . $me['id'], 60, 60)) {
    json_response(['ok' => false, 'error' => 'Слишком частая отправка сообщений.'], 429);
}

$chatId = (int)($_POST['chat_id'] ?? 0);
$chk = $pdo->prepare('SELECT 1 FROM group_chat_members WHERE chat_id = ? AND user_id = ?');
$chk->execute([$chatId, $me['id']]);
if (!$chk->fetchColumn()) {
    json_response(['ok' => false, 'error' => 'Вы не являетесь участником этой беседы'], 403);
}

$content = trim((string)($_POST['content'] ?? ''));
$attach = upload_chat_attachment($_FILES['attachment'] ?? []);
if (!$attach['ok']) {
    json_response(['ok' => false, 'error' => $attach['error']], 422);
}
if ($content === '' && empty($attach['path'])) {
    json_response(['ok' => false, 'error' => 'Введите сообщение или прикрепите файл'], 422);
}

$pdo->prepare(
    'INSERT INTO group_chat_messages (chat_id, sender_id, content, attachment_path, attachment_name, attachment_type) VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$chatId, $me['id'], mb_substr($content, 0, 2000, 'UTF-8'), $attach['path'], $attach['name'], $attach['type']]);
$msgId = (int)$pdo->lastInsertId();

$payload = [
    'id'              => $msgId,
    'sender_id'       => (int)$me['id'],
    'full_name'       => $me['full_name'],
    'content'         => $content,
    'attachment_url'  => !empty($attach['path']) ? media_url($attach['path']) : null,
    'attachment_name' => $attach['name'],
    'attachment_type' => $attach['type'],
    'time_str'        => date('H:i'),
];

realtime_publish('gchat#' . $chatId, 'group_message', $payload);
json_response(['ok' => true, 'message' => $payload]);
