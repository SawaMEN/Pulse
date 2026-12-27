<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/totp.php';

$me = require_login($pdo);
$generatedBackupCodes = $_SESSION['new_backup_codes'] ?? null;
unset($_SESSION['new_backup_codes']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        flash_set('error', 'Ошибка безопасности (CSRF).');
        redirect('settings.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'enable_2fa') {
        $pendingSecret = (string)($_SESSION['setup_totp_secret'] ?? '');
        $code = trim((string)($_POST['totp_code'] ?? ''));
        if ($pendingSecret === '' || !totp_verify($pendingSecret, $code)) {
            flash_set('error', 'Неверный 6-значный код. Проверьте время на телефоне и попробуйте снова.');
        } else {
            $codes = totp_generate_backup_codes(8);
            $hashes = array_map(static fn($c) => password_hash($c, PASSWORD_DEFAULT), $codes);
            $pdo->prepare('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_backup_codes = ? WHERE id = ?')
                ->execute([app_encrypt($pendingSecret), json_encode($hashes), $me['id']]);
            unset($_SESSION['setup_totp_secret']);
            $_SESSION['new_backup_codes'] = $codes;
            flash_set('success', 'Двухфакторная аутентификация (2FA) включена! Сохраните резервные коды ниже.');
        }
        redirect('settings.php#security');
    }

    if ($action === 'disable_2fa') {
        $pwd = (string)($_POST['password'] ?? '');
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([$me['id']]);
        if (!password_verify($pwd, (string)$st->fetchColumn())) {
            flash_set('error', 'Неверный пароль для отключения 2FA.');
        } else {
            $pdo->prepare('UPDATE users SET totp_enabled = 0, totp_secret = NULL, totp_backup_codes = NULL WHERE id = ?')->execute([$me['id']]);
            flash_set('success', 'Двухфакторная аутентификация отключена.');
        }
        redirect('settings.php#security');
    }

    if ($action === 'resend_verify') {
        if (!empty($me['email_verified'])) {
            flash_set('success', 'Ваш Email уже подтверждён.');
        } elseif (!check_rate_limit($pdo, 'resend_verify', 'u_' . $me['id'], 3, 900)) {
            flash_set('error', 'Письмо уже отправлялось недавно. Подождите 15 минут.');
        } else {
            send_verification_email($pdo, $config, (int)$me['id'], $me['email'], $me['full_name']);
            flash_set('success', 'Ссылка для подтверждения отправлена на ' . $me['email'] . '.');
        }
        redirect('settings.php#email-verify');
    }

    if ($action === 'update_profile') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $bio = trim((string)($_POST['bio'] ?? ''));
        $coverColor = trim((string)($_POST['cover_color'] ?? '#6366f1'));
        $isPrivate = !empty($_POST['is_private']) ? 1 : 0;

        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $coverColor)) {
            $coverColor = '#6366f1';
        }
        if (mb_strlen($fullName, 'UTF-8') < 2 || mb_strlen($fullName, 'UTF-8') > 80) {
            flash_set('error', 'Имя должно быть от 2 до 80 символов.');
            redirect('settings.php');
        }
        if (mb_strlen($bio, 'UTF-8') > 300) {
            flash_set('error', 'Описание не может превышать 300 символов.');
            redirect('settings.php');
        }

        $avatarPath = $me['avatar'];
        if (!empty($_FILES['avatar']['name'])) {
            $upload = upload_image($_FILES['avatar'], 'avatars', 6291456, 600);
            if (!$upload['ok']) {
                flash_set('error', $upload['error']);
                redirect('settings.php');
            }
            delete_uploaded_file($me['avatar']);
            $avatarPath = $upload['path'];
        }

        $pdo->prepare('UPDATE users SET full_name = ?, bio = ?, cover_color = ?, avatar = ?, is_private = ? WHERE id = ?')
            ->execute([$fullName, $bio, $coverColor, $avatarPath, $isPrivate, $me['id']]);
        if ($isPrivate === 0) {
            $pdo->prepare("UPDATE follows SET status = 'accepted' WHERE following_id = ? AND status = 'pending'")->execute([$me['id']]);
        }
        flash_set('success', 'Настройки профиля сохранены!');
        redirect('settings.php');
    }

    if ($action === 'create_api_token') {
        $tName = mb_substr(trim((string)($_POST['token_name'] ?? 'Mobile Client')), 0, 100, 'UTF-8') ?: 'Mobile Client';
        $rawTok = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO api_tokens (user_id, name, token_hash) VALUES (?, ?, ?)')->execute([$me['id'], $tName, hash('sha256', $rawTok)]);
        $_SESSION['new_api_token'] = $rawTok;
        flash_set('success', 'API-токен создан! Скопируйте его ниже — он показывается только один раз.');
        redirect('settings.php#api-tokens');
    }

    if ($action === 'revoke_api_token') {
        $tid = (int)($_POST['token_id'] ?? 0);
        $pdo->prepare('DELETE FROM api_tokens WHERE id = ? AND user_id = ?')->execute([$tid, $me['id']]);
        flash_set('success', 'API-токен отозван.');
        redirect('settings.php#api-tokens');
    }

    if ($action === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$me['id']]);
        $hash = (string)$stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            flash_set('error', 'Текущий пароль введён неверно.');
        } elseif (strlen($newPass) < 6) {
            flash_set('error', 'Новый пароль должен быть не короче 6 символов.');
        } elseif ($newPass !== $confirm) {
            flash_set('error', 'Новые пароли не совпадают.');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($newPass, PASSWORD_DEFAULT), $me['id']]);
            flash_set('success', 'Пароль успешно изменён!');
        }
        redirect('settings.php');
    }
}

