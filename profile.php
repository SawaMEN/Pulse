<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;

$username = trim((string)($_GET['u'] ?? ''));
if ($username === '') {
    if (!$me) {
        redirect('login.php');
    }
    $profile = $me;
} else {
    $stmt = $pdo->prepare(
        'SELECT id, username, full_name, bio, avatar, cover_color, role, is_verified, is_private, is_banned, created_at, last_seen
         FROM users WHERE username = ? LIMIT 1'
    );
    $stmt->execute([$username]);
    $profile = $stmt->fetch();
    if (!$profile || !empty($profile['is_banned'])) {
        http_response_code(404);
        $pageTitle = 'Пользователь не найден';
        require __DIR__ . '/includes/header.php';
        echo '<div class="card empty-state"><h2>Пользователь не найден</h2><p><a href="' . e(base_url('index.php')) . '">Вернуться в ленту</a></p></div>';
        require __DIR__ . '/includes/footer.php';
        exit;
    }
}

$isOwn = $me && ((int)$profile['id'] === (int)$me['id']);
$iBlockedThem = $me && !$isOwn && is_blocked_by($pdo, $viewerId, (int)$profile['id']);
$theyBlockedMe = $me && !$isOwn && is_blocked_by($pdo, (int)$profile['id'], $viewerId);

$statsStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM posts WHERE user_id = ? AND status = 'published') AS posts_count,
        (SELECT COUNT(*) FROM follows WHERE following_id = ? AND status = 'accepted') AS followers_count,
        (SELECT COUNT(*) FROM follows WHERE follower_id = ? AND status = 'accepted') AS following_count,
        (SELECT status FROM follows WHERE follower_id = ? AND following_id = ? LIMIT 1) AS follow_status
");
$statsStmt->execute([$profile['id'], $profile['id'], $profile['id'], $viewerId, $profile['id']]);
$stats = $statsStmt->fetch();

$canView = !$iBlockedThem && !$theyBlockedMe && can_view_profile_content($pdo, $profile, $me);

$tab = $_GET['tab'] ?? 'posts';
if (!in_array($tab, ['posts', 'drafts', 'bookmarks', 'followers', 'following'], true)) {
    $tab = 'posts';
}
if (in_array($tab, ['bookmarks', 'drafts'], true) && !$isOwn) {
    $tab = 'posts';
}

$posts = [];
$people = [];
$hasMore = false;
$lastPostId = 0;
$perPage = 15;

if ($canView) {
    if ($tab === 'posts') {
        $posts = fetch_posts($pdo, $viewerId, 'p.user_id = :uid', [':uid' => (int)$profile['id']], $perPage + 1, 0, false, false, 0, true);
    } elseif ($tab === 'drafts') {
        $posts = fetch_posts($pdo, $viewerId, "p.user_id = :uid AND p.status IN ('draft', 'scheduled')", [':uid' => $viewerId], 50, 0, false, false, 0, false, true);
    } elseif ($tab === 'bookmarks') {
        $posts = fetch_posts($pdo, $viewerId, 'p.id IN (SELECT post_id FROM bookmarks WHERE user_id = :buid)', [':buid' => $viewerId], $perPage + 1);
    } elseif ($tab === 'followers') {
        $s = $pdo->prepare("SELECT u.id, u.username, u.full_name, u.avatar, u.cover_color, u.bio, u.is_verified FROM follows f JOIN users u ON u.id = f.follower_id WHERE f.following_id = ? AND f.status = 'accepted' AND u.is_banned = 0 ORDER BY f.created_at DESC");
        $s->execute([$profile['id']]);
        $people = $s->fetchAll();
    } elseif ($tab === 'following') {
        $s = $pdo->prepare("SELECT u.id, u.username, u.full_name, u.avatar, u.cover_color, u.bio, u.is_verified FROM follows f JOIN users u ON u.id = f.following_id WHERE f.follower_id = ? AND f.status = 'accepted' AND u.is_banned = 0 ORDER BY f.created_at DESC");
        $s->execute([$profile['id']]);
        $people = $s->fetchAll();
    }

    if ($tab !== 'drafts' && count($posts) > $perPage) {
        $hasMore = true;
        $posts = array_slice($posts, 0, $perPage);
    }
    $lastPostId = $posts ? (int)end($posts)['id'] : 0;
}

