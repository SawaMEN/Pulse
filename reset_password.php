<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$rawToken = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$tokenHash = $rawToken !== '' ? hash('sha256', $rawToken) : '';

$resetRow = null;
if ($tokenHash !== '') {
    $stmt = $pdo->prepare('SELECT pr.id, pr.user_id, u.username FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.token_hash = ? AND pr.expires_at > NOW() LIMIT 1');
    $stmt->execute([$tokenHash]);
    $resetRow = $stmt->fetch() ?: null;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resetRow) {
    if (!verify_csrf()) {
        $error = 'Ошибка безопасности (CSRF).';
    } else {
        $p1 = (string)($_POST['password'] ?? '');
        $p2 = (string)($_POST['password_confirm'] ?? '');
        if (strlen($p1) < 6) {
            $error = 'Пароль должен быть не короче 6 символов.';
        } elseif ($p1 !== $p2) {
            $error = 'Пароли не совпадают.';
        } else {
            $pdo->beginTransaction();
            $claim = $pdo->prepare('DELETE FROM password_resets WHERE id=? AND expires_at>NOW()');
            $claim->execute([$resetRow['id']]);
            if (!$claim->rowCount()) { $pdo->rollBack(); redirect('login.php'); }
            foreach (['user_sessions','api_tokens'] as $table) {
                $pdo->prepare("DELETE FROM {$table} WHERE user_id=?")->execute([$resetRow['user_id']]);
            }
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($p1, PASSWORD_DEFAULT), $resetRow['user_id']]);
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$resetRow['user_id']]);
            $pdo->commit();
            flash_set('success', 'Пароль успешно обновлён! Войдите с новым паролем.');
            redirect('login.php');
        }
    }
}

$isAuthPage = true;
$pageTitle = 'Новый пароль';
require __DIR__ . '/includes/header.php';
?>
<div class="card auth-card">
    <div class="auth-logo"><span class="brand-dot">●</span> <?= e($config['site_name'] ?? 'Пульс') ?></div>
    <h1>Задайте новый пароль</h1>

    <?php if (!$resetRow): ?>
        <div class="alert alert-error">Ссылка для сброса пароля недействительна или устарела.</div>
        <a href="<?= e(base_url('forgot_password.php')) ?>" class="btn btn-primary btn-block">Запросить новую ссылку</a>
    <?php else: ?>
        <p class="muted">Аккаунт: <strong>@<?= e($resetRow['username']) ?></strong></p>
        <?php if ($error): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="token" value="<?= e($rawToken) ?>">
            <div class="field">
                <label for="password">Новый пароль (от 6 символов)</label>
                <input id="password" type="password" name="password" minlength="6" required autofocus>
            </div>
            <div class="field">
                <label for="password_confirm">Повторите пароль</label>
                <input id="password_confirm" type="password" name="password_confirm" minlength="6" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Сохранить пароль</button>
        </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