$themes = available_themes();
$currentTheme = sanitize_theme($me['theme'] ?? 'default');
$currentLang = current_lang($me);

// Подготовка 2FA секрета для настройки
$setupSecret = '';
$otpUri = '';
if (empty($me['totp_enabled'])) {
    if (empty($_SESSION['setup_totp_secret'])) {
        $_SESSION['setup_totp_secret'] = totp_generate_secret(20);
    }
    $setupSecret = (string)$_SESSION['setup_totp_secret'];
    $otpUri = totp_provisioning_uri($config['site_name'] ?? 'Pulse', $me['username'], $setupSecret);
}

// Активные сессии
$sessStmt = $pdo->prepare('SELECT session_id, ip_address, user_agent, created_at, last_active FROM user_sessions WHERE user_id = ? ORDER BY last_active DESC LIMIT 20');
$sessStmt->execute([$me['id']]);
$activeSessions = $sessStmt->fetchAll();
$currentSid = session_id();

$newApiToken = $_SESSION['new_api_token'] ?? null;
unset($_SESSION['new_api_token']);

$pkStmt = $pdo->prepare('SELECT id, label, created_at FROM user_passkeys WHERE user_id = ? ORDER BY id DESC');
$pkStmt->execute([$me['id']]);
$passkeys = $pkStmt->fetchAll();

$tkStmt = $pdo->prepare('SELECT id, name, last_used_at, created_at FROM api_tokens WHERE user_id = ? ORDER BY id DESC');
$tkStmt->execute([$me['id']]);
$apiTokens = $tkStmt->fetchAll();

// Чёрный список
$blkStmt = $pdo->prepare('SELECT u.id, u.username, u.full_name, u.avatar, u.cover_color FROM blocks b JOIN users u ON u.id = b.blocked_id WHERE b.blocker_id = ? ORDER BY b.created_at DESC');
$blkStmt->execute([$me['id']]);
$blockedUsers = $blkStmt->fetchAll();

