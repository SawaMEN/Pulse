<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class UnitTest extends TestCase
{
    public function testAes256GcmCryptoRoundTripAndFallback(): void
    {
        $secret = totp_generate_secret(20);
        $enc = app_encrypt($secret);
        $this->assertStringStartsWith('enc:v1:', $enc);
        $this->assertNotSame($secret, $enc);
        $this->assertSame($secret, app_decrypt($enc));
        // Обратная совместимость с незашифрованным значением
        $this->assertSame('LEGACYPLAINSECRET', app_decrypt('LEGACYPLAINSECRET'));
    }

    public function testTotpGenerationAndVerification(): void
    {
        $secret = totp_generate_secret(20);
        $this->assertSame(20, strlen($secret));
        $ts = 1700000000;
        $code = totp_code($secret, $ts);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue(totp_verify($secret, $code, 1, $ts));
        $this->assertTrue(totp_verify($secret, $code, 1, $ts + 25));
        $this->assertFalse(totp_verify($secret, '000000', 0, $ts + 999999));
    }

    public function testTotpBackupCodesFormat(): void
    {
        $codes = totp_generate_backup_codes(8);
        $this->assertCount(8, $codes);
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^[A-F0-9]{4}-[A-F0-9]{4}$/', $c);
        }
    }

    public function testWebPushDerToP1363AndEncryption(): void
    {
        $ecKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->assertNotFalse($ecKey);
        openssl_sign('test_jwt_payload', $derSig, $ecKey, OPENSSL_ALGO_SHA256);
        $p1363 = push_der_to_p1363($derSig);
        $this->assertSame(64, strlen($p1363));

        // Генерируем тестовые ключи подписчика и шифруем RFC 8291 payload
        $subKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $det = openssl_pkey_get_details($subKey);
        $pub65 = "\x04" . str_pad($det['ec']['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($det['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $encrypted = push_encrypt_payload('{"title":"Pulse","body":"Hello"}', push_base64url($pub65), push_base64url(random_bytes(16)));
        $this->assertNotNull($encrypted);
        $this->assertGreaterThan(86, strlen((string)$encrypted));
    }

    public function testOpenGraphSsrfProtectionBlocksPrivateIps(): void
    {
        $this->assertFalse(og_is_safe_public_url('http://127.0.0.1/admin'));
        $this->assertFalse(og_is_safe_public_url('http://localhost/secret'));
        $this->assertFalse(og_is_safe_public_url('http://10.0.0.1/internal'));
        $this->assertFalse(og_is_safe_public_url('http://192.168.1.1/router'));
        $this->assertFalse(og_is_safe_public_url('http://169.254.169.254/latest/meta-data/'));
        $this->assertFalse(og_is_safe_public_url('file:///etc/passwd'));
    }

    public function testRealtimeJwtTokenStructure(): void
    {
        $token = realtime_client_token(42, 3600);
        $parts = explode('.', $token);
        $this->assertCount(3, $parts);
        $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
        $this->assertSame('42', $payload['sub'] ?? null);
    }

    public function testI18nDictionariesHaveMatchingKeys(): void
    {
        $ru = require __DIR__ . '/../lang/ru.php';
        $en = require __DIR__ . '/../lang/en.php';
        $this->assertSame(array_keys($ru), array_keys($en));
    }
}
