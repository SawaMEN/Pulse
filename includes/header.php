<?php
$pageTitle = $pageTitle ?? 'Пульс';
$activeNav = $activeNav ?? '';
$isAuthPage = $isAuthPage ?? false;
$seoMeta = $seoMeta ?? [];
$me = current_user($pdo);
$lang = current_lang($me);
$isAdminUser = is_admin($me);
$unread = $me ? get_unread_counts($pdo, (int)$me['id'], $isAdminUser) : ['notifications' => 0, 'messages' => 0, 'requests' => 0, 'reports' => 0];
$flash = flash_get();
$siteName = $config['site_name'] ?? 'Пульс';
$themesList = available_themes();
$activeTheme = $me ? sanitize_theme($me['theme'] ?? 'default') : 'default';
$totalNotifBadge = $unread['notifications'] + $unread['requests'];
$rtConfig = [
    'driver' => realtime_is_centrifugo() ? 'centrifugo' : 'sse',
    'ws_url' => $config['centrifugo_ws_url'] ?? '',
    'token'  => ($me && realtime_is_centrifugo()) ? realtime_client_token((int)$me['id']) : '',
];
$ogTitle = $seoMeta['title'] ?? ($pageTitle . ' — ' . $siteName);
$ogDesc = $seoMeta['description'] ?? ($siteName . ' — современная социальная сеть с лентой, сообществами, историями и чатами.');
$ogImage = $seoMeta['image'] ?? absolute_url('assets/icons/icon-512.svg');
$ogUrl = $seoMeta['url'] ?? absolute_url(ltrim((string)($_SERVER['REQUEST_URI'] ?? '/'), '/'));
$ogType = $seoMeta['type'] ?? 'website';
$jsonLd = $seoMeta['json_ld'] ?? null;
$nonce = csp_nonce();
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>" data-theme="<?= e($activeTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="theme-color" content="#4f46e5">
    <meta name="description" content="<?= e(mb_strimwidth($ogDesc, 0, 160, '…')) ?>">
    <meta property="og:site_name" content="<?= e($siteName) ?>">
    <meta property="og:type" content="<?= e($ogType) ?>">
    <meta property="og:title" content="<?= e($ogTitle) ?>">
    <meta property="og:description" content="<?= e(mb_strimwidth($ogDesc, 0, 200, '…')) ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta property="og:url" content="<?= e($ogUrl) ?>">
    <meta name="twitter:card" content="<?= !empty($seoMeta['image']) ? 'summary_large_image' : 'summary' ?>">
    <meta name="twitter:title" content="<?= e($ogTitle) ?>">
    <meta name="twitter:description" content="<?= e(mb_strimwidth($ogDesc, 0, 200, '…')) ?>">
    <meta name="twitter:image" content="<?= e($ogImage) ?>">
    <link rel="canonical" href="<?= e($ogUrl) ?>">
    <link rel="manifest" href="<?= e(base_url('manifest.json')) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= e(base_url('assets/icons/icon-192.svg')) ?>">
    <title><?= e($pageTitle) ?> — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/style.css')) ?>">
    <?php if (is_array($jsonLd)): ?>
    <script type="application/ld+json" nonce="<?= e($nonce) ?>"><?= json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
    <?php endif; ?>
    <script nonce="<?= e($nonce) ?>">
        (function() {
            const valid = ['default', 'colorful', 'material3', 'cyberpunk', 'dark'];
            const serverTheme = <?= json_encode($me ? $activeTheme : null) ?>;
            const stored = localStorage.getItem('pulse_theme');
            const theme = serverTheme && valid.includes(serverTheme)
                ? serverTheme
                : (stored && valid.includes(stored) ? stored : 'default');
            document.documentElement.setAttribute('data-theme', theme);
            localStorage.setItem('pulse_theme', theme);
        })();
    </script>
</head>
<body data-base="<?= e(rtrim(base_url(''), '/')) ?>"
      data-me-id="<?= $me ? (int)$me['id'] : 0 ?>"
      data-is-admin="<?= $isAdminUser ? '1' : '0' ?>"
      data-lang="<?= e($lang) ?>"
      data-realtime="<?= e(json_encode($rtConfig, JSON_UNESCAPED_UNICODE)) ?>"
      data-vapid="<?= e((string)($config['vapid_public_key'] ?? '')) ?>">
<?php
$renderThemePicker = function (string $extraClass = '') use ($themesList, $activeTheme, $lang): void {
    ?>
    <button type="button" class="theme-trigger js-lang-toggle" data-next-lang="<?= $lang === 'ru' ? 'en' : 'ru' ?>" title="Switch language / Сменить язык">
        <?= strtoupper($lang) ?>
    </button>
    <div class="theme-picker <?= e($extraClass) ?>" data-theme-picker>
        <button type="button" class="theme-trigger" aria-haspopup="true" aria-expanded="false" title="<?= e(t('top.theme')) ?>">
            <span class="theme-trigger-icon">🎨</span>
            <span class="hide-sm theme-trigger-label"><?= e(t('top.theme')) ?></span>
        </button>
        <div class="theme-menu" hidden>
            <div class="theme-menu-head"><?= e(t('top.theme')) ?></div>
            <?php foreach ($themesList as $tKey => $tInfo): ?>
                <button type="button" class="theme-option <?= $activeTheme === $tKey ? 'active' : '' ?>" data-set-theme="<?= e($tKey) ?>">
                    <span class="theme-dots" aria-hidden="true">
                        <?php foreach ($tInfo['preview'] as $hex): ?>
                            <span style="background:<?= e($hex) ?>"></span>
                        <?php endforeach; ?>
                    </span>
                    <span class="theme-option-text">
                        <strong><?= e($tInfo['name']) ?></strong>
                        <small><?= e($tInfo['desc']) ?></small>
                    </span>
                    <span class="theme-check">✓</span>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
};
?>
<?php if (!$isAuthPage): ?>
<header class="topbar">
    <div class="topbar-inner">
        <a href="<?= e(base_url('index.php')) ?>" class="brand">
            <span class="brand-dot">●</span> <?= e($siteName) ?>
        </a>
        <form class="topbar-search" action="<?= e(base_url('explore.php')) ?>" method="get">
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="<?= e(t('top.search')) ?>">
        </form>
        <div class="topbar-actions">
            <button type="button" class="btn btn-sm btn-outline" id="pwaInstallBtn" hidden title="Установить приложение">📲</button>
            <?php $renderThemePicker(); ?>
            <?php if ($me): ?>
                <a href="<?= e(profile_url($me['username'])) ?>" class="topbar-user">
                    <?= render_avatar($me, 'avatar-sm') ?>
                    <span class="hide-sm"><?= e($me['full_name']) ?></span>
                </a>
            <?php else: ?>
                <a href="<?= e(base_url('login.php')) ?>" class="btn btn-sm btn-outline">Войти</a>
                <a href="<?= e(base_url('register.php')) ?>" class="btn btn-sm btn-primary hide-sm">Регистрация</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<div class="app-layout <?= !empty($hideRightSidebar) ? 'wide-main' : '' ?>">
    <aside class="sidebar-left">
        <nav class="nav-menu">
            <a href="<?= e(base_url('index.php')) ?>" class="nav-link <?= $activeNav === 'feed' ? 'active' : '' ?>">
                <span>🏠</span><span><?= e(t('nav.feed')) ?></span>
            </a>
            <a href="<?= e(base_url('explore.php')) ?>" class="nav-link <?= $activeNav === 'explore' ? 'active' : '' ?>">
                <span>🔍</span><span><?= e(t('nav.explore')) ?></span>
            </a>
            <a href="<?= e(base_url('groups.php')) ?>" class="nav-link <?= $activeNav === 'groups' ? 'active' : '' ?>">
                <span>👥</span><span><?= e(t('nav.groups')) ?></span>
            </a>
            <?php if ($me): ?>
                <a href="<?= e(base_url('messages.php')) ?>" class="nav-link <?= $activeNav === 'messages' ? 'active' : '' ?>">
                    <span>✉️</span><span><?= e(t('nav.messages')) ?></span>
                    <span class="badge" id="navMsgBadge" <?= $unread['messages'] > 0 ? '' : 'hidden' ?>><?= $unread['messages'] ?></span>
                </a>
                <a href="<?= e(base_url('notifications.php')) ?>" class="nav-link <?= $activeNav === 'notifications' ? 'active' : '' ?>">
                    <span>🔔</span><span><?= e(t('nav.notifications')) ?></span>
                    <span class="badge" id="navNotifBadge" <?= $totalNotifBadge > 0 ? '' : 'hidden' ?>><?= $totalNotifBadge ?></span>
                </a>
                <a href="<?= e(profile_url($me['username'])) ?>" class="nav-link <?= $activeNav === 'profile' ? 'active' : '' ?>">
                    <span>👤</span><span><?= e(t('nav.profile')) ?></span>
                </a>
                <a href="<?= e(base_url('settings.php')) ?>" class="nav-link <?= $activeNav === 'settings' ? 'active' : '' ?>">
                    <span>⚙️</span><span><?= e(t('nav.settings')) ?></span>
                </a>
                <?php if ($isAdminUser): ?>
                <a href="<?= e(base_url('admin.php')) ?>" class="nav-link <?= $activeNav === 'admin' ? 'active' : '' ?>">
                    <span>🛡️</span><span><?= e(t('nav.admin')) ?></span>
                    <?php if ($unread['reports'] > 0): ?>
                        <span class="badge"><?= $unread['reports'] ?></span>
                    <?php endif; ?>
                </a>
                <?php endif; ?>
                <form action="<?= e(base_url('logout.php')) ?>" method="post" class="nav-logout-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button type="submit" class="nav-link nav-logout"><span>🚪</span><span><?= e(t('nav.logout')) ?></span></button>
                </form>
            <?php else: ?>
                <div class="nav-logout-form">
                    <a href="<?= e(base_url('login.php')) ?>" class="nav-link"><span>🔑</span><span>Войти</span></a>
                    <a href="<?= e(base_url('register.php')) ?>" class="nav-link active"><span>✨</span><span>Регистрация</span></a>
                </div>
            <?php endif; ?>
        </nav>
    </aside>

    <main class="main-col">
        <?php if ($me && is_user_muted($me)): ?>
            <div class="alert alert-error">🔇 Ваш аккаунт в режиме «только чтение» (мут) до <strong><?= date('d.m.Y H:i', strtotime((string)$me['muted_until'])) ?></strong>.</div>
        <?php endif; ?>
        <?php if ($me && empty($me['email_verified']) && $activeNav !== 'settings'): ?>
            <div class="alert alert-info email-banner">
                <span>📧 Email <strong><?= e($me['email']) ?></strong> не подтверждён.</span>
                <a href="<?= e(base_url('settings.php#email-verify')) ?>" class="btn btn-sm btn-outline">Подтвердить</a>
            </div>
        <?php endif; ?>
        <?php if ($flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
        <?php endif; ?>
<?php else: ?>
<div class="auth-theme-bar">
    <?php $renderThemePicker('theme-picker-auth'); ?>
</div>
<div class="auth-wrapper">
    <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endif; ?>
<?php endif; ?>
