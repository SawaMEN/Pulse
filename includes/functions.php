<?php
declare(strict_types=1);

function csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }
    return $nonce;
}

if (PHP_SAPI !== 'cli') {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);

    if (!headers_sent()) {
        $nonce = csp_nonce();
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(self), geolocation=(), microphone=(self)');
        header(
            "Content-Security-Policy: default-src 'self'; "
            . "script-src 'self' 'nonce-{$nonce}'; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: blob: https:; "
            . "media-src 'self' blob: https:; "
            . "connect-src 'self' ws: wss: https:; "
            . "frame-ancestors 'none'; base-uri 'self';"
        );
        if ($isHttps) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 60 * 60 * 24 * 14,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/passkeys.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/queue.php';
require_once __DIR__ . '/realtime.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/feed.php';

function base_url(string $path = ''): string
{
    static $dir = null;
    if ($dir === null) {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $d = rtrim(dirname($script), '/');
        if (str_ends_with($d, '/api/v1')) {
            $d = substr($d, 0, -7);
        } elseif (str_ends_with($d, '/api')) {
            $d = substr($d, 0, -4);
        }
        $dir = ($d === '/' || $d === '.') ? '' : $d;
    }
    return $dir . '/' . ltrim($path, '/');
}

function asset_url(string $relPath): string
{
    $clean = ltrim($relPath, '/');
    $root = __DIR__ . '/../';
    if (preg_match('/^(.*)\.(css|js)$/', $clean, $m)) {
        $minRel = $m[1] . '.min.' . $m[2];
        if (is_file($root . $minRel) && (!is_file($root . $clean) || filemtime($root . $minRel) >= filemtime($root . $clean))) {
            $clean = $minRel;
        }
    }
    $v = is_file($root . $clean) ? substr(hash_file('sha256', $root . $clean),0,12) : '1';
    return base_url($clean) . '?v=' . $v;
}

function absolute_url(string $path = ''): string
{
    global $config;
    if (!empty($config['site_url'])) {
        return rtrim((string)$config['site_url'], '/') . '/' . ltrim($path, '/');
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);
    return ($isHttps ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_url($path);
}

function pretty_urls_enabled(): bool
{
    global $config;
    return !empty($config['pretty_urls']);
}

function profile_url(string $username, array $query = []): string
{
    if (pretty_urls_enabled()) {
        $url = base_url('@' . rawurlencode($username));
        return $query ? $url . '?' . http_build_query($query) : $url;
    }
    return base_url('profile.php?' . http_build_query(array_merge(['u' => $username], $query)));
}

function post_url(int $postId): string
{
    return pretty_urls_enabled() ? base_url('post/' . $postId) : base_url('post.php?id=' . $postId);
}

function tag_url(string $tag): string
{
    $clean = ltrim($tag, '#');
    return pretty_urls_enabled() ? base_url('tag/' . rawurlencode($clean)) : base_url('explore.php?tag=' . urlencode($clean));
}

function group_url(string $slug): string
{
    return pretty_urls_enabled() ? base_url('g/' . rawurlencode($slug)) : base_url('group.php?s=' . urlencode($slug));
}

function e(?string $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): void
{
    $target = (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/'))
        ? $path
        : base_url($path);
    header('Location: ' . $target);
    exit;
}

function current_lang(?array $user = null): string
{
    $lang = $user['lang'] ?? ($_SESSION['lang'] ?? 'ru');
    return in_array($lang, ['ru', 'en'], true) ? $lang : 'ru';
}

function t(string $key, ?string $lang = null): string
{
    static $dicts = [];
    $l = $lang ?? current_lang();
    if (!isset($dicts[$l])) {
        $file = __DIR__ . '/../lang/' . $l . '.php';
        $dicts[$l] = is_file($file) ? (require $file) : [];
    }
    return $dicts[$l][$key] ?? $key;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token = null): bool
{
    $token = $token ?? ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function flash_get(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function client_ip(): string
{
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    return $forwarded !== '' ? trim(explode(',', $forwarded)[0]) : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function check_rate_limit(PDO $pdo, string $action, string $identifier, int $maxHits, int $windowSeconds): bool
{
    $key = hash('sha256', $action . '|' . $identifier);
    $stmt = $pdo->prepare('SELECT hits, reset_at FROM rate_limits WHERE rate_key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();

    if (!$row || strtotime($row['reset_at']) <= time()) {
        $pdo->prepare(
            'INSERT INTO rate_limits (rate_key, hits, reset_at) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE hits = 1, reset_at = DATE_ADD(NOW(), INTERVAL ? SECOND)'
        )->execute([$key, $windowSeconds, $windowSeconds]);
        return true;
    }
    if ((int)$row['hits'] >= $maxHits) {
        return false;
    }
    $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = ?')->execute([$key]);
    return true;
}

function clear_rate_limit(PDO $pdo, string $action, string $identifier): void
{
    $pdo->prepare('DELETE FROM rate_limits WHERE rate_key = ?')->execute([hash('sha256', $action . '|' . $identifier)]);
}

function register_user_session(PDO $pdo, int $userId): void
{
    $sid = session_id();
    if ($sid === '') {
        return;
    }
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 0, 250, 'UTF-8');
    $pdo->prepare(
        'INSERT INTO user_sessions (session_id, user_id, ip_address, user_agent, last_active)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE ip_address = VALUES(ip_address), user_agent = VALUES(user_agent), last_active = NOW()'
    )->execute([$sid, $userId, client_ip(), $ua]);
}

function complete_user_login(PDO $pdo, array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['lang'] = in_array($user['lang'] ?? 'ru', ['ru', 'en'], true) ? $user['lang'] : 'ru';
    $_SESSION['last_seen_at'] = time();
    register_user_session($pdo, (int)$user['id']);
}

function current_user(PDO $pdo): ?array
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }
    if (empty($_SESSION['user_id'])) {
        return $cached = null;
    }

    $sid = session_id();
    if ($sid !== '') {
        $sChk = $pdo->prepare('SELECT 1 FROM user_sessions WHERE session_id = ? AND user_id = ? LIMIT 1');
        $sChk->execute([$sid, (int)$_SESSION['user_id']]);
        if (!$sChk->fetchColumn()) {
            unset($_SESSION['user_id']);
            return $cached = null;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, email, full_name, bio, avatar, cover_color, theme, lang, role, is_verified, is_private,
                email_verified, totp_enabled, is_banned, ban_reason, muted_until, is_shadowbanned, created_at, last_seen
         FROM users WHERE id = ?'
    );
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || !empty($user['is_banned'])) {
        $reason = $user['ban_reason'] ?? '';
        unset($_SESSION['user_id']);
        if ($user && !empty($user['is_banned'])) {
            $_SESSION['banned_user_id'] = (int)$user['id'];
            flash_set('error', 'Ваш аккаунт заблокирован' . ($reason ? ': ' . $reason : '.'));
        }
        return $cached = null;
    }

    $_SESSION['lang'] = $user['lang'] ?? 'ru';

    $now = time();
    if (($now - (int)($_SESSION['last_seen_at'] ?? 0)) >= 60) {
        $pdo->prepare('UPDATE users SET last_seen = NOW() WHERE id = ?')->execute([$user['id']]);
        if ($sid !== '') {
            $pdo->prepare('UPDATE user_sessions SET last_active = NOW() WHERE session_id = ?')->execute([$sid]);
        }
        $_SESSION['last_seen_at'] = $now;
    }

    return $cached = $user;
}

function is_user_muted(?array $user): bool
{
    if (empty($user['muted_until'])) {
        return false;
    }
    return strtotime((string)$user['muted_until']) > time();
}

function contains_banned_words(PDO $pdo, string $text): ?string
{
    if (trim($text) === '') {
        return null;
    }
    $words = cache_remember('banned_words_list', 60, static function () use ($pdo): array {
        return $pdo->query('SELECT word FROM banned_words')->fetchAll(PDO::FETCH_COLUMN);
    });
    if (!$words) {
        return null;
    }
    $lower = mb_strtolower($text, 'UTF-8');
    foreach ($words as $w) {
        $wClean = mb_strtolower(trim((string)$w), 'UTF-8');
        if ($wClean !== '' && mb_strpos($lower, $wClean, 0, 'UTF-8') !== false) {
            return $wClean;
        }
    }
    return null;
}

function is_admin(?array $user): bool
{
    return !empty($user) && ($user['role'] ?? 'user') === 'admin';
}

function require_login(PDO $pdo): array
{
    $user = current_user($pdo);
    if (!$user) {
        redirect('login.php');
    }
    return $user;
}

function require_admin(PDO $pdo): array
{
    $user = require_login($pdo);
    if (!is_admin($user)) {
        http_response_code(403);
        flash_set('error', 'Доступ разрешён только администраторам.');
        redirect('index.php');
    }
    return $user;
}

function log_admin_action(PDO $pdo, int $adminId, string $action, string $targetType = '', ?int $targetId = null, string $details = ''): void
{
    $pdo->prepare(
        'INSERT INTO admin_logs (admin_id, action, target_type, target_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$adminId, $action, $targetType, $targetId, mb_substr($details, 0, 250, 'UTF-8'), client_ip()]);
    app_log('info', 'admin_action', ['admin_id' => $adminId, 'action' => $action, 'target' => "{$targetType}#{$targetId}"]);
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function require_api_auth(PDO $pdo): array
{
    $me = current_user($pdo);
    if (!$me) {
        json_response(['ok' => false, 'error' => 'Требуется авторизация'], 401);
    }
    return $me;
}

function require_api_post(PDO $pdo): array
{
    $me = require_api_auth($pdo);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
        json_response(['ok' => false, 'error' => 'Неверный запрос'], 403);
    }
    return $me;
}

/**
 * Аутентификация Bearer-токеном для мобильного REST API (/api/v1/).
 */
function require_bearer_auth(PDO $pdo): array
{
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($hdr), $m)) {
        json_response(['ok' => false, 'error' => 'Missing or invalid Bearer token'], 401);
    }
    $hash = hash('sha256', $m[1]);
    $stmt = $pdo->prepare('
        SELECT t.id AS token_id, u.id, u.username, u.email, u.full_name, u.bio, u.avatar, u.cover_color,
               u.role, u.is_verified, u.is_private, u.is_banned, u.muted_until, u.is_shadowbanned
        FROM api_tokens t
        JOIN users u ON u.id = t.user_id
        WHERE t.token_hash = ? AND (t.expires_at IS NULL OR t.expires_at > NOW())
        LIMIT 1
    ');
    $stmt->execute([$hash]);
    $user = $stmt->fetch();
    if (!$user || !empty($user['is_banned'])) {
        json_response(['ok' => false, 'error' => 'Invalid or revoked token'], 401);
    }
    $pdo->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?')->execute([$user['token_id']]);
    return $user;
}

function time_ago(string $datetime): string
{
    $ts = strtotime($datetime);
    if (!$ts) {
        return '';
    }
    $diff = time() - $ts;
    $en = current_lang() === 'en';
    if ($diff < 60) {
        return $en ? 'just now' : 'только что';
    }
    if ($diff < 3600) {
        $m = (int)floor($diff / 60);
        return $en ? "{$m}m ago" : "{$m} мин. назад";
    }
    if ($diff < 86400) {
        $h = (int)floor($diff / 3600);
        return $en ? "{$h}h ago" : "{$h} ч. назад";
    }
    if ($diff < 604800) {
        $d = (int)floor($diff / 86400);
        return $en ? "{$d}d ago" : "{$d} дн. назад";
    }
    return date('d.m.Y', $ts);
}

function is_online(?string $lastSeen): bool
{
    return !empty($lastSeen) && (time() - strtotime($lastSeen)) < 300;
}

function user_initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1, 'UTF-8'), 'UTF-8');
    }
    return $out !== '' ? $out : '?';
}

