<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? '';
$curSid = session_id();

if ($action === 'revoke_others') {
    $stmt = $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ? AND session_id != ?');
    $stmt->execute([$me['id'], $curSid]);
    json_response(['ok' => true, 'revoked' => $stmt->rowCount()]);
}

if ($action === 'revoke_one') {
    $sid = trim((string)($_POST['sid'] ?? ''));
    if ($sid === '' || $sid === $curSid) {
        json_response(['ok' => false, 'error' => 'Нельзя завершить текущий сеанс этим способом'], 422);
    }
    $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ? AND session_id = ?')->execute([$me['id'], $sid]);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'error' => 'Неизвестное действие'], 400);
