<?php
declare(strict_types=1);

function app_encryption_key(): string
{
    global $config;
    $raw = (string)($config['app_key'] ?? '');
    if ($raw === '') {
        // Детерминированный фолбэк из конфигурации, если PULSE_APP_KEY не задан явно
        $raw = (string)($config['db_pass'] ?? '') . '|' . (string)($config['db_name'] ?? 'pulse');
    }
    return hash('sha256', $raw, true);
}

function app_encrypt(string $plaintext): string
{
    global $config;
    if (strlen((string)($config['app_key'] ?? '')) < 32 || !function_exists('openssl_encrypt')) {
        throw new RuntimeException('Encryption requires a configured APP_KEY and OpenSSL');
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', app_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Encryption failed');
    }
    return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
}

function app_decrypt(?string $stored): string
{
    $val = (string)($stored ?? '');
    if ($val === '' || !str_starts_with($val, 'enc:v1:') || !function_exists('openssl_decrypt')) {
        return $val; // Обратная совместимость со старыми открытыми секретами
    }
    $raw = base64_decode(substr($val, 7), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', app_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}