function render_avatar(array $user, string $sizeClass = ''): string
{
    $cls = trim('avatar ' . $sizeClass);
    if (!empty($user['avatar'])) {
        return '<img class="' . e($cls) . '" src="' . e(media_url($user['avatar'])) . '" alt="' . e($user['full_name'] ?? $user['name'] ?? '') . '" loading="lazy">';
    }
    return '<div class="' . e($cls) . ' avatar-fallback" style="background:' . e($user['cover_color'] ?? '#6366f1') . '">'
         . e(user_initials($user['full_name'] ?? $user['name'] ?? $user['username'] ?? '?')) . '</div>';
}

function render_verified_badge(array $user): string
{
    return !empty($user['is_verified'])
        ? '<span class="verified-badge" title="Подтверждённый аккаунт">✓</span>'
        : '';
}

function reaction_emoji_map(): array
{
    return [
        'heart' => '❤️',
        'like'  => '👍',
        'fire'  => '🔥',
        'laugh' => '😂',
        'wow'   => '😮',
        'sad'   => '😢',
    ];
}

/**
 * Безопасный рендер Markdown + ссылки + #хэштеги + @упоминания + ||спойлеры||.
 * Сначала экранируется весь HTML (100% защита от XSS), затем применяются безопасные теги.
 */
