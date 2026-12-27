<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'export') {
    $me = require_login($pdo);
    $uid = (int)$me['id'];

    $fetchAll = static function (PDO $pdo, string $sql, array $params): array {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return $s->fetchAll();
    };

    $export = [
        'exported_at' => date('c'),
        'profile'     => $me,
        'posts'       => $fetchAll($pdo, 'SELECT id, content, video_path, repost_of_id, created_at, updated_at FROM posts WHERE user_id = ? ORDER BY id DESC', [$uid]),
        'comments'    => $fetchAll($pdo, 'SELECT id, post_id, parent_id, content, created_at FROM comments WHERE user_id = ? ORDER BY id DESC', [$uid]),
        'likes'       => $fetchAll($pdo, 'SELECT post_id, reaction, created_at FROM likes WHERE user_id = ?', [$uid]),
        'bookmarks'   => $fetchAll($pdo, 'SELECT post_id, created_at FROM bookmarks WHERE user_id = ?', [$uid]),
        'messages'    => $fetchAll($pdo, 'SELECT id, sender_id, receiver_id, content, attachment_name, created_at FROM messages WHERE sender_id = ? OR receiver_id = ? ORDER BY id DESC LIMIT 2000', [$uid, $uid]),
    ];

    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $fnameBase = 'pulse_export_' . $me['username'] . '_' . date('Ymd');

    if (class_exists('ZipArchive')) {
        $tmpZip = tempnam(sys_get_temp_dir(), 'pulse_exp_');
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::OVERWRITE) === true) {
            $zip->addFromString('account_data.json', (string)$json);
            $zip->close();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $fnameBase . '.zip"');
            header('Content-Length: ' . (string)filesize($tmpZip));
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        }
        @unlink($tmpZip);
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fnameBase . '.json"');
    echo $json;
    exit;
}

$me = require_api_post($pdo);
if (($_POST['action'] ?? '') === 'delete') {
    $pwd = (string)($_POST['password'] ?? '');
    $st = $pdo->prepare('SELECT password_hash, avatar FROM users WHERE id = ?');
    $st->execute([$me['id']]);
    $row = $st->fetch();
    if (!$row || !password_verify($pwd, (string)$row['password_hash'])) {
        json_response(['ok' => false, 'error' => 'Неверный пароль. Удаление отменено.'], 403);
    }

    // Удаляем все загруженные пользователем файлы
    delete_uploaded_file($row['avatar'] ?? null);
    $pIds = $pdo->prepare('SELECT id FROM posts WHERE user_id = ?');
    $pIds->execute([$me['id']]);
    foreach ($pIds->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        delete_post_completely($pdo, (int)$pid);
    }
    $sImgs = $pdo->prepare('SELECT image_path FROM stories WHERE user_id = ? AND image_path IS NOT NULL');
    $sImgs->execute([$me['id']]);
    foreach ($sImgs->fetchAll(PDO::FETCH_COLUMN) as $img) {
        delete_uploaded_file($img);
    }

    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$me['id']]);
    $_SESSION = [];
    session_destroy();
    json_response(['ok' => true, 'redirect' => base_url('login.php')]);
}

json_response(['ok' => false, 'error' => 'Неизвестное действие'], 400);
