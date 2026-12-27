<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$action = $_POST['action'] ?? 'create';

if ($action === 'create') {
    if (is_user_muted($me)) {
        json_response(['ok' => false, 'error' => 'Вы в режиме «только чтение» (мут).'], 403);
    }
    if (!check_rate_limit($pdo, 'story', 'u_' . $me['id'], 10, 3600)) {
        json_response(['ok' => false, 'error' => 'Можно публиковать не более 10 историй в час.'], 429);
    }

    $caption = trim((string)($_POST['caption'] ?? ''));
    if ($bad = contains_banned_words($pdo, $caption)) {
        json_response(['ok' => false, 'error' => 'Отклонено автофильтром (' . $bad . ')'], 422);
    }
    $allowedBg = [
        'linear-gradient(135deg, #6366f1, #ec4899)',
        'linear-gradient(135deg, #0ea5e9, #10b981)',
        'linear-gradient(135deg, #f59e0b, #ef4444)',
        'linear-gradient(135deg, #8b5cf6, #3b82f6)',
        'linear-gradient(135deg, #111827, #334155)',
    ];
    $bgStyle = trim((string)($_POST['bg_style'] ?? $allowedBg[0]));
    if (!in_array($bgStyle, $allowedBg, true)) {
        $bgStyle = $allowedBg[0];
    }

    $imgPath = null;
    $videoPath = null;
    $file = $_FILES['image'] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (in_array($ext, ['mp4', 'webm', 'mov'], true)) {
            $vUp = upload_video($file);
            if (!$vUp['ok']) {
                json_response(['ok' => false, 'error' => $vUp['error']], 422);
            }
            $videoPath = $vUp['path'];
        } else {
            $iUp = upload_image($file, 'stories', 8388608, 1440);
            if (!$iUp['ok']) {
                json_response(['ok' => false, 'error' => $iUp['error']], 422);
            }
            $imgPath = $iUp['path'];
        }
    }

    if ($caption === '' && !$imgPath && !$videoPath) {
        json_response(['ok' => false, 'error' => 'Добавьте фото/видео или напишите текст для истории.'], 422);
    }
    if (mb_strlen($caption, 'UTF-8') > 300) {
        json_response(['ok' => false, 'error' => 'Текст истории не должен превышать 300 символов.'], 422);
    }

    $pdo->prepare('INSERT INTO stories (user_id, image_path, video_path, caption, bg_style, expires_at) VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))')
        ->execute([(int)$me['id'], $imgPath, $videoPath, $caption, $bgStyle]);
    json_response(['ok' => true, 'story_id' => (int)$pdo->lastInsertId()]);
}

if ($action === 'view') {
    $storyId = (int)($_POST['story_id'] ?? 0);
    if ($storyId > 0) {
        $pdo->prepare('INSERT IGNORE INTO story_views (story_id, user_id) VALUES (?, ?)')->execute([$storyId, (int)$me['id']]);
    }
    json_response(['ok' => true]);
}

if ($action === 'delete') {
    $storyId = (int)($_POST['story_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT user_id, image_path, video_path FROM stories WHERE id = ?');
    $stmt->execute([$storyId]);
    $story = $stmt->fetch();
    if (!$story || ((int)$story['user_id'] !== (int)$me['id'] && !is_admin($me))) {
        json_response(['ok' => false, 'error' => 'Нет прав на удаление'], 403);
    }
    delete_uploaded_file($story['image_path'] ?? null);
    delete_uploaded_file($story['video_path'] ?? null);
    $pdo->prepare('DELETE FROM stories WHERE id = ?')->execute([$storyId]);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'error' => 'Неизвестное действие'], 400);