$fStatus = $stats['follow_status'] ?? null;
$followBtnText = match ($fStatus) {
    'accepted' => 'Вы подписаны',
    'pending'  => 'Заявка отправлена',
    default    => !empty($profile['is_private']) ? 'Запросить подписку' : 'Подписаться',
};

$seoMeta = [
    'type'        => 'profile',
    'title'       => $profile['full_name'] . ' (@' . $profile['username'] . ') — ' . ($config['site_name'] ?? 'Пульс'),
    'description' => trim((string)$profile['bio']) !== '' ? $profile['bio'] : ('Профиль @' . $profile['username'] . ' в социальной сети «Пульс»'),
    'image'       => !empty($profile['avatar']) ? absolute_url(ltrim(media_url($profile['avatar']), '/')) : null,
    'url'         => absolute_url(ltrim(profile_url($profile['username']), '/')),
    'json_ld'     => [
        '@context'      => 'https://schema.org',
        '@type'         => 'Person',
        'name'          => $profile['full_name'],
        'alternateName' => '@' . $profile['username'],
        'description'   => (string)$profile['bio'],
        'url'           => absolute_url(ltrim(profile_url($profile['username']), '/')),
    ],
];

$pageTitle = $profile['full_name'];
$activeNav = $isOwn ? 'profile' : '';
require __DIR__ . '/includes/header.php';
?>

<div class="card profile-card">
    <div class="profile-cover" style="background: linear-gradient(135deg, <?= e($profile['cover_color']) ?>, #1e293b);"></div>
    <div class="profile-body">
        <div class="profile-top-row">
            <?= render_avatar($profile, 'avatar-xl profile-avatar') ?>
            <div class="profile-actions">
                <?php if ($isOwn): ?>
                    <a href="<?= e(base_url('settings.php')) ?>" class="btn btn-outline">Редактировать</a>
                <?php elseif ($me): ?>
                    <?php if (!$iBlockedThem && !$theyBlockedMe): ?>
                        <a href="<?= e(base_url('messages.php?u=' . urlencode($profile['username']))) ?>" class="btn btn-outline">Написать</a>
                        <button type="button"
                                class="btn <?= $fStatus ? 'btn-outline' : 'btn-primary' ?> js-follow-btn"
                                data-user-id="<?= (int)$profile['id'] ?>"
                                data-private="<?= !empty($profile['is_private']) ? '1' : '0' ?>">
                            <?= $followBtnText ?>
                        </button>
                    <?php endif; ?>
                    <button type="button"
                            class="btn btn-sm <?= $iBlockedThem ? 'btn-danger' : 'btn-ghost' ?> js-block-btn"
                            data-user-id="<?= (int)$profile['id'] ?>"
                            title="<?= $iBlockedThem ? 'Разблокировать' : 'Добавить в чёрный список' ?>">
                        <?= $iBlockedThem ? 'Разблокировать' : '🚫' ?>
                    </button>
                <?php else: ?>
                    <a href="<?= e(base_url('login.php')) ?>" class="btn btn-primary btn-sm">Войти, чтобы подписаться</a>
                <?php endif; ?>
            </div>
        </div>

        <h1 class="profile-name">
            <?= e($profile['full_name']) ?><?= render_verified_badge($profile) ?>
            <?php if (!empty($profile['is_private'])): ?><span class="private-pill" title="Закрытый аккаунт">🔒</span><?php endif; ?>
            <?php if (is_online($profile['last_seen']) && !$theyBlockedMe): ?><span class="online-pill">онлайн</span><?php endif; ?>
        </h1>
        <div class="muted">@<?= e($profile['username']) ?> · на сайте с <?= date('d.m.Y', strtotime($profile['created_at'])) ?></div>

        <?php if ($canView && trim((string)$profile['bio']) !== ''): ?>
            <p class="profile-bio"><?= nl2br(e($profile['bio'])) ?></p>
        <?php endif; ?>

        <div class="profile-stats">
            <a href="<?= e(profile_url($profile['username'], ['tab' => 'posts'])) ?>"><strong><?= (int)$stats['posts_count'] ?></strong> <span>постов</span></a>
            <a href="<?= e(profile_url($profile['username'], ['tab' => 'followers'])) ?>"><strong id="followersCount"><?= (int)$stats['followers_count'] ?></strong> <span>подписчиков</span></a>
            <a href="<?= e(profile_url($profile['username'], ['tab' => 'following'])) ?>"><strong><?= (int)$stats['following_count'] ?></strong> <span>подписок</span></a>
        </div>
    </div>
