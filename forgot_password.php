<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

if (current_user($pdo)) {
    redirect('index.php');
}

$sent = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Ошибка безопасности (CSRF).';
    } elseif (!check_rate_limit($pdo, 'forgot_pw', client_ip(), 5, 900)) {
        $error = 'Слишком много запросов на сброс пароля. Подождите 15 минут.';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Введите корректный Email.';
        } else {
            $stmt = $pdo->prepare('SELECT id, full_name, email FROM users WHERE email = ? AND is_banned = 0 LIMIT 1');
            $stmt->execute([$email]);
            if ($u = $stmt->fetch()) {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$u['id']]);
                $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))')
                    ->execute([$u['id'], $tokenHash]);

                $link = absolute_url('reset_password.php?token=' . urlencode($rawToken));
                $siteName = e($config['site_name'] ?? 'Пульс');
                $html = '<p>Здравствуйте, ' . e($u['full_name']) . '!</p>'
                      . "<p>Для сброса пароля в <strong>{$siteName}</strong> перейдите по ссылке (действует 1 час):</p>"
                      . "<p><a href=\"{$link}\">{$link}</a></p>";
                send_mail_lazy($pdo, $config, $u['email'], 'Сброс пароля — ' . ($config['site_name'] ?? 'Пульс'), $html);
            }
            $sent = true;
        }
    }
}

$isAuthPage = true;
$pageTitle = 'Восстановление пароля';
require __DIR__ . '/includes/header.php';
?>
<div class="card auth-card">
    <div class="auth-logo"><span class="brand-dot">●</span> <?= e($config['site_name'] ?? 'Пульс') ?></div>
    <h1>Сброс пароля</h1>
    <?php if ($sent): ?>
        <div class="alert alert-success">
            Если аккаунт с таким Email существует, мы отправили письмо со ссылкой для сброса пароля (действует 1 час).
            <?php if (($config['mail_driver'] ?? 'log') === 'log'): ?>
                <div class="small" style="margin-top:6px;"><em>Режим log: ссылка записана в <code>storage/mail.log</code>.</em></div>
            <?php endif; ?>
        </div>
        <a href="<?= e(base_url('login.php')) ?>" class="btn btn-primary btn-block">Вернуться ко входу</a>
    <?php else: ?>
        <p class="muted">Введите Email, указанный при регистрации</p>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" required autofocus></div>
            <button type="submit" class="btn btn-primary btn-block">Отправить ссылку</button>
        </form>
        <div class="auth-switch"><a href="<?= e(base_url('login.php')) ?>">← Назад ко входу</a></div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
