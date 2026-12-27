<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

if (current_user($pdo)) {
    redirect('index.php');
}

$errors = [];
$old = ['full_name' => '', 'username' => '', 'email' => ''];


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $errors[] = 'Ошибка безопасности. Обновите страницу.';
    } elseif (!check_rate_limit($pdo, 'register', client_ip(), 5, 3600)) {
        $errors[] = 'Слишком много регистраций с вашего IP. Попробуйте через час.';
    } else {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $password2 = (string)($_POST['password_confirm'] ?? '');
        $old = ['full_name' => $fullName, 'username' => $username, 'email' => $email];

        if (mb_strlen($fullName, 'UTF-8') < 2 || mb_strlen($fullName, 'UTF-8') > 80) {
            $errors[] = 'Имя должно быть от 2 до 80 символов.';
        }
        if (!preg_match('/^[a-z0-9_]{3,24}$/', $username)) {
            $errors[] = 'Ник должен содержать 3–24 символа: латинские буквы, цифры или _.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Введите корректный Email.';
        }
        if (strlen($password) < 6) {
            $errors[] = 'Пароль должен быть не короче 6 символов.';
        }
        if ($password !== $password2) {
            $errors[] = 'Пароли не совпадают.';
        }

        if (!$errors) {
            $chk = $pdo->prepare('SELECT username, email FROM users WHERE username = ? OR email = ? LIMIT 1');
            $chk->execute([$username, $email]);
            if ($exists = $chk->fetch()) {
                if ($exists['username'] === $username) {
                    $errors[] = 'Этот @ник уже занят.';
                }
                if ($exists['email'] === $email) {
                    $errors[] = 'Пользователь с таким Email уже зарегистрирован.';
                }
            }
        }

        if (!$errors) {
            $colors = ['#6366f1', '#ec4899', '#10b981', '#f59e0b', '#3b82f6', '#8b5cf6', '#14b8a6'];
            $role = 'user';
            $isVerified = 0;
            $lang = current_lang();

            $pdo->prepare(
                'INSERT INTO users (username, email, password_hash, full_name, cover_color, lang, role, is_verified) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT), $fullName, $colors[array_rand($colors)], $lang, $role, $isVerified]);
            $newUid = (int)$pdo->lastInsertId();

            send_verification_email($pdo, $config, $newUid, $email, $fullName);
            complete_user_login($pdo, ['id' => $newUid, 'lang' => $lang]);

            flash_set(
                'success',
                $role === 'admin'
                    ? 'Добро пожаловать! Вам выданы права администратора. Ссылка для подтверждения Email отправлена.'
                    : 'Добро пожаловать в «Пульс»! Проверьте почту для подтверждения Email.'
            );
            redirect('index.php');
        }
    }
}

$isAuthPage = true;
$pageTitle = t('auth.register');
require __DIR__ . '/includes/header.php';
?>
<div class="card auth-card">
    <div class="auth-logo"><span class="brand-dot">●</span> <?= e($config['site_name'] ?? 'Пульс') ?></div>
    <h1><?= e(t('auth.register')) ?></h1>
    <p class="muted">Присоединяйтесь к сообществу за минуту</p>
    <?php if ($errors): ?>
        <div class="alert alert-error"><?php foreach ($errors as $err): ?><div>• <?= e($err) ?></div><?php endforeach; ?></div>
    <?php endif; ?>
    <form method="post" class="form-stack">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="field"><label for="full_name">Имя и фамилия</label><input id="full_name" type="text" name="full_name" value="<?= e($old['full_name']) ?>" required></div>
        <div class="field"><label for="username">Никнейм (латиницей)</label><input id="username" type="text" name="username" value="<?= e($old['username']) ?>" pattern="[a-zA-Z0-9_]{3,24}" required></div>
        <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="<?= e($old['email']) ?>" required></div>
        <div class="field"><label for="password">Пароль (от 6 символов)</label><input id="password" type="password" name="password" minlength="6" required></div>
        <div class="field"><label for="password_confirm">Повторите пароль</label><input id="password_confirm" type="password" name="password_confirm" minlength="6" required></div>
        <button type="submit" class="btn btn-primary btn-block">Зарегистрироваться</button>
    </form>
    <div class="auth-switch">Уже есть аккаунт? <a href="<?= e(base_url('login.php')) ?>">Войти</a></div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
