<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
if (!$me) {
    http_response_code(401);
    exit('Unauthorized');
}

$rel = ltrim(str_replace('\\', '/', (string)($_GET['path'] ?? '')), '/');
if (!preg_match('#^uploads/(chat|voice)/[a-zA-Z0-9._-]+$#', $rel) || str_contains($rel, '..')) {
    http_response_code(400);
    exit('Invalid path');
}

// Проверяем права: пользователь должен быть участником личного или группового чата, где прикреплён файл, либо админом
$allowed = is_admin($me);
if (!$allowed) {
    $dStmt = $pdo->prepare('SELECT 1 FROM messages WHERE attachment_path = ? AND (sender_id = ? OR receiver_id = ?) LIMIT 1');
    $dStmt->execute([$rel, $me['id'], $me['id']]);
    if ($dStmt->fetchColumn()) {
        $allowed = true;
    } else {
        $gStmt = $pdo->prepare('
            SELECT 1 FROM group_chat_messages gm
            JOIN group_chat_members mem ON mem.chat_id = gm.chat_id
            WHERE gm.attachment_path = ? AND mem.user_id = ? LIMIT 1
        ');
        $gStmt->execute([$rel, $me['id']]);
        $allowed = (bool)$gStmt->fetchColumn();
    }
}

if (!$allowed) {
    http_response_code(403);
    exit('Forbidden');
}

$fullPath = __DIR__ . '/' . $rel;
if (!is_file($fullPath)) {
    http_response_code(404);
    exit('Not found');
}

$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mimeMap = [
    'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
    'webm' => 'audio/webm', 'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav',
    'pdf'  => 'application/pdf', 'txt' => 'text/plain; charset=utf-8', 'zip' => 'application/zip',
];
$mime = $mimeMap[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$mode = $config['media_send_mode'] ?? 'php';
if ($mode === 'x-accel') {
    header('X-Accel-Redirect: /_protected_uploads/' . substr($rel, strlen('uploads/')));
    exit;
}
if ($mode === 'x-sendfile') {
    header('X-Sendfile: ' . $fullPath);
    exit;
}

header('Content-Length: ' . (string)filesize($fullPath));
readfile($fullPath);
exit;