function format_post_text(string $text): string
{
    $safe = e(str_replace(["\r\n", "\r"], "\n", $text));
    $blocks = [];

    // 1. Блоки кода ```...```
    $safe = (string)preg_replace_callback('/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/', static function ($m) use (&$blocks): string {
        $idx = count($blocks);
        $lang = $m[1] !== '' ? ' data-lang="' . $m[1] . '"' : '';
        $blocks[$idx] = '<pre class="md-pre"' . $lang . '><code>' . trim($m[2]) . '</code></pre>';
        return "%%MD_BLOCK_{$idx}%%";
    }, $safe);

    // 2. Инлайн-код `...`
    $safe = (string)preg_replace_callback('/`([^`\n]{1,200})`/', static function ($m) use (&$blocks): string {
        $idx = count($blocks);
        $blocks[$idx] = '<code class="md-code">' . $m[1] . '</code>';
        return "%%MD_BLOCK_{$idx}%%";
    }, $safe);

    // 3. Цитаты (строки, начинающиеся с >)
    $safe = (string)preg_replace('/^&gt;\s?(.+)$/m', '<blockquote class="md-quote">$1</blockquote>', $safe);

    // 4. Жирный **text**, курсив *text*, зачёркнутый ~~text~~, спойлер ||text||
    $safe = (string)preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $safe);
    $safe = (string)preg_replace('/(?<!\*)\*([^\*\n]+?)\*(?!\*)/', '<em>$1</em>', $safe);
    $safe = (string)preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $safe);
    $safe = (string)preg_replace('/\|\|(.+?)\|\|/s', '<span class="md-spoiler js-spoiler" tabindex="0" title="Нажмите, чтобы показать">$1</span>', $safe);

    // 5. Ссылки, #хэштеги и @упоминания
    $safe = (string)preg_replace_callback('~https?://[^\s<]+~i', static function ($m): string {
        $url = rtrim($m[0], '.,;:!?)');
        $trail = substr($m[0], strlen($url));
        return '<a class="ext-link" href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $trail;
    }, $safe);
    $safe = (string)preg_replace_callback('/#([\p{L}\p{N}_]{2,40})/u', static fn($m) => '<a class="hashtag" href="' . e(tag_url($m[1])) . '">#' . $m[1] . '</a>', $safe);
    $safe = (string)preg_replace_callback('/@([a-zA-Z0-9_]{3,32})/', static fn($m) => '<a class="mention" href="' . e(profile_url($m[1])) . '">@' . $m[1] . '</a>', $safe);

    $safe = nl2br($safe);

    // Восстанавливаем блоки кода без лишних <br> внутри
    foreach ($blocks as $idx => $html) {
        $safe = str_replace("%%MD_BLOCK_{$idx}%%", $html, $safe);
    }
    $safe = str_replace("</blockquote><br />", "</blockquote>", $safe);
    return $safe;
}

