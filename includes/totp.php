<?php
declare(strict_types=1);

const TOTP_BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function totp_generate_secret(int $length = 32): string
{
    $secret = '';
    $max = strlen(TOTP_BASE32_ALPHABET) - 1;
    for ($i = 0; $i < $length; $i++) {
        $secret .= TOTP_BASE32_ALPHABET[random_int(0, $max)];
    }
    return $secret;
}

function totp_base32_decode(string $b32): string
{
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $binary = '';
    $len = strlen($b32);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos(TOTP_BASE32_ALPHABET, $b32[$i]);
        if ($pos === false) {
            continue;
        }
        $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    for ($i = 0; $i + 8 <= strlen($binary); $i += 8) {
        $bytes .= chr(bindec(substr($binary, $i, 8)));
    }
    return $bytes;
}

function totp_code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
{
    $ts = $timestamp ?? time();
    $counter = (int)floor($ts / $period);
    $key = totp_base32_decode($secret);
    $binCounter = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binCounter, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    ) % (10 ** $digits);
    return str_pad((string)$value, $digits, '0', STR_PAD_LEFT);
}

function totp_verify(string $secret, string $code, int $window = 1, ?int $timestamp = null): bool
{
    $clean = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{6}$/', (string)$clean)) {
        return false;
    }
    $ts = $timestamp ?? time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totp_code($secret, $ts + ($i * 30)), (string)$clean)) {
            return true;
        }
    }
    return false;
}

function totp_provisioning_uri(string $issuer, string $account, string $secret): string
{
    $label = rawurlencode($issuer . ':' . $account);
    return sprintf(
        'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
        $label,
        rawurlencode($secret),
        rawurlencode($issuer)
    );
}

function totp_generate_backup_codes(int $count = 8): array
{
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(4)));
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}
