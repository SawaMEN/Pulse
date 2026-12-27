<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_group') {
    $me = require_login($pdo);
    if (!verify_csrf()) {
        flash_set('error', 'Ошибка безопасности (CSRF).');
        redirect('groups.php');
    }
    $name = trim((string)($_POST['name'] ?? ''));
    $slug = strtolower(trim((string)($_POST['slug'] ?? '')));
    $desc = trim((string)($_POST['description'] ?? ''));
    $type = ($_POST['type'] ?? 'group') === 'channel' ? 'channel' : 'group';

    if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 100) {
        flash_set('error', 'Название должно быть от 2 до 100 символов.');
        redirect('groups.php');
    }
    if (!preg_match('/^[a-z0-9_-]{3,48}$/', $slug)) {
        flash_set('error', 'Адрес (slug) должен содержать 3–48 латинских букв, цифр, _ или -.');
        redirect('groups.php');
    }

    $chk = $pdo->prepare('SELECT 1 FROM `groups` WHERE slug = ? LIMIT 1');
    $chk->execute([$slug]);
    if ($chk->fetchColumn()) {
        flash_set('error', 'Сообщество с таким адресом уже существует.');
        redirect('groups.php');
    }

    $colors = ['#6366f1', '#ec4899', '#10b981', '#f59e0b', '#3b82f6', '#8b5cf6'];
    $color = $colors[array_rand($colors)];
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO `groups` (slug, name, description, type, cover_color, owner_id) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$slug, $name, mb_substr($desc, 0, 400, 'UTF-8'), $type, $color, $me['id']]);
    $gid = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO group_members (group_id, user_id, role) VALUES (?, ?, 'owner')")->execute([$gid, $me['id']]);
    flash_set('success', 'Сообщество «' . $name . '» создано!');
    $pdo->commit();
    redirect(group_url($slug));
}

$q = trim((string)($_GET['q'] ?? ''));
$tab = ($me && ($_GET['tab'] ?? 'all') === 'mine') ? 'mine' : 'all';

if ($tab === 'mine') {
    $stmt = $pdo->prepare('
        SELECT g.*, COUNT(gm2.user_id) AS members_count, gm.role AS my_role
        FROM `groups` g
        JOIN group_members gm ON gm.group_id = g.id AND gm.user_id = ?
        LEFT JOIN group_members gm2 ON gm2.group_id = g.id
        GROUP BY g.id, gm.role
        ORDER BY g.id DESC
    ');
    $stmt->execute([$viewerId]);
} elseif ($q !== '') {
    $like = '%' . $q . '%';
    $stmt = $pdo->prepare('
        SELECT g.*, COUNT(gm2.user_id) AS members_count,
               MAX(CASE WHEN gm2.user_id = ? THEN gm2.role ELSE NULL END) AS my_role
        FROM `groups` g
        LEFT JOIN group_members gm2 ON gm2.group_id = g.id
        WHERE g.name LIKE ? OR g.description LIKE ? OR g.slug LIKE ?
        GROUP BY g.id
        ORDER BY members_count DESC, g.id DESC LIMIT 40
    ');
    $stmt->execute([$viewerId, $like, $like, $like]);
} else {
    $stmt = $pdo->prepare('
        SELECT g.*, COUNT(gm2.user_id) AS members_count,
               MAX(CASE WHEN gm2.user_id = ? THEN gm2.role ELSE NULL END) AS my_role
        FROM `groups` g
        LEFT JOIN group_members gm2 ON gm2.group_id = g.id
        GROUP BY g.id
        ORDER BY members_count DESC, g.id DESC LIMIT 40
    ');
    $stmt->execute([$viewerId]);
}
$groups = $stmt->fetchAll();

$pageTitle = t('groups.title');
$activeNav = 'groups';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-head-row" style="margin-bottom:12px;flex-wrap:wrap;gap:10px;">
        <h2 class="section-title" style="margin:0;">👥 <?= e(t('groups.title')) ?></h2>
        <?php if ($me): ?><button type="button" class="btn btn-primary btn-sm" id="openCreateGroupBtn"><?= e(t('groups.create')) ?></button><?php endif; ?>
    </div>
    <form method="get" class="search-inline">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Поиск сообществ и каналов...">
        <button type="submit" class="btn btn-outline">Искать</button>
    </form>
</div>

<div class="tabs">
    <a href="<?= e(base_url('groups.php?tab=all')) ?>" class="tab <?= $tab === 'all' ? 'active' : '' ?>">Все сообщества</a>
    <a href="<?= e(base_url('groups.php?tab=mine')) ?>" class="tab <?= $tab === 'mine' ? 'active' : '' ?>">Мои сообщества</a>
</div>

<?php if ($groups): ?>
    <div class="groups-grid">
        <?php foreach ($groups as $g): ?>
            <div class="card group-card">
                <div class="group-card-head">
                    <a href="<?= e(group_url($g['slug'])) ?>" class="user-row-info">
                        <?= render_avatar($g, 'avatar-md') ?>
                        <div>
                            <div class="user-row-name"><?= e($g['name']) ?></div>
                            <div class="muted small">
                                <?= $g['type'] === 'channel' ? '📢 Канал' : '👥 Группа' ?> · <?= (int)$g['members_count'] ?> уч.
                            </div>
                        </div>
                    </a>
                </div>
                <?php if (trim((string)$g['description']) !== ''): ?>
                    <p class="small muted" style="margin:10px 0;"><?= e(mb_strimwidth($g['description'], 0, 120, '…')) ?></p>
                <?php endif; ?>
                <div style="display:flex;gap:8px;margin-top:auto;">
                    <a href="<?= e(group_url($g['slug'])) ?>" class="btn btn-sm btn-outline" style="flex:1;">Открыть</a>
                    <?php if ($me && ($g['my_role'] ?? null) !== 'owner'): ?>
                        <button type="button"
                                class="btn btn-sm <?= $g['my_role'] ? 'btn-outline' : 'btn-primary' ?> js-group-join"
                                data-group-id="<?= (int)$g['id'] ?>">
                            <?= $g['my_role'] ? e(t('groups.leave')) : e(t('groups.join')) ?>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="card empty-state"><p class="muted">Сообществ пока нет — создайте первое!</p></div>
<?php endif; ?>

<div class="modal-backdrop" id="createGroupModal" hidden>
    <div class="modal-card">
        <div class="modal-header">
            <h3>Новое сообщество / канал</h3>
            <button type="button" class="icon-btn" id="closeCreateGroupBtn">✕</button>
        </div>
        <form method="post" class="form-stack">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="create_group">
            <div class="field">
                <label>Тип</label>
                <select name="type" class="select-sm" style="width:100%;padding:10px;">
                    <option value="group">👥 Группа (публиковать могут все участники)</option>
                    <option value="channel">📢 Канал (публикуют только владелец и редакторы)</option>
                </select>
            </div>
            <div class="field"><label>Название</label><input type="text" name="name" maxlength="100" required placeholder="Клуб разработчиков PHP"></div>
            <div class="field"><label>Короткий адрес (латиница)</label><input type="text" name="slug" pattern="[a-zA-Z0-9_-]{3,48}" required placeholder="php_club"></div>
            <div class="field"><label>Описание</label><textarea name="description" rows="3" maxlength="400" placeholder="О чём это сообщество..."></textarea></div>
            <button type="submit" class="btn btn-primary btn-block">Создать</button>
        </form>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
