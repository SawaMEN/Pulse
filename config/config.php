<?php
// Конфигурация «Пульс» (заполняется через install.sh, install.php или вручную)
return [
    'db_host'               => '127.0.0.1',
    'db_port'               => '3306',
    'db_name'               => 'pulse_social',
    'db_user'               => 'root',
    'db_pass'               => '',
    'site_name'             => 'Пульс',
    'site_url'              => '',
    'pretty_urls'           => false,
    'app_key'               => '', // 32+ символа для AES-256-GCM шифрования секретов 2FA
    'metrics_token'         => '', // Bearer-токен для /metrics.php (пусто = только localhost)

    // Почта и очередь
    'mail_driver'           => 'log',
    'smtp_host'             => '',
    'smtp_port'             => 587,
    'smtp_secure'           => 'tls',
    'smtp_user'             => '',
    'smtp_pass'             => '',
    'mail_from'             => 'noreply@pulse.local',
    'queue_driver'          => 'sync',

    // Кэш (file | apcu | redis)
    'cache_driver'          => 'file',
    'redis_host'            => '127.0.0.1',
    'redis_port'            => 6379,
    'redis_pass'            => '',

    // Хранилище (local | s3) и отдача приватных файлов (php | x-accel | x-sendfile)
    'storage_driver'        => 'local',
    'media_send_mode'       => 'php',
    's3_endpoint'           => '',
    's3_region'             => 'us-east-1',
    's3_bucket'             => '',
    's3_key'                => '',
    's3_secret'             => '',
    's3_public_url'         => '',

    // Realtime (sse | centrifugo)
    'realtime_driver'       => 'sse',
    'centrifugo_api_url'    => 'http://centrifugo:8000/api',
    'centrifugo_ws_url'     => '',
    'centrifugo_api_key'    => '',
    'centrifugo_secret'     => '',

    // Web Push (VAPID)
    'vapid_public_key'      => '',
    'vapid_private_key'     => '',
    'vapid_subject'         => 'mailto:admin@pulse.local',

    // OAuth2 (Google, GitHub, VK, Telegram)
    'oauth_google_id'       => '',
    'oauth_google_secret'   => '',
    'oauth_github_id'       => '',
    'oauth_github_secret'   => '',
    'oauth_vk_id'           => '',
    'oauth_vk_secret'       => '',
    'oauth_telegram_bot'    => '',
    'oauth_telegram_token'  => '',

    'installed'             => false,
];
