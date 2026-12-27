<?php
declare(strict_types=1);

function passkey_origin(): ?string
{
    global $config;
    $origin = rtrim((string)($config['site_url'] ?? ''), '/');
    if (!preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$|^http://localhost(:[0-9]+)?$~D', $origin)) return null;
    $loader = __DIR__.'/../vendor/autoload.php';
    if (!is_file($loader)) return null;
    require_once $loader;
    return class_exists(\lbuchs\WebAuthn\WebAuthn::class) ? $origin : null;
}

function passkey_bytes(string $field): string
{
    $value = (string)($_POST[$field] ?? '');
    if (strlen($value)>65536 || !preg_match('/^[A-Za-z0-9_-]+$/D',$value)) throw new InvalidArgumentException();
    $bytes = base64_decode(strtr($value,'-_','+/'),true);
    if (!$bytes) throw new InvalidArgumentException();
    return $bytes;
}
