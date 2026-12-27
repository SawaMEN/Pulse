<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

if (current_user($pdo)) {
    redirect('index.php');
}

$isAuthPage = true;
$error = '';
$showAppealLink = false;
$loginValue = '';
$pending2faUid = (int)($_SESSION['pending_2fa_uid'] ?? 0);

if (isset($_GET['cancel_2fa'])) {
    unset($_SESSION['pending_2fa_uid']);
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Ошибка безопасности. Обновите страницу и попробуйте снова.';
    } elseif ($pending2faUid > 0 && ($_POST['step'] ?? '') === '2fa') {
        $code = trim((string)($_POST['totp_code'] ?? ''));
        if (!check_rate_limit($pdo, 'login_2fa', 'u_' . $pending2faUid, 6, 300)) {
            $error = 'Слишком много попыток ввода кода. Подождите 5 минут.';
        } else {
            require_once __DIR__ . '/includes/totp.php';
            $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND is_banned = 0 LIMIT 1');
            $uStmt->execute([$pending2faUid]);
            $u = $uStmt->fetch();
            $passed = false;
            if ($u && !empty($u['totp_secret'])) {
                $plainSecret = app_decrypt((string)$u['totp_secret']);
                if ($plainSecret !== '' && totp_verify($plainSecret, $code)) {
                    $passed = true;
                } elseif (!empty($u['totp_backup_codes'])) {
                    $hashes = json_decode((string)$u['totp_backup_codes'], true) ?: [];
                    $norm = strtoupper(trim($code));
                    foreach ($hashes as $idx => $h) {
                        if (password_verify($norm, (string)$h)) {
                            unset($hashes[$idx]);
                            $pdo->prepare('UPDATE users SET totp_backup_codes = ? WHERE id = ?')
                                ->execute([json_encode(array_values($hashes)), $u['id']]);
                            $passed = true;
                            break;
                        }
                    }
                }
            }
            if ($passed && $u) {
                unset($_SESSION['pending_2fa_uid']);
                clear_rate_limit($pdo, 'login_2fa', 'u_' . $u['id']);
                complete_user_login($pdo, $u);
                redirect('index.php');
            } else {
                $error = 'Неверный 6-значный или резервный код.';
            }
        }
    } else {
        $loginValue = trim((string)($_POST['login'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $rateKey = client_ip() . '|' . strtolower($loginValue);

        if (!check_rate_limit($pdo, 'login', $rateKey, 5, 600)) {
            $error = 'Слишком много неудачных попыток входа. Попробуйте через 10 минут.';
        } else {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? OR username = ? LIMIT 1');
            $stmt->execute([$loginValue, $loginValue]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password_hash'])) {
                if (!empty($user['is_banned'])) {
                    $_SESSION['banned_user_id'] = (int)$user['id'];
                    $reason = trim((string)($user['ban_reason'] ?? ''));
                    $error = 'Ваш аккаунт заблокирован' . ($reason !== '' ? ': ' . $reason : '.');
                    $showAppealLink = true;
                } elseif (!empty($user['totp_enabled']) && !empty($user['totp_secret'])) {
                    clear_rate_limit($pdo, 'login', $rateKey);
                    $_SESSION['pending_2fa_uid'] = (int)$user['id'];
                    redirect('login.php');
                } else {
                    clear_rate_limit($pdo, 'login', $rateKey);
                    complete_user_login($pdo, $user);
                    redirect('index.php');
                }
            } else {
                $error = 'Неверный логин/email или пароль.';
            }
        }
    }
}

$oauthEnabled = [
    'google' => !empty($config['oauth_google_id']),
    'github' => !empty($config['oauth_github_id']),
    'vk'     => !empty($config['oauth_vk_id']),
];

$pageTitle = $pending2faUid > 0 ? t('auth.2fa_title') : t('auth.login');
require __DIR__ . '/includes/header.php';
?>
<div class="card auth-card">
    <div class="auth-logo"><span class="brand-dot">●</span> <?= e($config['site_name'] ?? 'Пульс') ?></div>
    <?php if ($pending2faUid > 0): ?>
        <h1><?= e(t('auth.2fa_title')) ?></h1>
        <p class="muted"><?= e(t('auth.2fa_desc')) ?></p>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="step" value="2fa">
            <div class="field">
                <label for="totp_code">Код подтверждения</label>
                <input id="totp_code" type="text" name="totp_code" placeholder="123456 или XXXX-XXXX" autocomplete="one-time-code" required autofocus>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Подтвердить вход</button>
        </form>
        <div class="auth-switch"><a href="<?= e(base_url('login.php?cancel_2fa=1')) ?>">← Вернуться ко входу</a></div>
    <?php else: ?>
        <h1><?= e(t('auth.login')) ?></h1>
        <p class="muted">Введите email или имя пользователя для входа</p>
        <?php if ($error): ?>
            <div class="alert alert-error">
                <?= e($error) ?>
                <?php if ($showAppealLink): ?>
                    <div style="margin-top:6px;"><a href="<?= e(base_url('appeal.php')) ?>">Подать апелляцию на разблокировку →</a></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="field">
                <label for="login">Email или @ник</label>
                <input id="login" type="text" name="login" value="<?= e($loginValue) ?>" required autofocus>
            </div>
            <div class="field">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                    <label for="password">Пароль</label>
                    <a href="<?= e(base_url('forgot_password.php')) ?>" class="small"><?= e(t('auth.forgot')) ?></a>
                </div>
                <input id="password" type="password" name="password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Войти</button>
        </form>

        <?php if (passkey_origin()): ?><button type="button" class="btn btn-block btn-outline" id="passkeyLoginBtn">Войти с ключом доступа</button><?php endif; ?>
        <?php if (in_array(true, $oauthEnabled, true)): ?>
        <div class="oauth-divider"><span>или</span></div>
        <div class="oauth-stack">
            <?php if ($oauthEnabled['google']): ?><a href="<?= e(base_url('oauth.php?provider=google')) ?>" class="btn btn-outline btn-block">Войти через Google</a><?php endif; ?>
            <?php if ($oauthEnabled['github']): ?><a href="<?= e(base_url('oauth.php?provider=github')) ?>" class="btn btn-outline btn-block">Войти через GitHub</a><?php endif; ?>
            <?php if ($oauthEnabled['vk']): ?><a href="<?= e(base_url('oauth.php?provider=vk')) ?>" class="btn btn-outline btn-block">Войти через VK</a><?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="auth-switch">
            Нет аккаунта? <a href="<?= e(base_url('register.php')) ?>">Зарегистрироваться</a> ·
            <a href="<?= e(base_url('index.php')) ?>">Смотреть как гость</a>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
