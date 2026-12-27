<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$isAuthPage = true;
$bannedUid = (int)($_SESSION['banned_user_id'] ?? 0);
$error = '';
$sent = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Ошибка безопасности (CSRF).';
    } elseif (!check_rate_limit($pdo, 'appeal', client_ip(), 3, 3600)) {
        $error = 'Слишком много обращений. Попробуйте через час.';
    } else {
        $login = trim((string)($_POST['login'] ?? ''));
        $msg = trim((string)($_POST['message'] ?? ''));
        if (mb_strlen($msg, 'UTF-8') < 10 || mb_strlen($msg, 'UTF-8') > 2000) {
            $error = 'Опишите ситуацию подробнее (от 10 до 2000 символов).';
        } else {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE (id = ? OR email = ? OR username = ?) AND is_banned = 1 LIMIT 1');
            $stmt->execute([$bannedUid, $login, $login]);
            $uid = (int)$stmt->fetchColumn();
            if ($uid > 0) {
                $pdo->prepare('INSERT INTO ban_appeals (user_id, message) VALUES (?, ?)')->execute([$uid, $msg]);
                $sent = true;
            } else {
                $error = 'Заблокированный аккаунт с такими данными не найден.';
            }
        }
    }
}

$pageTitle = 'Обжалование блокировки';
require __DIR__ . '/includes/header.php';
?>
<div class="card auth-card">
    <div class="auth-logo"><span class="brand-dot">●</span> <?= e($config['site_name'] ?? 'Пульс') ?></div>
    <h1>Обжалование блокировки</h1>
    <?php if ($sent): ?>
        <div class="alert alert-success">Ваша апелляция отправлена администраторам и будет рассмотрена в ближайшее время.</div>
        <a href="<?= e(base_url('login.php')) ?>" class="btn btn-primary btn-block">На страницу входа</a>
    <?php else: ?>
        <p class="muted small">Если вы считаете, что аккаунт заблокирован ошибочно, отправьте пояснение модераторам.</p>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="field"><label>Ваш Email или @ник</label><input type="text" name="login" required></div>
            <div class="field"><label>Текст обращения</label><textarea name="message" rows="4" maxlength="2000" required placeholder="Объясните причину обращения..."></textarea></div>
            <button type="submit" class="btn btn-primary btn-block">Отправить апелляцию</button>
        </form>
        <div class="auth-switch"><a href="<?= e(base_url('login.php')) ?>">← Назад ко входу</a></div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
