<?php
declare(strict_types=1);

function queue_dispatch(PDO $pdo, array $config, string $type, array $payload): bool
{
    if (($config['queue_driver'] ?? 'sync') === 'database' || $type === 'video_transcode') {
        $stmt = $pdo->prepare("INSERT INTO jobs (queue, type, payload, status, available_at) VALUES ('default', ?, ?, 'pending', NOW())");
        $stmt->execute([$type, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        return true;
    }
    return queue_execute_job($pdo, $config, $type, $payload);
}

function queue_execute_job(PDO $pdo, array $config, string $type, array $payload): bool
{
    if ($type === 'mail') {
        require_once __DIR__ . '/mailer.php';
        return send_app_mail(
            $config,
            (string)($payload['to'] ?? ''),
            (string)($payload['subject'] ?? ''),
            (string)($payload['html'] ?? '')
        );
    }

    if ($type === 'push') {
        require_once __DIR__ . '/push.php';
        return push_send_to_user(
            $pdo,
            $config,
            (int)($payload['user_id'] ?? 0),
            (string)($payload['title'] ?? 'Пульс'),
            (string)($payload['body'] ?? ''),
            (string)($payload['url'] ?? '/')
        );
    }

    if ($type === 'video_transcode') {
        $postId = (int)($payload['post_id'] ?? 0);
        $relPath = (string)($payload['video_path'] ?? '');
        $root = dirname(__DIR__);
        $srcFile = $root . '/' . ltrim($relPath, '/');
        if ($postId <= 0 || !is_file($srcFile)) {
            return true;
        }
        $ffmpeg = trim((string)shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($ffmpeg === '') {
            return true; // FFmpeg не установлен — оставляем исходное видео без ошибки
        }
        $base = pathinfo($srcFile, PATHINFO_FILENAME);
        $outRel = 'uploads/videos/' . $base . '_opt.mp4';
        $posterRel = 'uploads/videos/' . $base . '_poster.jpg';
        $outAbs = $root . '/' . $outRel;
        $posterAbs = $root . '/' . $posterRel;

        // Перекодируем в H.264/AAC с +faststart (мгновенное воспроизведение в браузере)
        $cmd = sprintf(
            '%s -y -i %s -vf "scale=min(1280\,iw):-2" -c:v libx264 -preset veryfast -crf 24 -c:a aac -b:a 128k -movflags +faststart %s >/dev/null 2>&1',
            escapeshellcmd($ffmpeg),
            escapeshellarg($srcFile),
            escapeshellarg($outAbs)
        );
        exec($cmd, $o, $code);

        // Извлекаем кадр-постер на 1-й секунде
        $pCmd = sprintf(
            '%s -y -ss 00:00:01 -i %s -vframes 1 -q:v 4 %s >/dev/null 2>&1',
            escapeshellcmd($ffmpeg),
            escapeshellarg(is_file($outAbs) ? $outAbs : $srcFile),
            escapeshellarg($posterAbs)
        );
        exec($pCmd);

        $finalVideo = ($code === 0 && is_file($outAbs) && filesize($outAbs) > 0) ? $outRel : $relPath;
        $finalPoster = (is_file($posterAbs) && filesize($posterAbs) > 0) ? $posterRel : null;
        if ($finalVideo !== $relPath) {
            @unlink($srcFile);
        }
        $pdo->prepare('UPDATE posts SET video_path = ?, video_poster = ? WHERE id = ?')
            ->execute([$finalVideo, $finalPoster, $postId]);
        return true;
    }

    return true;
}
