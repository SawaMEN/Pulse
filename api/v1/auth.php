<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $u = require_bearer_auth($pdo);
    $pdo->prepare('DELETE FROM api_tokens WHERE id = ?')->execute([$u['token_id']]);
    json_response(['ok' => true]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method Not Allowed'], 405);
}

$input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$login = trim((string)($input['login'] ?? ''));
$password = (string)($input['password'] ?? '');
$deviceName = mb_substr(trim((string)($input['device_name'] ?? 'Mobile Client')), 0, 100, 'UTF-8') ?: 'Mobile Client';

if (!check_rate_limit($pdo, 'api_v1_login', client_ip() . '|' . strtolower($login), 10, 600)) {
    json_response(['ok' => false, 'error' => 'Too many login attempts'], 429);
}

$stmt = $pdo->prepare('SELECT * FROM users WHERE (email = ? OR username = ?) AND is_banned = 0 LIMIT 1');
$stmt->execute([$login, $login]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, (string)$user['password_hash'])) {
    json_response(['ok' => false, 'error' => 'Invalid credentials'], 401);
}

if (!empty($user['totp_enabled'])) {
    require_once __DIR__.'/../../includes/totp.php';
    $secret = app_decrypt($user['totp_secret']);
    if (!$secret || !totp_verify($secret, (string)($input['totp_code'] ?? ''))) {
        json_response(['ok'=>false,'error'=>'totp_required'],401);
    }
}
$rawToken = bin2hex(random_bytes(32));
$pdo->prepare('INSERT INTO api_tokens (user_id, name, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 90 DAY))')
    ->execute([$user['id'], $deviceName, hash('sha256', $rawToken)]);

json_response([
    'ok'    => true,
    'token' => $rawToken,
    'user'  => [
        'id'          => (int)$user['id'],
        'username'    => $user['username'],
        'full_name'   => $user['full_name'],
        'avatar'      => $user['avatar'] ? absolute_url(ltrim(media_url($user['avatar']), '/')) : null,
        'is_verified' => (bool)$user['is_verified'],
    ],
]);