$pageTitle = t('settings.title');
$activeNav = 'settings';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="section-title"><?= e(t('settings.theme')) ?></h2>
    <div style="display:flex;gap:8px;margin-bottom:16px;align-items:center;">
        <span class="small muted">Язык интерфейса / Language:</span>
        <button type="button" class="btn btn-sm <?= $currentLang === 'ru' ? 'btn-primary' : 'btn-outline' ?> js-lang-toggle" data-next-lang="ru">Русский (RU)</button>
        <button type="button" class="btn btn-sm <?= $currentLang === 'en' ? 'btn-primary' : 'btn-outline' ?> js-lang-toggle" data-next-lang="en">English (EN)</button>
    </div>

    <div class="theme-cards-grid">
        <?php foreach ($themes as $key => $tInfo): ?>
            <button type="button" class="theme-card-btn <?= $currentTheme === $key ? 'active' : '' ?>" data-set-theme="<?= e($key) ?>">
                <div class="theme-card-preview theme-prev-<?= e($key) ?>">
                    <span class="prev-bar"></span>
                    <span class="prev-card">
                        <span class="prev-line w60"></span>
                        <span class="prev-line w90"></span>
                        <span class="prev-pill"></span>
                    </span>
                </div>
                <div class="theme-card-meta">
                    <div class="theme-card-title">
                        <span><?= e($tInfo['name']) ?></span>
                        <span class="theme-card-check">✓</span>
                    </div>
                    <div class="muted small"><?= e($tInfo['desc']) ?></div>
                </div>
            </button>
        <?php endforeach; ?>
    </div>
</div>

