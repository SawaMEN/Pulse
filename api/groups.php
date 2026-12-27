<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? 'toggle_join';
$groupId = (int)($_POST['group_id'] ?? 0);

$gStmt = $pdo->prepare('SELECT id, owner_id FROM `groups` WHERE id = ?');
$gStmt->execute([$groupId]);
$group = $gStmt->fetch();
if (!$group) {
    json_response(['ok' => false, 'error' => 'Сообщество не найдено'], 404);
}

if ($action === 'toggle_role') {
    if ((int)$group['owner_id'] !== (int)$me['id']) {
        json_response(['ok' => false, 'error' => 'Только владелец может менять роли'], 403);
    }
    $targetUid = (int)($_POST['user_id'] ?? 0);
    $pdo->prepare("UPDATE group_members SET role = IF(role = 'editor', 'member', 'editor') WHERE group_id = ? AND user_id = ? AND role != 'owner'")
        ->execute([$groupId, $targetUid]);
    $newRole = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ?');
    $newRole->execute([$groupId, $targetUid]);
    json_response(['ok' => true, 'role' => (string)$newRole->fetchColumn()]);
}

if ((int)$group['owner_id'] === (int)$me['id']) {
    json_response(['ok' => false, 'error' => 'Владелец не может покинуть своё сообщество'], 422);
}

$del = $pdo->prepare("DELETE FROM group_members WHERE group_id = ? AND user_id = ? AND role != 'owner'");
$del->execute([$groupId, $me['id']]);
$joined = false;
if ($del->rowCount() === 0) {
    $pdo->prepare("INSERT IGNORE INTO group_members (group_id, user_id, role) VALUES (?, ?, 'member')")->execute([$groupId, $me['id']]);
    $joined = true;
}

$cnt = $pdo->prepare('SELECT COUNT(*) FROM group_members WHERE group_id = ?');
$cnt->execute([$groupId]);
json_response(['ok' => true, 'joined' => $joined, 'members_count' => (int)$cnt->fetchColumn()]);
