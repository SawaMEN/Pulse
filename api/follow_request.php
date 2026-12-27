<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$followId = (int)($_POST['follow_id'] ?? 0);
$decision = $_POST['decision'] ?? '';

if ($decision === 'accept') {
    $upd = $pdo->prepare("UPDATE follows SET status = 'accepted' WHERE id = ? AND following_id = ? AND status = 'pending'");
    $upd->execute([$followId, $me['id']]);
    if ($upd->rowCount() === 0) {
        json_response(['ok' => false, 'error' => 'Заявка не найдена'], 404);
    }
    json_response(['ok' => true, 'message' => 'Заявка принята!']);
}

$del = $pdo->prepare("DELETE FROM follows WHERE id = ? AND following_id = ? AND status = 'pending'");
$del->execute([$followId, $me['id']]);
if ($del->rowCount() === 0) {
    json_response(['ok' => false, 'error' => 'Заявка не найдена'], 404);
}
json_response(['ok' => true, 'message' => 'Заявка отклонена.']);