</div>

<?php if ($iBlockedThem): ?>
    <div class="card empty-state"><h3>Пользователь в вашем чёрном списке</h3></div>
<?php elseif ($theyBlockedMe): ?>
    <div class="card empty-state"><h3>Доступ ограничен</h3></div>
<?php elseif (!$canView): ?>
    <div class="card empty-state"><h3>🔒 Это закрытый аккаунт</h3><p class="muted">Подпишитесь и дождитесь одобрения владельца.</p></div>
<?php else: ?>
    <div class="tabs">
        <a href="<?= e(profile_url($profile['username'], ['tab' => 'posts'])) ?>" class="tab <?= $tab === 'posts' ? 'active' : '' ?>">Посты</a>
        <?php if ($isOwn): ?>
            <a href="<?= e(profile_url($profile['username'], ['tab' => 'drafts'])) ?>" class="tab <?= $tab === 'drafts' ? 'active' : '' ?>">📝 Черновики</a>
            <a href="<?= e(profile_url($profile['username'], ['tab' => 'bookmarks'])) ?>" class="tab <?= $tab === 'bookmarks' ? 'active' : '' ?>">Закладки</a>
        <?php endif; ?>
        <a href="<?= e(profile_url($profile['username'], ['tab' => 'followers'])) ?>" class="tab <?= $tab === 'followers' ? 'active' : '' ?>">Подписчики</a>
        <a href="<?= e(profile_url($profile['username'], ['tab' => 'following'])) ?>" class="tab <?= $tab === 'following' ? 'active' : '' ?>">Подписки</a>
    </div>

    <?php if (in_array($tab, ['posts', 'drafts', 'bookmarks'], true)): ?>
        <div id="feedContainer">
        <?php if ($posts): ?>
            <?php foreach ($posts as $post): ?>
                <?php require __DIR__ . '/includes/post_card.php'; ?>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="card empty-state"><p class="muted">Здесь пока нет записей.</p></div>
        <?php endif; ?>
        </div>
        <?php if ($hasMore): ?>
            <div class="load-more-wrap">
                <button type="button" class="btn btn-outline btn-block js-load-more" id="loadMoreBtn"
                        data-mode="<?= $tab === 'bookmarks' ? 'bookmarks' : 'user' ?>"
                        data-user-id="<?= (int)$profile['id'] ?>"
                        data-before-id="<?= $lastPostId ?>"
                        data-offset="<?= $perPage ?>">Загрузить ещё</button>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="card">
            <?php if ($people): ?>
                <div class="user-list">
                    <?php foreach ($people as $u): ?>
                        <div class="user-row">
                            <a href="<?= e(profile_url($u['username'])) ?>" class="user-row-info">
                                <?= render_avatar($u, 'avatar-md') ?>
                                <div>
                                    <div class="user-row-name"><?= e($u['full_name']) ?><?= render_verified_badge($u) ?></div>
                                    <div class="muted small">@<?= e($u['username']) ?></div>
                                </div>
                            </a>
                            <a href="<?= e(profile_url($u['username'])) ?>" class="btn btn-sm btn-outline">Профиль</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="muted empty-state">Список пока пуст.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
