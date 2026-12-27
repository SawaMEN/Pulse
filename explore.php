<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? $viewerId : 0;

$q = trim((string)($_GET['q'] ?? ''));
$tag = mb_strtolower(ltrim(trim((string)($_GET['tag'] ?? '')), '#'), 'UTF-8');
$users = [];
$groups = [];
$posts = [];
$perPage = 15;

if ($tag !== '') {
    $where = 'p.id IN (SELECT ph.post_id FROM post_hashtags ph JOIN hashtags h ON h.id = ph.hashtag_id WHERE h.tag = :htag)';
    $posts = fetch_posts($pdo, $viewerId, $where, [':htag' => $tag], $perPage + 1);
} elseif ($q !== '') {
    $like = '%' . $q . '%';
    if (mb_strlen($q, 'UTF-8') >= 3) {
        $ftQ = preg_replace('/[+\-<>()~*\"@]+/', ' ', $q);
        $ftBool = implode(' ', array_map(static fn($w) => $w . '*', array_filter(explode(' ', trim((string)$ftQ)))));
        $ftParam = $ftBool ?: $q;

        $uStmt = $pdo->prepare("
            SELECT id, username, full_name, avatar, cover_color, bio, is_verified
            FROM users
            WHERE is_banned = 0
              AND (MATCH(username, full_name, bio) AGAINST(? IN BOOLEAN MODE) OR username LIKE ? OR full_name LIKE ?)
            ORDER BY is_verified DESC, id DESC LIMIT 15
        ");
        $uStmt->execute([$ftParam, $like, $like]);
        $users = $uStmt->fetchAll();

        $gStmt = $pdo->prepare("
            SELECT g.*, COUNT(gm.user_id) AS members_count
            FROM `groups` g LEFT JOIN group_members gm ON gm.group_id = g.id
            WHERE MATCH(g.name, g.description) AGAINST(? IN BOOLEAN MODE) OR g.name LIKE ? OR g.slug LIKE ?
            GROUP BY g.id ORDER BY members_count DESC LIMIT 10
        ");
        $gStmt->execute([$ftParam, $like, $like]);
        $groups = $gStmt->fetchAll();

        $posts = fetch_posts(
            $pdo,
            $viewerId,
            '(MATCH(p.content) AGAINST(:ftq IN BOOLEAN MODE) OR p.content LIKE :qlike)',
            [':ftq' => $ftParam, ':qlike' => $like],
            $perPage + 1
        );
    } else {
        $uStmt = $pdo->prepare('SELECT id, username, full_name, avatar, cover_color, bio, is_verified FROM users WHERE is_banned = 0 AND (username LIKE ? OR full_name LIKE ?) ORDER BY is_verified DESC, id DESC LIMIT 15');
        $uStmt->execute([$like, $like]);
        $users = $uStmt->fetchAll();

        $gStmt = $pdo->prepare('SELECT g.*, COUNT(gm.user_id) AS members_count FROM `groups` g LEFT JOIN group_members gm ON gm.group_id = g.id WHERE g.name LIKE ? OR g.slug LIKE ? GROUP BY g.id ORDER BY members_count DESC LIMIT 10');
        $gStmt->execute([$like, $like]);
        $groups = $gStmt->fetchAll();

        $posts = fetch_posts($pdo, $viewerId, 'p.content LIKE :q', [':q' => $like], $perPage + 1);
    }
} else {
    $uStmt = $pdo->prepare('SELECT id, username, full_name, avatar, cover_color, bio, is_verified FROM users WHERE id != ? AND is_banned = 0 ORDER BY is_verified DESC, id DESC LIMIT 10');
    $uStmt->execute([$viewerId]);
    $users = $uStmt->fetchAll();

    $posts = fetch_posts($pdo, $viewerId, '1=1', [], $perPage + 1);
}

$hasMore = count($posts) > $perPage;
if ($hasMore) {
    $posts = array_slice($posts, 0, $perPage);
}
$lastPostId = $posts ? (int)end($posts)['id'] : 0;

$pageTitle = $tag !== '' ? ('#' . $tag) : t('nav.explore');
$activeNav = 'explore';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <form method="get" action="<?= e(base_url('explore.php')) ?>" class="search-inline">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(t('top.search')) ?>">
        <button type="submit" class="btn btn-primary"><?= e(t('explore.search_btn')) ?></button>
    </form>
    <?php if ($tag !== ''): ?>
        <div class="search-badge">
            #<?= e($tag) ?> · <a href="<?= e(base_url('explore.php')) ?>">✕</a>
        </div>
    <?php endif; ?>
</div>

<?php if ($groups): ?>
<div class="card">
    <h3 class="widget-title"><?= e(t('explore.groups')) ?></h3>
    <div class="user-list">
        <?php foreach ($groups as $g): ?>
            <div class="user-row">
                <a href="<?= e(group_url($g['slug'])) ?>" class="user-row-info">
                    <?= render_avatar($g, 'avatar-md') ?>
                    <div>
                        <div class="user-row-name"><?= e($g['name']) ?></div>
                        <div class="muted small"><?= $g['type'] === 'channel' ? '📢' : '👥' ?> /g/<?= e($g['slug']) ?> · <?= (int)$g['members_count'] ?></div>
                    </div>
                </a>
                <a href="<?= e(group_url($g['slug'])) ?>" class="btn btn-sm btn-outline"><?= e(t('explore.open')) ?></a>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($users): ?>
<div class="card">
    <h3 class="widget-title"><?= $q !== '' ? e(t('explore.people')) : e(t('explore.new_people')) ?></h3>
    <div class="user-list">
        <?php foreach ($users as $u): ?>
            <div class="user-row">
                <a href="<?= e(profile_url($u['username'])) ?>" class="user-row-info">
                    <?= render_avatar($u, 'avatar-md') ?>
                    <div>
                        <div class="user-row-name"><?= e($u['full_name']) ?><?= render_verified_badge($u) ?></div>
                        <div class="muted small">@<?= e($u['username']) ?></div>
                        <?php if (!empty($u['bio'])): ?>
                            <div class="small"><?= e(mb_strimwidth($u['bio'], 0, 80, '...')) ?></div>
                        <?php endif; ?>
                    </div>
                </a>
                <a href="<?= e(profile_url($u['username'])) ?>" class="btn btn-sm btn-outline"><?= e(t('explore.open')) ?></a>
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
    <div class="card empty-state"><p class="muted"><?= e(t('explore.empty')) ?></p></div>
<?php endif; ?>
</div>

<?php if ($hasMore): ?>
    <div class="load-more-wrap">
        <button type="button"
                class="btn btn-outline btn-block js-load-more"
                id="loadMoreBtn"
                data-mode="<?= $tag !== '' ? 'tag' : ($q !== '' ? 'search' : 'all') ?>"
                data-tag="<?= e($tag) ?>"
                data-q="<?= e($q) ?>"
                data-before-id="<?= $lastPostId ?>">
            <?= e(t('feed.load_more')) ?>
        </button>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
