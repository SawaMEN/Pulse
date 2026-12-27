<?php
declare(strict_types=1);

function realtime_is_centrifugo(): bool
{
    global $config;
    return ($config['realtime_driver'] ?? 'sse') === 'centrifugo'
        && !empty($config['centrifugo_ws_url'])
        && !empty($config['centrifugo_secret']);
}

function realtime_base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Генерирует HMAC-SHA256 JWT для подключения клиента к Centrifugo v6 WebSocket.
 */
function realtime_client_token(int $userId, int $ttl = 3600): string
{
    global $config;
    $secret = (string)($config['centrifugo_secret'] ?? '');
    if ($secret === '') {
        return '';
    }
    $header = realtime_base64url((string)json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
    $payload = realtime_base64url((string)json_encode([
        'sub' => (string)$userId,
        'exp' => time() + $ttl,
    ]));
    $sig = realtime_base64url(hash_hmac('sha256', "{$header}.{$payload}", $secret, true));
    return "{$header}.{$payload}.{$sig}";
}

/**
 * Публикует событие через Centrifugo v6 HTTP API (POST /api/publish + X-API-Key).
 */
function realtime_publish(string $channel, string $event, array $data): void
{
    global $config;
    if (!realtime_is_centrifugo()) {
        return;
    }
    $apiBase = rtrim((string)($config['centrifugo_api_url'] ?? 'http://centrifugo:8000/api'), '/');
    $apiKey = (string)($config['centrifugo_api_key'] ?? '');
    if ($apiKey === '') {
        return;
    }
    $endpoint = str_ends_with($apiBase, '/publish') ? $apiBase : ($apiBase . '/publish');
    $body = (string)json_encode([
        'channel' => $channel,
        'data'    => ['event' => $event, 'payload' => $data],
    ], JSON_UNESCAPED_UNICODE);

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nX-API-Key: {$apiKey}",
            'content'       => $body,
            'timeout'       => 2,
            'ignore_errors' => true,
        ],
    ]);
    @file_get_contents($endpoint, false, $ctx);
}
