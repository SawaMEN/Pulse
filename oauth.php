<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$provider = strtolower(trim((string)($_GET['provider'] ?? '')));
if (!in_array($provider, ['google', 'github', 'vk', 'telegram'], true)) {
    flash_set('error', 'Неподдерживаемый OAuth-провайдер.');
    redirect('login.php');
}

$httpJson = static function (string $url, ?array $postData = null, array $headers = []): ?array {
    $opts = ['method' => $postData !== null ? 'POST' : 'GET', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0];
    $hdrs = array_merge(['Accept: application/json', 'User-Agent: PulseSocial/9.0'], $headers);
    if ($postData !== null) {
        $hdrs[] = 'Content-Type: application/x-www-form-urlencoded';
        $opts['content'] = http_build_query($postData);
    }
    $opts['header'] = implode("\r\n", $hdrs);
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $opts]));
    return is_string($raw) ? (json_decode($raw, true) ?: null) : null;
};

$finishOAuth = static function (PDO $pdo, string $provider, string $oauthId, string $email, string $fullName, string $nickHint): void {
    if ($oauthId === '') { flash_set('error', 'Провайдер не вернул идентификатор.'); redirect('login.php'); }
    $stmt = $pdo->prepare('SELECT * FROM users WHERE oauth_provider = ? AND oauth_id = ? LIMIT 1');
    $stmt->execute([$provider, $oauthId]);
    $user = $stmt->fetch();

    if (!$user && $email !== '') {
        $eStmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $eStmt->execute([strtolower($email)]);
        if ($eStmt->fetch()) {
            flash_set('error', 'Этот email уже используется. Войдите существующим способом.');
            redirect('login.php');
        }
    }

    if (!$user) {
        $baseNick = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', $nickHint) ?: ($provider . '_user'));
        $baseNick = substr($baseNick, 0, 18);
        if (strlen($baseNick) < 3) {
            $baseNick .= '_usr';
        }
        $username = $baseNick;
        $chk = $pdo->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
        for ($i = 0; $i < 20; $i++) {
            $chk->execute([$username]);
            if (!$chk->fetchColumn()) {
                break;
            }
            $username = $baseNick . random_int(10, 9999);
        }
        $safeEmail = $email !== '' ? strtolower($email) : ($username . '@' . $provider . '.oauth.local');
        $colors = ['#6366f1', '#ec4899', '#10b981', '#f59e0b', '#3b82f6', '#8b5cf6'];
        $pdo->prepare(
            'INSERT INTO users (username, email, password_hash, full_name, cover_color, email_verified, oauth_provider, oauth_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$username, $safeEmail, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), mb_substr($fullName ?: $username, 0, 80, 'UTF-8'), $colors[array_rand($colors)], $email !== '' ? 1 : 0, $provider, $oauthId]);
        $uid = (int)$pdo->lastInsertId();
        $user = ['id' => $uid, 'lang' => current_lang(), 'is_banned' => 0];
    }

    if (!empty($user['is_banned'])) {
        $_SESSION['banned_user_id'] = (int)$user['id'];
        flash_set('error', 'Ваш аккаунт заблокирован.');
        redirect('appeal.php');
    }

    if (!empty($user['totp_enabled'])) {
        $_SESSION['pending_2fa_uid'] = (int)$user['id'];
        redirect('login.php');
    }
    complete_user_login($pdo, $user);
    flash_set('success', 'Вход через ' . ucfirst($provider) . ' выполнен!');
    redirect('index.php');
};

$callback = absolute_url('oauth.php?provider=' . $provider);

// Telegram Login Widget callback verification (HMAC-SHA256)
if ($provider === 'telegram') {
    $botToken = trim((string)($config['oauth_telegram_token'] ?? ''));
    if ($botToken === '' || empty($_GET['hash']) || empty($_GET['id'])) {
        flash_set('error', 'Вход через Telegram не настроен на сервере.');
        redirect('login.php');
    }
    $checkData = $_GET;
    $checkHash = (string)$checkData['hash'];
    unset($checkData['hash'], $checkData['provider']);
    ksort($checkData);
    $dataStr = implode("\n", array_map(static fn($k, $v) => "{$k}={$v}", array_keys($checkData), $checkData));
    $secretKey = hash('sha256', $botToken, true);
    if (!hash_equals(hash_hmac('sha256', $dataStr, $secretKey), $checkHash) || abs(time() - (int)($_GET['auth_date'] ?? 0)) > 300) {
        flash_set('error', 'Недействительная подпись Telegram.');
        redirect('login.php');
    }
    $finishOAuth($pdo, 'telegram', (string)$_GET['id'], '', trim((string)($_GET['first_name'] ?? '') . ' ' . (string)($_GET['last_name'] ?? '')), (string)($_GET['username'] ?? 'tg_' . $_GET['id']));
}

$providers = [
    'google' => [
        'id'    => (string)($config['oauth_google_id'] ?? ''),
        'sec'   => (string)($config['oauth_google_secret'] ?? ''),
        'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token' => 'https://oauth2.googleapis.com/token',
        'scope' => 'openid email profile',
    ],
    'github' => [
        'id'    => (string)($config['oauth_github_id'] ?? ''),
        'sec'   => (string)($config['oauth_github_secret'] ?? ''),
        'auth'  => 'https://github.com/login/oauth/authorize',
        'token' => 'https://github.com/login/oauth/access_token',
        'scope' => 'read:user user:email',
    ],
    'vk' => [
        'id'    => (string)($config['oauth_vk_id'] ?? ''),
        'sec'   => (string)($config['oauth_vk_secret'] ?? ''),
        'auth'  => 'https://oauth.vk.com/authorize',
        'token' => 'https://oauth.vk.com/access_token',
        'scope' => 'email',
    ],
];

$cfg = $providers[$provider];
if ($cfg['id'] === '' || $cfg['sec'] === '') {
    flash_set('error', 'OAuth через ' . ucfirst($provider) . ' не настроен администратором.');
    redirect('login.php');
}

// Шаг 1: редирект на провайдера
if (empty($_GET['code'])) {
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $state;
    $_SESSION['oauth_provider'] = $provider;
    $params = [
        'client_id'     => $cfg['id'],
        'redirect_uri'  => $callback,
        'response_type' => 'code',
        'scope'         => $cfg['scope'],
        'state'         => $state,
    ];
    header('Location: ' . $cfg['auth'] . '?' . http_build_query($params));
    exit;
}

// Шаг 2: обмен code на access_token
$state = (string)($_GET['state'] ?? '');
if (($_SESSION['oauth_provider'] ?? '') !== $provider || empty($_SESSION['oauth_state']) || !hash_equals((string)$_SESSION['oauth_state'], $state)) {
    flash_set('error', 'Ошибка проверки OAuth state.');
    redirect('login.php');
}
unset($_SESSION['oauth_state'], $_SESSION['oauth_provider']);

$tok = $httpJson($cfg['token'], [
    'client_id'     => $cfg['id'],
    'client_secret' => $cfg['sec'],
    'code'          => (string)$_GET['code'],
    'redirect_uri'  => $callback,
    'grant_type'    => 'authorization_code',
]);

$accessToken = (string)($tok['access_token'] ?? '');
if ($accessToken === '') {
    flash_set('error', 'Не удалось получить токен авторизации от ' . ucfirst($provider) . '.');
    redirect('login.php');
}

if ($provider === 'google') {
    $info = $httpJson('https://www.googleapis.com/oauth2/v3/userinfo', null, ["Authorization: Bearer {$accessToken}"]);
    $finishOAuth($pdo, 'google', (string)($info['sub'] ?? ''), (($info['email_verified'] ?? false) === true ? (string)($info['email'] ?? '') : ''), (string)($info['name'] ?? ''), explode('@', (string)($info['email'] ?? 'user'))[0]);
} elseif ($provider === 'github') {
    $info = $httpJson('https://api.github.com/user', null, ["Authorization: Bearer {$accessToken}"]);
    $email = '';
    if ($email === '') {
        $emails = $httpJson('https://api.github.com/user/emails', null, ["Authorization: Bearer {$accessToken}"]);
        foreach ((array)$emails as $em) {
            if (!empty($em['primary']) && ($em['verified'] ?? false) === true && !empty($em['email'])) {
                $email = (string)$em['email'];
                break;
            }
        }
    }
    $finishOAuth($pdo, 'github', (string)($info['id'] ?? ''), $email, (string)($info['name'] ?? $info['login'] ?? ''), (string)($info['login'] ?? 'gh_user'));
} elseif ($provider === 'vk') {
    $vkUid = (string)($tok['user_id'] ?? '');
    $vkInfo = $httpJson('https://api.vk.com/method/users.get?v=5.199&access_token=' . urlencode($accessToken));
    $u0 = $vkInfo['response'][0] ?? [];
    $finishOAuth($pdo, 'vk', $vkUid, '', trim((string)($u0['first_name'] ?? '') . ' ' . (string)($u0['last_name'] ?? '')), 'vk_' . $vkUid);
}
