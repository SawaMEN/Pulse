<?php
declare(strict_types=1);

function push_base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function push_base64url_decode(string $data): string
{
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return (string)base64_decode(strtr($data, '-_', '+/'), true);
}

/**
 * Конвертирует ASN.1 DER подпись ECDSA P-256 (вывод openssl_sign) в 64-байтовый формат IEEE P1363 (R || S),
 * требуемый спецификацией VAPID / ES256 (RFC 7515 / RFC 8292).
 */
function push_der_to_p1363(string $der, int $partLen = 32): string
{
    $pos = 0;
    if (strlen($der) < 8 || ord($der[$pos++]) !== 0x30) {
        return '';
    }
    $seqLen = ord($der[$pos++]);
    if ($seqLen & 0x80) {
        $pos += ($seqLen & 0x7F);
    }
    if (ord($der[$pos++]) !== 0x02) {
        return '';
    }
    $rLen = ord($der[$pos++]);
    $r = substr($der, $pos, $rLen);
    $pos += $rLen;
    if (ord($der[$pos++]) !== 0x02) {
        return '';
    }
    $sLen = ord($der[$pos++]);
    $s = substr($der, $pos, $sLen);

    $r = str_pad(ltrim($r, "\x00"), $partLen, "\x00", STR_PAD_LEFT);
    $s = str_pad(ltrim($s, "\x00"), $partLen, "\x00", STR_PAD_LEFT);
    return substr($r, -$partLen) . substr($s, -$partLen);
}

function push_hkdf(string $salt, string $ikm, string $info, int $length): string
{
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $okm = '';
    $t = '';
    for ($i = 1; strlen($okm) < $length; $i++) {
        $t = hash_hmac('sha256', $t . $info . chr($i), $prk, true);
        $okm .= $t;
    }
    return substr($okm, 0, $length);
}

/**
 * Создаёт PEM-представление публичного ключа P-256 из 65-байтовой несжатой точки (0x04 || X || Y).
 */
function push_p256_pub_to_pem(string $raw65): string
{
    $spkiPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
    return "-----BEGIN PUBLIC KEY-----\n"
         . chunk_split(base64_encode($spkiPrefix . $raw65), 64, "\n")
         . "-----END PUBLIC KEY-----\n";
}

/**
 * Шифрует payload Web Push по стандарту RFC 8291 (aes128gcm).
 */
function push_encrypt_payload(string $payload, string $userPubB64, string $userAuthB64): ?string
{
    if (!function_exists('openssl_pkey_derive') || !function_exists('openssl_encrypt')) {
        return null;
    }
    $uaPublic = push_base64url_decode($userPubB64);
    $authSecret = push_base64url_decode($userAuthB64);
    if (strlen($uaPublic) !== 65 || strlen($authSecret) !== 16) {
        return null;
    }

    $localKey = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$localKey) {
        return null;
    }
    $details = openssl_pkey_get_details($localKey);
    $asPublic = "\x04"
        . str_pad((string)$details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
        . str_pad((string)$details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    $peerKey = @openssl_pkey_get_public(push_p256_pub_to_pem($uaPublic));
    if (!$peerKey) {
        return null;
    }
    $sharedSecret = @openssl_pkey_derive($peerKey, $localKey, 32);
    if ($sharedSecret === false) {
        return null;
    }

    $salt = random_bytes(16);
    $ikm = push_hkdf($authSecret, $sharedSecret, "WebPush: info\x00" . $uaPublic . $asPublic, 32);
    $cek = push_hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = push_hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);

    $tag = '';
    $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($ciphertext === false) {
        return null;
    }

    // Заголовок aes128gcm (RFC 8188): salt (16) || rs (4) || idlen (1) || keyid (65)
    $header = $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic;
    return $header . $ciphertext . $tag;
}

/**
 * Отправляет зашифрованное Web Push уведомление (VAPID ES256 P1363 + RFC 8291 aes128gcm).
 */
function push_send_to_user(PDO $pdo, array $config, int $userId, string $title, string $body, string $url = '/'): bool
{
    $pub = trim((string)($config['vapid_public_key'] ?? ''));
    $priv = trim((string)($config['vapid_private_key'] ?? ''));
    if ($pub === '' || $priv === '' || $userId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
    $stmt->execute([$userId]);
    $subs = $stmt->fetchAll();
    if (!$subs) {
        return false;
    }

    $subject = (string)($config['vapid_subject'] ?? 'mailto:admin@pulse.local');
    $jsonPayload = (string)json_encode(['title' => $title, 'body' => $body, 'url' => $url], JSON_UNESCAPED_UNICODE);
    $sentAny = false;

    foreach ($subs as $sub) {
        $endpoint = (string)$sub['endpoint'];
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            continue;
        }
        $aud = $parts['scheme'] . '://' . $parts['host'];
        $unsigned = push_base64url((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
                  . '.' . push_base64url((string)json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => $subject]));

        $sigB64 = '';
        if (str_contains($priv, 'BEGIN') && function_exists('openssl_sign')) {
            if (@openssl_sign($unsigned, $derSig, $priv, OPENSSL_ALGO_SHA256)) {
                $p1363 = push_der_to_p1363($derSig);
                if (strlen($p1363) === 64) {
                    $sigB64 = push_base64url($p1363);
                }
            }
        }
        if ($sigB64 === '') {
            continue;
        }

        $encrypted = (!empty($sub['p256dh']) && !empty($sub['auth']))
            ? push_encrypt_payload($jsonPayload, (string)$sub['p256dh'], (string)$sub['auth'])
            : null;

        $headers = [
            'TTL: 3600',
            "Authorization: vapid t={$unsigned}.{$sigB64}, k={$pub}",
        ];
        if ($encrypted !== null) {
            $headers[] = 'Content-Encoding: aes128gcm';
            $headers[] = 'Content-Type: application/octet-stream';
            $headers[] = 'Content-Length: ' . strlen($encrypted);
            $content = $encrypted;
        } else {
            $headers[] = 'Content-Length: 0';
            $content = '';
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers),
                'content'       => $content,
                'timeout'       => 5,
                'ignore_errors' => true,
            ],
        ]);
        @file_get_contents($endpoint, false, $ctx);
        $status = $http_response_header[0] ?? '';
        if (preg_match('/\s(404|410)\s/', $status)) {
            $pdo->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$sub['id']]);
        } elseif (preg_match('/\s20[012]\s/', $status)) {
            $sentAny = true;
        }
    }

    return $sentAny;
}