function create_notification(PDO $pdo, int $userId, int $actorId, string $type, ?int $postId = null): void
{
    global $config;
    if ($userId === $actorId) {
        return;
    }
    $pdo->prepare('INSERT INTO notifications (user_id, actor_id, type, post_id) VALUES (?, ?, ?, ?)')
        ->execute([$userId, $actorId, $type, $postId]);

    $counts = get_unread_counts($pdo, $userId, false);
    realtime_publish('user#' . $userId, 'badges', [
        'notifications' => $counts['notifications'] + $counts['requests'],
        'messages'      => $counts['messages'],
    ]);

    if (!empty($config['vapid_public_key']) && !empty($config['vapid_private_key'])) {
        queue_dispatch($pdo, $config, 'push', [
            'user_id' => $userId,
            'title'   => $config['site_name'] ?? 'Пульс',
            'body'    => 'Новое уведомление (' . $type . ')',
            'url'     => $postId ? post_url($postId) : base_url('notifications.php'),
        ]);
    }
}

function is_blocked_between(PDO $pdo, int $userA, int $userB): bool
{
    if ($userA <= 0 || $userB <= 0 || $userA === $userB) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?) LIMIT 1');
    $stmt->execute([$userA, $userB, $userB, $userA]);
    return (bool)$stmt->fetchColumn();
}