<!-- Безопасность: 2FA, Web Push, Активные сеансы -->
<div class="card" id="security">
    <h2 class="section-title"><?= e(t('settings.security')) ?></h2>

    <?php if ($generatedBackupCodes): ?>
        <div class="alert alert-success">
            <strong>Сохраните резервные коды 2FA</strong> (показываются один раз):
            <div class="backup-codes-grid">
                <?php foreach ($generatedBackupCodes as $bc): ?><code><?= e($bc) ?></code><?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="security-subblock">
        <h3 class="widget-title">Двухфакторная аутентификация (TOTP — Google Authenticator / Authy)</h3>
        <?php if (!empty($me['totp_enabled'])): ?>
            <p class="status-ok">✓ 2FA активна для вашего аккаунта.</p>
            <form method="post" class="form-stack" style="max-width:340px;">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="disable_2fa">
                <div class="field"><label>Пароль для отключения 2FA</label><input type="password" name="password" required></div>
                <button type="submit" class="btn btn-sm btn-danger">Отключить 2FA</button>
            </form>
        <?php else: ?>
            <p class="muted small">Добавьте аккаунт в приложение-аутентификатор (введите секрет вручную или используйте ссылку <code>otpauth://</code>), затем введите 6-значный код:</p>
            <div class="totp-box">
                <div><span class="muted small">Секретный ключ (Base32):</span> <code class="totp-secret"><?= e($setupSecret) ?></code></div>
                <div class="small" style="margin-top:4px;word-break:break-all;"><span class="muted">URI:</span> <code><?= e($otpUri) ?></code></div>
            </div>
            <form method="post" class="search-inline" style="margin-top:10px;max-width:380px;">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="enable_2fa">
                <input type="text" name="totp_code" placeholder="6-значный код (например 123456)" pattern="[0-9]{6}" required>
                <button type="submit" class="btn btn-primary btn-sm">Включить 2FA</button>
            </form>
        <?php endif; ?>
    </div>

    <hr class="divider">

    <div class="security-subblock">
        <div class="security-subblock">
        <div class="card-head-row">
            <h3 class="widget-title" style="margin:0;">🔑 Passkeys / WebAuthn (вход без пароля)</h3>
        </div>
        <?php if (passkey_origin()): ?><button type="button" class="btn btn-outline" id="registerPasskeyBtn">Добавить ключ доступа</button>
        <p class="muted small">Ключи из прежних версий добавьте заново.</p>
        <?php else: ?><p class="muted small">Для ключей доступа настройте HTTPS, SITE_URL и зависимости Composer.</p><?php endif; ?>
        <?php if ($passkeys): ?>
            <div class="session-list">
                <?php foreach ($passkeys as $pk): ?>
                    <div class="session-row js-passkey-row">
                        <div class="session-info">
                            <strong><?= e($pk['label']) ?></strong>
                            <div class="muted small">Добавлен: <?= date('d.m.Y H:i', strtotime($pk['created_at'])) ?></div>
                        </div>
                        <button type="button" class="btn btn-sm btn-ghost js-delete-passkey" data-id="<?= (int)$pk['id'] ?>">Удалить</button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <hr class="divider">
    <h3 class="widget-title">🔔 Web Push-уведомления (PWA)</h3>
        <p class="muted small">Получайте системные уведомления на телефон или ПК даже при закрытой вкладке.</p>
        <button type="button" class="btn btn-sm btn-outline" id="toggleWebPushBtn">Включить Push-уведомления</button>
    </div>

    <hr class="divider">

    <div class="security-subblock">
        <div class="card-head-row">
            <h3 class="widget-title" style="margin:0;">Активные сеансы (<?= count($activeSessions) ?>)</h3>
            <?php if (count($activeSessions) > 1): ?>
                <button type="button" class="btn btn-sm btn-outline js-revoke-other-sessions">Завершить все остальные</button>
            <?php endif; ?>
        </div>
        <div class="session-list">
            <?php foreach ($activeSessions as $s): ?>
                <?php $isCurrent = ($s['session_id'] === $currentSid); ?>
                <div class="session-row js-session-row" data-sid="<?= e($s['session_id']) ?>">
                    <div class="session-info">
                        <div class="small">
                            <strong><?= e(mb_strimwidth($s['user_agent'], 0, 75, '…')) ?></strong>
                            <?php if ($isCurrent): ?><span class="online-pill">текущий</span><?php endif; ?>
                        </div>
                        <div class="muted small">IP: <?= e($s['ip_address']) ?> · активность: <?= e(time_ago($s['last_active'])) ?></div>
                    </div>
                    <?php if (!$isCurrent): ?>
                        <button type="button" class="btn btn-sm btn-ghost js-revoke-session" data-sid="<?= e($s['session_id']) ?>">Завершить</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="card">
    <h2 class="section-title">Профиль и приватность</h2>
    <form method="post" enctype="multipart/form-data" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="update_profile">
        <div class="settings-avatar-row">
            <?= render_avatar($me, 'avatar-lg') ?>
            <div class="field">
                <label for="avatar">Новый аватар (автоматически сжимается в WebP)</label>
                <input id="avatar" type="file" name="avatar" accept="image/jpeg,image/png,image/gif,image/webp">
            </div>
        </div>
        <div class="field"><label for="full_name">Имя и фамилия</label><input id="full_name" type="text" name="full_name" value="<?= e($me['full_name']) ?>" required></div>
        <div class="field"><label for="bio">О себе</label><textarea id="bio" name="bio" rows="3" maxlength="300"><?= e($me['bio']) ?></textarea></div>
        <div class="field"><label for="cover_color">Цвет обложки и аватара</label><input id="cover_color" type="color" name="cover_color" value="<?= e($me['cover_color']) ?>" class="color-picker"></div>
        <label class="checkbox-row">
            <input type="checkbox" name="is_private" value="1" <?= !empty($me['is_private']) ? 'checked' : '' ?>>
            <span><strong>🔒 Закрытый аккаунт</strong> — ваши посты и истории будут видеть только одобренные подписчики.</span>
        </label>
        <button type="submit" class="btn btn-primary">Сохранить изменения</button>
    </form>
</div>

<div class="card" id="email-verify">
    <h2 class="section-title">📧 Подтверждение Email</h2>
    <?php if (!empty($me['email_verified'])): ?>
        <p class="status-ok">✓ Ваш Email (<?= e($me['email']) ?>) подтверждён.</p>
    <?php else: ?>
        <p class="muted small">Email <strong><?= e($me['email']) ?></strong> ещё не подтверждён.</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="resend_verify">
            <button type="submit" class="btn btn-sm btn-outline">Отправить письмо повторно</button>
        </form>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">🚫 Чёрный список (<?= count($blockedUsers) ?>)</h2>
    <?php if ($blockedUsers): ?>
        <div class="user-list">
            <?php foreach ($blockedUsers as $bu): ?>
                <div class="user-row js-blocked-row">
                    <a href="<?= e(profile_url($bu['username'])) ?>" class="user-row-info">
                        <?= render_avatar($bu, 'avatar-sm') ?>
                        <div>
                            <div class="user-row-name"><?= e($bu['full_name']) ?></div>
                            <div class="muted small">@<?= e($bu['username']) ?></div>
                        </div>
                    </a>
                    <button type="button" class="btn btn-sm btn-outline js-block-btn" data-user-id="<?= (int)$bu['id'] ?>">Разблокировать</button>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="muted small">Ваш чёрный список пуст.</p>
    <?php endif; ?>
</div>

<div class="card">
    <h2 class="section-title">Смена пароля</h2>
    <form method="post" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="change_password">
        <div class="field"><label for="current_password">Текущий пароль</label><input id="current_password" type="password" name="current_password" required></div>
        <div class="field"><label for="new_password">Новый пароль (от 6 символов)</label><input id="new_password" type="password" name="new_password" minlength="6" required></div>
        <div class="field"><label for="confirm_password">Повторите новый пароль</label><input id="confirm_password" type="password" name="confirm_password" minlength="6" required></div>
        <button type="submit" class="btn btn-outline">Обновить пароль</button>
    </form>
</div>

<!-- REST API v1 Токены -->
<div class="card" id="api-tokens">
    <h2 class="section-title">📱 Мобильный REST API v1 (Bearer-токены)</h2>
    <p class="muted small">Создайте персональный токен доступа для мобильных клиентов или интеграций (спецификация в <code>openapi.yaml</code>).</p>
    <?php if ($newApiToken): ?>
        <div class="alert alert-success">
            <strong>Ваш новый Bearer-токен (скопируйте сейчас):</strong>
            <div style="margin-top:6px;word-break:break-all;"><code><?= e($newApiToken) ?></code></div>
        </div>
    <?php endif; ?>
    <form method="post" class="search-inline" style="margin-bottom:12px;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_api_token">
        <input type="text" name="token_name" maxlength="100" placeholder="Название клиента (например, iPhone App)" required>
        <button type="submit" class="btn btn-primary btn-sm">Выпустить токен</button>
    </form>
    <?php if ($apiTokens): ?>
        <div class="session-list">
            <?php foreach ($apiTokens as $tk): ?>
                <div class="session-row">
                    <div class="session-info">
                        <strong><?= e($tk['name']) ?></strong>
                        <div class="muted small">Создан: <?= date('d.m.Y', strtotime($tk['created_at'])) ?><?= !empty($tk['last_used_at']) ? ' · использован: ' . e(time_ago($tk['last_used_at'])) : '' ?></div>
                    </div>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="revoke_api_token">
                        <input type="hidden" name="token_id" value="<?= (int)$tk['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-ghost">Отозвать</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Экспорт данных и удаление аккаунта -->
<div class="card">
    <h2 class="section-title"><?= e(t('settings.data')) ?></h2>
    <p class="muted small">Вы можете скачать полный архив своих данных (профиль, посты, комментарии, лайки, сообщения) или полностью удалить аккаунт.</p>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="<?= e(base_url('api/account.php?action=export')) ?>" class="btn btn-outline btn-sm">📥 Скачать мои данные (ZIP / JSON)</a>
        <button type="button" class="btn btn-danger btn-sm" id="deleteMyAccountBtn">🗑️ Удалить мой аккаунт</button>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
