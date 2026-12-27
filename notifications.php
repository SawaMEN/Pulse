<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = require_login($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf()) {
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$me['id']]);
    redirect('notifications.php');
}

// Входящие заявки на подписку (для закрытых аккаунтов)
$reqStmt = $pdo->prepare("
    SELECT f.id AS follow_id, u.id AS user_id, u.username, u.full_name, u.avatar, u.cover_color, u.is_verified, f.created_at
    FROM follows f
    JOIN users u ON u.id = f.follower_id
    WHERE f.following_id = ? AND f.status = 'pending' AND u.is_banned = 0
    ORDER BY f.created_at DESC
");
$reqStmt->execute([$me['id']]);
$followRequests = $reqStmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT n.*, u.username, u.full_name, u.avatar, u.cover_color, u.is_verified
    FROM notifications n
    JOIN users u ON u.id = n.actor_id
    WHERE n.user_id = ? AND u.is_banned = 0
    ORDER BY n.created_at DESC
    LIMIT 60
");
$stmt->execute([$me['id']]);
$items = $stmt->fetchAll();

$pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')->execute([$me['id']]);

$pageTitle = t('notif.title');
$activeNav = 'notifications';
require __DIR__ . '/includes/header.php';
?>

<?php if ($followRequests): ?>
<div class="card">
    <h2 class="section-title"><?= e(t('notif.requests')) ?> (<?= count($followRequests) ?>)</h2>
    <div class="user-list">
        <?php foreach ($followRequests as $fr): ?>
            <div class="user-row js-request-row" data-follow-id="<?= (int)$fr['follow_id'] ?>">
                <a href="<?= e(profile_url($fr['username'])) ?>" class="user-row-info">
                    <?= render_avatar($fr, 'avatar-md') ?>
                    <div>
                        <div class="user-row-name"><?= e($fr['full_name']) ?><?= render_verified_badge($fr) ?></div>
                        <div class="muted small">@<?= e($fr['username']) ?> · <?= e(time_ago($fr['created_at'])) ?></div>
                    </div>
                </a>
                <div class="admin-actions">
                    <button type="button" class="btn btn-sm btn-primary js-handle-request" data-follow-id="<?= (int)$fr['follow_id'] ?>" data-decision="accept">Принять</button>
                    <button type="button" class="btn btn-sm btn-outline js-handle-request" data-follow-id="<?= (int)$fr['follow_id'] ?>" data-decision="decline">Отклонить</button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-head-row">
        <h2 class="section-title" style="margin:0;"><?= e(t('notif.title')) ?></h2>
        <?php if ($items): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="btn btn-sm btn-ghost"><?= e(t('notif.mark_read')) ?></button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($items): ?>
        <div class="notif-list">
            <?php foreach ($items as $n): ?>
                <?php
                $link = $n['post_id']
                    ? post_url((int)$n['post_id'])
                    : profile_url($n['username']);
                $text = match ($n['type']) {
                    'like'           => 'оценил(а) ваш пост',
                    'comment'        => 'прокомментировал(а) ваш пост',
                    'follow'         => 'подписался(ась) на вас',
                    'mention'        => 'упомянул(а) вас в публикации или комментарии',
                    'repost'         => 'сделал(а) репост вашей публикации',
                    'follow_request' => 'запросил(а) подписку на ваш закрытый профиль',
                    default          => 'взаимодействовал(а) с вами',
                };
                $icon = match ($n['type']) {
                    'like'           => '❤️',
                    'comment'        => '💬',
                    'follow'         => '➕',
                    'mention'        => '@',
                    'repost'         => '🔁',
                    'follow_request' => '🔒',
                    default          => '🔔',
                };
                ?>
                <a href="<?= e($link) ?>" class="notif-item <?= empty($n['is_read']) ? 'unread' : '' ?>">
                    <?= render_avatar($n, 'avatar-md') ?>
                    <div class="notif-body">
                        <div><strong><?= e($n['full_name']) ?><?= render_verified_badge($n) ?></strong> <?= $text ?></div>
                        <div class="muted small"><?= e(time_ago($n['created_at'])) ?></div>
                    </div>
                    <span class="notif-icon"><?= $icon ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="muted empty-state"><?= e(t('notif.empty')) ?></p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
