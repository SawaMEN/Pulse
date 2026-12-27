<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = current_user($pdo);
if (!$me) {
    http_response_code(401);
    exit;
}

$meId = (int)$me['id'];
$isAdmin = is_admin($me);
$partnerId = (int)($_GET['with'] ?? 0);
$groupChatId = (int)($_GET['gc'] ?? 0);
$afterId = (int)($_GET['after'] ?? 0);
$lastRtcId = isset($_GET['rtc_after']) ? max(0,(int)$_GET['rtc_after']) :
    (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM webrtc_signals WHERE receiver_id='.$meId)->fetchColumn();

if ($groupChatId > 0) {
    $chk = $pdo->prepare('SELECT 1 FROM group_chat_members WHERE chat_id = ? AND user_id = ?');
    $chk->execute([$groupChatId, $meId]);
    if (!$chk->fetchColumn()) {
        $groupChatId = 0;
    }
}

session_write_close();

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    ob_end_flush();
}

$sendEvent = static function (string $event, array $payload): void {
    echo "event: {$event}\n";
    echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
};

$sendEvent('cursor',['id'=>$lastRtcId]);
$started = time();
$lastBadgeHash = '';
$lastTyping = null;
$lastReadHash = '';
$interval = ($partnerId > 0 || $groupChatId > 0) ? 1 : 2;

while (!connection_aborted() && (time() - $started) < 22) {
    $counts = get_unread_counts($pdo, $meId, $isAdmin);
    $badgeHash = $counts['notifications'] . ':' . $counts['messages'] . ':' . $counts['requests'];
    if ($badgeHash !== $lastBadgeHash) {
        $lastBadgeHash = $badgeHash;
        $sendEvent('badges', [
            'notifications' => $counts['notifications'] + $counts['requests'],
            'messages'      => $counts['messages'],
        ]);
    }

    if ($groupChatId > 0) {
        $gStmt = $pdo->prepare("
            SELECT gm.id, gm.sender_id, u.full_name, gm.content, gm.attachment_path, gm.attachment_name, gm.attachment_type,
                   DATE_FORMAT(gm.created_at, '%H:%i') AS time_str
            FROM group_chat_messages gm JOIN users u ON u.id = gm.sender_id
            WHERE gm.chat_id = ? AND gm.id > ?
            ORDER BY gm.id ASC LIMIT 30
        ");
        $gStmt->execute([$groupChatId, $afterId]);
        if ($gMsgs = $gStmt->fetchAll()) {
            foreach ($gMsgs as &$m) {
                $m['attachment_url'] = !empty($m['attachment_path']) ? media_url($m['attachment_path']) : null;
                $afterId = max($afterId, (int)$m['id']);
            }
            unset($m);
            $pdo->prepare('UPDATE group_chat_members SET last_read_msg_id = GREATEST(last_read_msg_id, ?) WHERE chat_id = ? AND user_id = ?')->execute([$afterId, $groupChatId, $meId]);
            $sendEvent('messages', ['messages' => $gMsgs]);
        }
    } elseif ($partnerId > 0) {
        $pdo->prepare('UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0')
            ->execute([$partnerId, $meId]);

        $mStmt = $pdo->prepare("
            SELECT id, sender_id, receiver_id, content, attachment_path, attachment_name, attachment_type, is_read,
                   DATE_FORMAT(created_at, '%H:%i') AS time_str
            FROM messages
            WHERE id > ? AND ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?))
            ORDER BY id ASC LIMIT 30
        ");
        $mStmt->execute([$afterId, $meId, $partnerId, $partnerId, $meId]);
        if ($newMsgs = $mStmt->fetchAll()) {
            foreach ($newMsgs as &$m) {
                $m['attachment_url'] = !empty($m['attachment_path']) ? media_url($m['attachment_path']) : null;
                $afterId = max($afterId, (int)$m['id']);
            }
            unset($m);
            $sendEvent('messages', ['messages' => $newMsgs]);
        }

        $tStmt = $pdo->prepare('SELECT 1 FROM typing_status WHERE user_id = ? AND partner_id = ? AND updated_at >= DATE_SUB(NOW(), INTERVAL 4 SECOND)');
        $tStmt->execute([$partnerId, $meId]);
        $isTyping = (bool)$tStmt->fetchColumn();
        if ($isTyping !== $lastTyping) {
            $lastTyping = $isTyping;
            $sendEvent('typing', ['typing' => $isTyping]);
        }

        $rStmt = $pdo->prepare('SELECT id FROM messages WHERE sender_id = ? AND receiver_id = ? AND is_read = 1 ORDER BY id DESC LIMIT 40');
        $rStmt->execute([$meId, $partnerId]);
        $readIds = array_map('intval', $rStmt->fetchAll(PDO::FETCH_COLUMN));
        $readHash = implode(',', $readIds);
        if ($readHash !== $lastReadHash) {
            $lastReadHash = $readHash;
            $sendEvent('read_receipts', ['read_ids' => $readIds]);
        }
    }

    // WebRTC сигналы входящих звонков
    $rtcStmt = $pdo->prepare('SELECT w.id, w.sender_id, u.full_name AS sender_name, w.call_id, w.type, w.payload FROM webrtc_signals w JOIN users u ON u.id = w.sender_id WHERE w.receiver_id = ? AND w.id > ? ORDER BY w.id ASC LIMIT 10');
    $rtcStmt->execute([$meId, $lastRtcId]);
    foreach ($rtcStmt->fetchAll() as $sig) {
        $lastRtcId = max($lastRtcId, (int)$sig['id']);
        $sendEvent('webrtc', $sig);
    }

    sleep($interval);
}
