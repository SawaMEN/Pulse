<?php
declare(strict_types=1);

function upload_image(array $file, string $subdir, int $maxSize = 8388608, int $maxDimension = 1600): array
{
    $errCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Ошибка загрузки файла (код ' . (int)$errCode . ').'];
    }
    if (($file['size'] ?? 0) > $maxSize) {
        return ['ok' => false, 'error' => 'Размер изображения не должен превышать ' . round($maxSize / 1048576) . ' МБ.'];
    }

    $info = @getimagesize($file['tmp_name']);
    $allowed = [
        IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
        IMAGETYPE_PNG  => ['png', 'image/png'],
        IMAGETYPE_GIF  => ['gif', 'image/gif'],
        IMAGETYPE_WEBP => ['webp', 'image/webp'],
    ];
    $imgType = $info[2] ?? 0;
    if ($info === false || !isset($allowed[$imgType])) {
        return ['ok' => false, 'error' => 'Допустимы только корректные изображения JPG, PNG, GIF и WEBP.'];
    }

    $targetDir = __DIR__ . '/../uploads/' . $subdir;
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    $baseName = bin2hex(random_bytes(16));

    if (extension_loaded('gd') && $imgType !== IMAGETYPE_GIF) {
        $src = match ($imgType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file['tmp_name']),
            IMAGETYPE_PNG  => @imagecreatefrompng($file['tmp_name']),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false,
            default        => false,
        };
        if ($src) {
            if ($imgType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
                $exif = @exif_read_data($file['tmp_name']);
                $angle = match ((int)($exif['Orientation'] ?? 1)) {
                    3 => 180, 6 => -90, 8 => 90, default => 0,
                };
                if ($angle !== 0 && ($rot = @imagerotate($src, $angle, 0))) {
                    $src = $rot;
                }
            }

            $w = imagesx($src);
            $h = imagesy($src);
            $nw = $w;
            $nh = $h;
            if ($w > $maxDimension || $h > $maxDimension) {
                $ratio = min($maxDimension / $w, $maxDimension / $h);
                $nw = max(1, (int)round($w * $ratio));
                $nh = max(1, (int)round($h * $ratio));
            }

            $dst = imagecreatetruecolor($nw, $nh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            unset($src);

            $useWebp = function_exists('imagewebp');
            $filename = $baseName . ($useWebp ? '.webp' : '.jpg');
            $localPath = $targetDir . '/' . $filename;
            $saved = $useWebp ? @imagewebp($dst, $localPath, 82) : @imagejpeg($dst, $localPath, 85);
            unset($dst);

            if ($saved) {
                $relPath = 'uploads/' . $subdir . '/' . $filename;
                storage_put_file($relPath, $localPath, $useWebp ? 'image/webp' : 'image/jpeg');
                return ['ok' => true, 'path' => $relPath];
            }
        }
    }

    [$ext, $mime] = $allowed[$imgType];
    $filename = $baseName . '.' . $ext;
    $localPath = $targetDir . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $localPath)) {
        return ['ok' => false, 'error' => 'Не удалось сохранить файл. Проверьте права доступа на папку uploads/.'];
    }
    $relPath = 'uploads/' . $subdir . '/' . $filename;
    storage_put_file($relPath, $localPath, $mime);
    return ['ok' => true, 'path' => $relPath];
}

function upload_video(array $file, int $maxSize = 26214400): array
{
    $errCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Ошибка загрузки видео (код ' . (int)$errCode . ').'];
    }
    if (($file['size'] ?? 0) > $maxSize) {
        return ['ok' => false, 'error' => 'Максимальный размер видео — 25 МБ.'];
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];
    if (!isset($allowed[$ext])) {
        return ['ok' => false, 'error' => 'Допустимы только видео MP4, WebM и MOV.'];
    }

    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $fi ? (string)finfo_file($fi, $file['tmp_name']) : '';
        unset($fi);
        if ($detected !== '' && !str_starts_with($detected, 'video/') && $detected !== 'application/octet-stream') {
            return ['ok' => false, 'error' => 'Файл не является корректным видео.'];
        }
    }

    $targetDir = __DIR__ . '/../uploads/videos';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $localPath = $targetDir . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $localPath)) {
        return ['ok' => false, 'error' => 'Не удалось сохранить видео в uploads/videos/.'];
    }
    $relPath = 'uploads/videos/' . $filename;
    storage_put_file($relPath, $localPath, $allowed[$ext]);
    return ['ok' => true, 'path' => $relPath];
}

function upload_chat_attachment(array $file): array
{
    $errCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'name' => null, 'type' => null];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Ошибка загрузки вложения.'];
    }
    if (($file['size'] ?? 0) > 10485760) {
        return ['ok' => false, 'error' => 'Максимальный размер вложения — 10 МБ.'];
    }

    $origName = mb_substr(basename((string)($file['name'] ?? 'file')), 0, 180, 'UTF-8');
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    // Голосовое сообщение (MediaRecorder: webm / ogg / m4a / wav)
    if (in_array($ext, ['webm', 'ogg', 'mp3', 'm4a', 'wav'], true) && str_starts_with((string)($file['type'] ?? ''), 'audio/')) {
        $targetDir = __DIR__ . '/../uploads/voice';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $targetDir . '/' . $filename)) {
            return ['ok' => false, 'error' => 'Не удалось сохранить голосовое сообщение.'];
        }
        return ['ok' => true, 'path' => 'uploads/voice/' . $filename, 'name' => 'Голосовое сообщение', 'type' => 'voice'];
    }

    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) && @getimagesize($file['tmp_name']) !== false) {
        $img = upload_image($file, 'chat', 10485760, 1600);
        return $img['ok'] ? ['ok' => true, 'path' => $img['path'], 'name' => $origName, 'type' => 'image'] : $img;
    }

    $allowedExts = ['pdf', 'txt', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z', 'csv', 'mp3', 'ogg'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'error' => 'Разрешены только фото, голосовые, PDF, документы и архивы.'];
    }

    $targetDir = __DIR__ . '/../uploads/chat';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $targetDir . '/' . $filename)) {
        return ['ok' => false, 'error' => 'Не удалось сохранить файл в uploads/chat/.'];
    }
    return ['ok' => true, 'path' => 'uploads/chat/' . $filename, 'name' => $origName, 'type' => 'file'];
}

function delete_uploaded_file(?string $relPath): void
{
    if (!empty($relPath)) {
        storage_delete_file($relPath);
    }
}
