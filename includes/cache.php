<?php
declare(strict_types=1);

function cache_redis_client(array $config): ?object
{
    static $client = false;
    if ($client !== false) {
        return $client;
    }
    if (!class_exists('Redis')) {
        return $client = null;
    }
    try {
        $r = new Redis();
        if (@$r->connect((string)($config['redis_host'] ?? '127.0.0.1'), (int)($config['redis_port'] ?? 6379), 1.5)) {
            if (!empty($config['redis_pass'])) {
                $r->auth((string)$config['redis_pass']);
            }
            return $client = $r;
        }
    } catch (Throwable $e) {
        error_log('Pulse Redis connect error: ' . $e->getMessage());
    }
    return $client = null;
}

function cache_get(string $key, mixed $default = null): mixed
{
    global $config;
    $driver = $config['cache_driver'] ?? 'file';
    $prefixed = 'pulse_' . $key;

    if ($driver === 'redis' && ($r = cache_redis_client($config))) {
        $val = $r->get($prefixed);
        return $val === false ? $default : @unserialize($val, ['allowed_classes' => false]);
    }
    if ($driver === 'apcu' && function_exists('apcu_fetch')) {
        $ok = false;
        $val = apcu_fetch($prefixed, $ok);
        return $ok ? $val : $default;
    }

    $path = __DIR__ . '/../storage/cache/' . sha1($prefixed) . '.cache';
    if (!is_file($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return $default;
    }
    $data = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($data) || ($data['exp'] ?? 0) < time()) {
        @unlink($path);
        return $default;
    }
    return $data['val'];
}

function cache_set(string $key, mixed $value, int $ttl = 60): void
{
    global $config;
    $driver = $config['cache_driver'] ?? 'file';
    $prefixed = 'pulse_' . $key;

    if ($driver === 'redis' && ($r = cache_redis_client($config))) {
        $r->setex($prefixed, $ttl, serialize($value));
        return;
    }
    if ($driver === 'apcu' && function_exists('apcu_store')) {
        apcu_store($prefixed, $value, $ttl);
        return;
    }

    $dir = __DIR__ . '/../storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = $dir . '/' . sha1($prefixed) . '.cache';
    $tmp = $path . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, serialize(['exp' => time() + $ttl, 'val' => $value]), LOCK_EX) !== false) {
        @rename($tmp, $path);
    }
}

function cache_forget(string $key): void
{
    global $config;
    $driver = $config['cache_driver'] ?? 'file';
    $prefixed = 'pulse_' . $key;

    if ($driver === 'redis' && ($r = cache_redis_client($config))) {
        $r->del($prefixed);
        return;
    }
    if ($driver === 'apcu' && function_exists('apcu_delete')) {
        apcu_delete($prefixed);
        return;
    }
    $path = __DIR__ . '/../storage/cache/' . sha1($prefixed) . '.cache';
    if (is_file($path)) {
        @unlink($path);
    }
}

function cache_remember(string $key, int $ttl, callable $callback): mixed
{
    $sentinel = '__PULSE_CACHE_MISS__';
    $cached = cache_get($key, $sentinel);
    if ($cached !== $sentinel) {
        return $cached;
    }
    $value = $callback();
    cache_set($key, $value, $ttl);
    return $value;
}
