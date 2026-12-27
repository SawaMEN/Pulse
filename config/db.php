<?php
declare(strict_types=1);

$configPath = __DIR__ . '/config.php';
$config = file_exists($configPath) ? (require $configPath) : ['installed' => false];

if (($envHost = getenv('PULSE_DB_HOST')) !== false && $envHost !== '') {
    $config = array_merge($config, [
        'db_host'              => $envHost,
        'db_port'              => getenv('PULSE_DB_PORT') ?: '3306',
        'db_name'              => getenv('PULSE_DB_NAME') ?: 'pulse_social',
        'db_user'              => getenv('PULSE_DB_USER') ?: 'pulse',
        'db_pass'              => getenv('PULSE_DB_PASS') ?: '',
        'site_name'            => getenv('PULSE_SITE_NAME') ?: 'Пульс',
        'site_url'             => getenv('PULSE_SITE_URL') ?: '',
        'pretty_urls'          => filter_var(getenv('PULSE_PRETTY_URLS') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'app_key'              => getenv('PULSE_APP_KEY') ?: '',
        'metrics_token'        => getenv('PULSE_METRICS_TOKEN') ?: '',
        'mail_driver'          => getenv('PULSE_MAIL_DRIVER') ?: 'log',
        'smtp_host'            => getenv('PULSE_SMTP_HOST') ?: '',
        'smtp_port'            => (int)(getenv('PULSE_SMTP_PORT') ?: 587),
        'smtp_secure'          => getenv('PULSE_SMTP_SECURE') ?: 'tls',
        'smtp_user'            => getenv('PULSE_SMTP_USER') ?: '',
        'smtp_pass'            => getenv('PULSE_SMTP_PASS') ?: '',
        'mail_from'            => getenv('PULSE_MAIL_FROM') ?: 'noreply@pulse.local',
        'queue_driver'         => getenv('PULSE_QUEUE_DRIVER') ?: 'sync',
        'cache_driver'         => getenv('PULSE_CACHE_DRIVER') ?: 'file',
        'redis_host'           => getenv('PULSE_REDIS_HOST') ?: 'redis',
        'redis_port'           => (int)(getenv('PULSE_REDIS_PORT') ?: 6379),
        'redis_pass'           => getenv('PULSE_REDIS_PASS') ?: '',
        'storage_driver'       => getenv('PULSE_STORAGE_DRIVER') ?: 'local',
        'media_send_mode'      => getenv('PULSE_MEDIA_SEND_MODE') ?: 'php',
        's3_endpoint'          => getenv('PULSE_S3_ENDPOINT') ?: '',
        's3_region'            => getenv('PULSE_S3_REGION') ?: 'us-east-1',
        's3_bucket'            => getenv('PULSE_S3_BUCKET') ?: '',
        's3_key'               => getenv('PULSE_S3_KEY') ?: '',
        's3_secret'            => getenv('PULSE_S3_SECRET') ?: '',
        's3_public_url'        => getenv('PULSE_S3_PUBLIC_URL') ?: '',
        'realtime_driver'      => getenv('PULSE_REALTIME_DRIVER') ?: 'sse',
        'centrifugo_api_url'   => getenv('PULSE_CENTRIFUGO_API_URL') ?: 'http://centrifugo:8000/api',
        'centrifugo_ws_url'    => getenv('PULSE_CENTRIFUGO_WS_URL') ?: '',
        'centrifugo_api_key'   => getenv('PULSE_CENTRIFUGO_API_KEY') ?: '',
        'centrifugo_secret'    => getenv('PULSE_CENTRIFUGO_SECRET') ?: '',
        'vapid_public_key'     => getenv('PULSE_VAPID_PUBLIC_KEY') ?: '',
        'vapid_private_key'    => getenv('PULSE_VAPID_PRIVATE_KEY') ?: '',
        'vapid_subject'        => getenv('PULSE_VAPID_SUBJECT') ?: 'mailto:admin@pulse.local',
        'oauth_google_id'      => getenv('PULSE_OAUTH_GOOGLE_ID') ?: '',
        'oauth_google_secret'  => getenv('PULSE_OAUTH_GOOGLE_SECRET') ?: '',
        'oauth_github_id'      => getenv('PULSE_OAUTH_GITHUB_ID') ?: '',
        'oauth_github_secret'  => getenv('PULSE_OAUTH_GITHUB_SECRET') ?: '',
        'oauth_vk_id'          => getenv('PULSE_OAUTH_VK_ID') ?: '',
        'oauth_vk_secret'      => getenv('PULSE_OAUTH_VK_SECRET') ?: '',
        'oauth_telegram_bot'   => getenv('PULSE_OAUTH_TELEGRAM_BOT') ?: '',
        'oauth_telegram_token' => getenv('PULSE_OAUTH_TELEGRAM_TOKEN') ?: '',
        'installed'            => true,
    ]);
}

if (PHP_SAPI !== 'cli' && empty($config['installed']) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'install.php') {
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (str_contains($scriptDir, '/api')) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Site is not installed. Open install.php']);
        exit;
    }
    header('Location: ' . ($scriptDir === '' ? '' : $scriptDir) . '/install.php');
    exit;
}

$pdo = null;

if (!empty($config['installed'])) {
    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config['db_host'],
            $config['db_port'] ?? '3306',
            $config['db_name']
        );
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
            exit(1);
        }
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Database connection error']);
            exit;
        }
        http_response_code(500);
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><title>Ошибка БД</title></head>'
           . '<body style="font-family:sans-serif;max-width:560px;margin:60px auto;padding:20px;">'
           . '<h2>Не удалось подключиться к базе данных</h2>'
           . '<pre style="background:#f3f4f6;padding:12px;border-radius:8px;overflow:auto;">'
           . 'Проверьте конфигурацию сервера.' . '</pre></body></html>';
        exit;
    }
}
