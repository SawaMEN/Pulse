<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;
$slug = trim((string)($_GET['s'] ?? ''));

$stmt = $pdo->prepare('SELECT * FROM `groups` WHERE slug = ? LIMIT 1');
$stmt->execute([$slug]);
$group = $stmt->fetch();

if (!$group) {
    http_response_code(404);
    $pageTitle = 'Сообщество не найдено';
    require __DIR__ . '/includes/header.php';
    echo '<div class="card empty-state"><h2>Сообщество не найдено</h2><p><a href="' . e(base_url('groups.php')) . '">Все сообщества</a></p></div>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$mStmt = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ?');
$myRole = null;
if ($me) {
    $mStmt->execute([$group['id'], $viewerId]);
    $myRole = $mStmt->fetchColumn() ?: null;
}

$canPost = ($myRole !== null) && ($group['type'] === 'group' || in_array($myRole, ['owner', 'editor'], true));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_group_post') {
    if (!verify_csrf() || !$canPost) {
        flash_set('error', 'Нет прав для публикации в этом сообществе.');
        redirect(group_url($group['slug']));
    }
    $content = trim((string)($_POST['content'] ?? ''));
    $img = upload_image($_FILES['image'] ?? [], 'posts', 8388608, 1600);
    if (!$img['ok']) {
        flash_set('error', $img['error']);
        redirect(group_url($group['slug']));
    }
    if ($content === '' && empty($img['path'])) {
        flash_set('error', 'Напишите текст или прикрепите фото.');
        redirect(group_url($group['slug']));
    }
    $pdo->prepare('INSERT INTO posts (user_id, group_id, content) VALUES (?, ?, ?)')->execute([$me['id'], $group['id'], $content]);
    $pid = (int)$pdo->lastInsertId();
    if (!empty($img['path'])) {
        $pdo->prepare('INSERT INTO post_media (post_id, file_path, sort_order) VALUES (?, ?, 0)')->execute([$pid, $img['path']]);
    }
    if ($content !== '') {
        sync_post_hashtags($pdo, $pid, $content);
        require_once __DIR__ . '/includes/opengraph.php';
        if ($u = og_extract_first_url($content)) {
            og_fetch_and_cache($pdo, $u);
        }
    }
    flash_set('success', 'Запись опубликована!');
    redirect(group_url($group['slug']));
}

$cntMembers = (int)$pdo->query('SELECT COUNT(*) FROM group_members WHERE group_id = ' . (int)$group['id'])->fetchColumn();
$posts = fetch_posts($pdo, $viewerId, 'p.group_id = :gid', [':gid' => (int)$group['id']], 21, 0, false, false, 0, true);
$more = count($posts)>20;
$posts = array_slice($posts,0,20);

$members = $pdo->prepare('SELECT u.id, u.username, u.full_name, u.avatar, u.cover_color, u.is_verified, gm.role FROM group_members gm JOIN users u ON u.id = gm.user_id WHERE gm.group_id = ? ORDER BY FIELD(gm.role, "owner", "editor", "member"), gm.joined_at ASC LIMIT 50');
$members->execute([$group['id']]);
$memberList = $members->fetchAll();

$seoMeta = [
    'type'        => 'website',
    'title'       => $group['name'] . ' — ' . ($config['site_name'] ?? 'Пульс'),
    'description' => trim((string)$group['description']) ?: ('Сообщество ' . $group['name']),
    'url'         => absolute_url(ltrim(group_url($group['slug']), '/')),
];
$pageTitle = $group['name'];
$activeNav = 'groups';
require __DIR__ . '/includes/header.php';
?>

<div class="card profile-card">
    <div class="profile-cover" style="background: linear-gradient(135deg, <?= e($group['cover_color']) ?>, #0f172a);"></div>
    <div class="profile-body">
        <div class="profile-top-row">
            <?= render_avatar($group, 'avatar-xl profile-avatar') ?>
            <div class="profile-actions">
                <?php if ($me && $myRole !== 'owner'): ?>
                    <button type="button" class="btn <?= $myRole ? 'btn-outline' : 'btn-primary' ?> js-group-join" data-group-id="<?= (int)$group['id'] ?>">
                        <?= $myRole ? e(t('groups.leave')) : e(t('groups.join')) ?>
                    </button>
                <?php else: ?>
                    <span class="role-badge">Владелец</span>
                <?php endif; ?>
            </div>
        </div>
        <h1 class="profile-name"><?= e($group['name']) ?></h1>
        <div class="muted"><?= $group['type'] === 'channel' ? '📢 Канал' : '👥 Группа' ?> · /g/<?= e($group['slug']) ?> · <strong id="groupMembersCnt"><?= $cntMembers ?></strong> участников</div>
        <?php if (trim((string)$group['description']) !== ''): ?>
            <p class="profile-bio"><?= nl2br(e($group['description'])) ?></p>
        <?php endif; ?>
    </div>
</div>

<?php if ($canPost): ?>
<div class="card composer-card">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_group_post">
        <div class="composer-top">
            <?= render_avatar($me, 'avatar-md') ?>
            <textarea name="content" rows="2" maxlength="3000" placeholder="Опубликовать в «<?= e($group['name']) ?>»..."></textarea>
        </div>
        <div class="composer-footer">
            <label class="btn btn-ghost btn-sm file-label">
                🖼️ Фото
                <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
            </label>
            <button type="submit" class="btn btn-primary btn-sm">Опубликовать</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($myRole === 'owner' && count($memberList) > 1): ?>
<div class="card">
    <h3 class="widget-title">Участники и роли</h3>
    <div class="user-list">
        <?php foreach ($memberList as $mb): ?>
            <div class="user-row">
                <a href="<?= e(profile_url($mb['username'])) ?>" class="user-row-info">
                    <?= render_avatar($mb, 'avatar-sm') ?>
                    <div>
                        <div class="user-row-name"><?= e($mb['full_name']) ?><?= render_verified_badge($mb) ?> <span class="role-badge"><?= e($mb['role']) ?></span></div>
                        <div class="muted small">@<?= e($mb['username']) ?></div>
                    </div>
                </a>
                <?php if ($mb['role'] !== 'owner'): ?>
                    <button type="button" class="btn btn-sm btn-outline js-group-role" data-group-id="<?= (int)$group['id'] ?>" data-user-id="<?= (int)$mb['id'] ?>">
                        <?= $mb['role'] === 'editor' ? 'Сделать участником' : 'Назначить редактором' ?>
                    </button>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div id="feedContainer">
<?php if ($posts): ?>
    <?php foreach ($posts as $post): ?>
        <?php require __DIR__ . '/includes/post_card.php'; ?>
    <?php endforeach; ?>
<?php else: ?>
    <div class="card empty-state"><p class="muted">В этом сообществе пока нет записей.</p></div>
<?php endif; ?>
</div>

<?php if ($more): ?><div class="load-more-wrap"><button id="loadMoreBtn" class="btn btn-block btn-outline js-load-more" data-mode="group" data-group-id="<?= (int)$group['id'] ?>" data-offset="20">Загрузить ещё</button></div><?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