function is_blocked_by(PDO $pdo, int $blockerId, int $blockedId): bool
{
    if ($blockerId <= 0 || $blockedId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM blocks WHERE blocker_id = ? AND blocked_id = ? LIMIT 1');
    $stmt->execute([$blockerId, $blockedId]);
    return (bool)$stmt->fetchColumn();
}

function can_view_profile_content(PDO $pdo, array $profile, ?array $viewer): bool
{
    if ($viewer && ((int)$profile['id'] === (int)$viewer['id'] || is_admin($viewer))) {
        return true;
    }
    if ($viewer && is_blocked_between($pdo, (int)$viewer['id'], (int)$profile['id'])) {
        return false;
    }
    if (empty($profile['is_private'])) {
        return true;
    }
    if (!$viewer) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM follows WHERE follower_id = ? AND following_id = ? AND status = 'accepted' LIMIT 1");
    $stmt->execute([$viewer['id'], $profile['id']]);
    return (bool)$stmt->fetchColumn();
}

function get_unread_counts(PDO $pdo, int $userId, bool $isAdmin = false): array
{
    $reportsSql = $isAdmin ? "(SELECT COUNT(*) FROM reports WHERE status = 'open')" : '0';
    $appealsSql = $isAdmin ? "(SELECT COUNT(*) FROM ban_appeals WHERE status = 'open')" : '0';
    $stmt = $pdo->prepare("
        SELECT
            (SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0) AS notifications,
            (SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0 AND is_deleted = 0) AS dm_unread,
            (SELECT COUNT(*) FROM group_chat_members gcm
                JOIN group_chat_messages gm ON gm.chat_id = gcm.chat_id
                WHERE gcm.user_id = ? AND gm.id > gcm.last_read_msg_id AND gm.sender_id != ?) AS gc_unread,
            (SELECT COUNT(*) FROM follows WHERE following_id = ? AND status = 'pending') AS requests,
            {$reportsSql} AS reports,
            {$appealsSql} AS appeals
    ");
    $stmt->execute([$userId, $userId, $userId, $userId, $userId]);
    $row = $stmt->fetch() ?: [];
    return [
        'notifications' => (int)($row['notifications'] ?? 0),
        'messages'      => (int)($row['dm_unread'] ?? 0) + (int)($row['gc_unread'] ?? 0),
        'requests'      => (int)($row['requests'] ?? 0),
        'reports'       => (int)($row['reports'] ?? 0) + (int)($row['appeals'] ?? 0),
    ];
}

function send_mail_lazy(PDO $pdo, array $config, string $to, string $subject, string $htmlBody): bool
{
    return queue_dispatch($pdo, $config, 'mail', [
        'to'      => $to,
        'subject' => $subject,
        'html'    => $htmlBody,
    ]);
}

function send_verification_email(PDO $pdo, array $config, int $userId, string $email, string $fullName): bool
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE users SET email_verify_token = ? WHERE id = ?')->execute([$token, $userId]);
    $link = absolute_url('verify_email.php?token=' . urlencode($token));
    $siteName = e($config['site_name'] ?? 'Пульс');
    $html = '<p>Здравствуйте, ' . e($fullName) . '!</p>'
          . "<p>Подтвердите ваш Email в социальной сети <strong>{$siteName}</strong>, перейдя по ссылке:</p>"
          . "<p><a href=\"{$link}\">{$link}</a></p>";
    return send_mail_lazy($pdo, $config, $email, 'Подтверждение Email — ' . ($config['site_name'] ?? 'Пульс'), $html);
}

/**
 * Публикует отложенные посты, время которых наступило, и пересчитывает hot_score свежих постов.
 */
function publish_scheduled_posts(PDO $pdo): int
{
    return (int)$pdo->exec("
        UPDATE posts
        SET status = 'published', created_at = NOW(), hot_score = 0.25
        WHERE status = 'scheduled' AND published_at IS NOT NULL AND published_at <= NOW()
    ");
}

function run_system_cleanup(PDO $pdo): array
{
    $published = publish_scheduled_posts($pdo);

    // Пересчитываем hot_score для публикаций за последние 14 дней (затухание по времени)
    $pdo->exec("
        UPDATE posts
        SET hot_score = (likes_count + 2 * comments_count + 3 * reposts_count + 0.5)
            / POW(GREATEST(0, TIMESTAMPDIFF(HOUR, created_at, NOW())) + 2, 1.5)
        WHERE status = 'published' AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
    ");

    $expired = $pdo->query('SELECT image_path, video_path FROM stories WHERE expires_at <= NOW()')->fetchAll();
    foreach ($expired as $st) {
        delete_uploaded_file($st['image_path'] ?? null);
        delete_uploaded_file($st['video_path'] ?? null);
    }

    return [
        'scheduled'   => $published,
        'stories'     => (int)$pdo->exec('DELETE FROM stories WHERE expires_at <= NOW()'),
        'resets'      => (int)$pdo->exec('DELETE FROM password_resets WHERE expires_at <= NOW()'),
        'rate_limits' => (int)$pdo->exec('DELETE FROM rate_limits WHERE reset_at <= NOW()'),
        'typing'      => (int)$pdo->exec('DELETE FROM typing_status WHERE updated_at < DATE_SUB(NOW(), INTERVAL 30 SECOND)'),
        'webrtc'      => (int)$pdo->exec('DELETE FROM webrtc_signals WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 MINUTE)'),
        'sessions'    => (int)$pdo->exec('DELETE FROM user_sessions WHERE last_active < DATE_SUB(NOW(), INTERVAL 30 DAY)'),
        'jobs'        => (int)$pdo->exec("DELETE FROM jobs WHERE status = 'done' AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)"),
    ];
}

function available_themes(): array
{
    static $themes = [
        'default'   => ['name' => 'Классическая',  'desc' => 'Светлая лаконичная тема по умолчанию',           'preview' => ['#f1f5f9', '#ffffff', '#4f46e5']],
        'colorful'  => ['name' => 'Цветная',       'desc' => 'Яркие градиенты и сочные акценты',               'preview' => ['#fdf2f8', '#ec4899', '#8b5cf6']],
        'material3' => ['name' => 'Material UI 3', 'desc' => 'Тональные поверхности и скругления Material You', 'preview' => ['#fef7ff', '#eaddff', '#6750a4']],
        'cyberpunk' => ['name' => 'Киберпанк',     'desc' => 'Тёмный неон, циан, маджента и острые грани',     'preview' => ['#070710', '#00f0ff', '#fcee0a']],
        'dark'      => ['name' => 'Тёмная тема',   'desc' => 'Комфортный ночной режим для глаз',               'preview' => ['#0b1120', '#111827', '#6366f1']],
    ];
    return $themes;
}

function sanitize_theme(?string $theme): string
{
    $key = strtolower(trim((string)($theme ?? 'default')));
    return isset(available_themes()[$key]) ? $key : 'default';
}
