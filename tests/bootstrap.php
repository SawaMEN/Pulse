<?php
declare(strict_types=1);
$GLOBALS["config"] = [
    'app_key'           => 'unit_test_32_byte_secret_key_1234',
    'centrifugo_secret' => 'test_jwt_secret_key_12345',
    'realtime_driver'   => 'centrifugo',
    'centrifugo_ws_url' => 'wss://example.com/connection/websocket',
    'pretty_urls'       => true,
    'installed'         => false,
];
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/totp.php';
require_once __DIR__ . '/../includes/opengraph.php';
require_once __DIR__ . '/../includes/cache.php';
require_once __DIR__ . '/../includes/realtime.php';
require_once __DIR__ . '/../includes/push.php';
