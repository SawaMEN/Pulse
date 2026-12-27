<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$receiverId = (int)($_POST['receiver_id'] ?? 0);
$callId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['call_id'] ?? ''));
$type = (string)($_POST['type'] ?? '');
$payload = (string)($_POST['payload'] ?? '{}');

if ($receiverId <= 0 || $receiverId === (int)$me['id'] || $callId === '' || !in_array($type, ['offer', 'answer', 'candidate', 'hangup', 'ring'], true)) {
    json_response(['ok' => false, 'error' => 'Некорректный WebRTC сигнал'], 422);
}
if (is_blocked_between($pdo, (int)$me['id'], $receiverId)) {
    json_response(['ok' => false, 'error' => 'Звонок недоступен'], 403);
}

if (strlen($callId) > 64 || strlen($payload) > 65536 || !is_array(json_decode($payload, true))) {
    json_response(['ok' => false, 'error' => 'Invalid signal payload'], 422);
}
if (!check_rate_limit($pdo, 'webrtc', 'u_' . $me['id'], 240, 60)) {
    json_response(['ok' => false, 'error' => 'Too many signals'], 429);
}
$recipient = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND is_banned = 0');
$recipient->execute([$receiverId]);
if (!$recipient->fetchColumn()) {
    json_response(['ok' => false, 'error' => 'Recipient unavailable'], 404);
}
$pdo->prepare('INSERT INTO webrtc_signals (sender_id, receiver_id, call_id, type, payload) VALUES (?, ?, ?, ?, ?)')
    ->execute([(int)$me['id'], $receiverId, $callId, $type, $payload]);

realtime_publish('user#' . $receiverId, 'webrtc', [
    'sender_id'   => (int)$me['id'],
    'sender_name' => $me['full_name'],
    'call_id'     => $callId,
    'type'        => $type,
    'payload'     => $payload,
]);

json_response(['ok' => true]);
