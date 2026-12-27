<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = require_admin($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        flash_set('error', 'Ошибка безопасности (CSRF).');
        redirect('admin.php');
    }

    $action = $_POST['action'] ?? '';
    $returnTab = $_POST['tab'] ?? 'dashboard';

    if ($action === 'run_cleanup') {
        $res = run_system_cleanup($pdo);
        log_admin_action($pdo, (int)$me['id'], 'cleanup', 'system', null, json_encode($res));
        cache_forget('admin_stats');
        flash_set('success', sprintf('Очистка выполнена: историй — %d, токенов — %d, сеансов — %d.', $res['stories'], $res['resets'], $res['sessions']));
    } elseif ($action === 'toggle_verified') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0) {
            $pdo->prepare('UPDATE users SET is_verified = IF(is_verified = 1, 0, 1) WHERE id = ?')->execute([$uid]);
            log_admin_action($pdo, (int)$me['id'], 'toggle_verified', 'user', $uid);
            flash_set('success', 'Статус верификации обновлён.');
        }
    } elseif ($action === 'ban_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $reason = mb_substr(trim((string)($_POST['ban_reason'] ?? 'Нарушение правил сообщества')), 0, 255, 'UTF-8');
        if ($uid === (int)$me['id']) {
            flash_set('error', 'Нельзя заблокировать самого себя.');
        } elseif ($uid > 0) {
            $pdo->prepare('UPDATE users SET is_banned = 1, ban_reason = ? WHERE id = ?')->execute([$reason, $uid]);
            $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
            log_admin_action($pdo, (int)$me['id'], 'ban_user', 'user', $uid, $reason);
            flash_set('success', 'Пользователь заблокирован.');
        }
    } elseif ($action === 'unban_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare('UPDATE users SET is_banned = 0, ban_reason = NULL WHERE id = ?')->execute([$uid]);
        log_admin_action($pdo, (int)$me['id'], 'unban_user', 'user', $uid);
        flash_set('success', 'Пользователь разблокирован.');
    } elseif ($action === 'mute_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $hours = max(1, min(720, (int)($_POST['mute_hours'] ?? 24)));
        if ($uid > 0 && $uid !== (int)$me['id']) {
            $pdo->prepare('UPDATE users SET muted_until = DATE_ADD(NOW(), INTERVAL ? HOUR) WHERE id = ?')->execute([$hours, $uid]);
            log_admin_action($pdo, (int)$me['id'], 'mute_user', 'user', $uid, "{$hours}h");
            flash_set('success', "Пользователь переведён в режим «только чтение» на {$hours} ч.");
        }
    } elseif ($action === 'unmute_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare('UPDATE users SET muted_until = NULL WHERE id = ?')->execute([$uid]);
        log_admin_action($pdo, (int)$me['id'], 'unmute_user', 'user', $uid);
        flash_set('success', 'Мут снят.');
    } elseif ($action === 'toggle_shadowban') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0 && $uid !== (int)$me['id']) {
            $pdo->prepare('UPDATE users SET is_shadowbanned = IF(is_shadowbanned = 1, 0, 1) WHERE id = ?')->execute([$uid]);
            log_admin_action($pdo, (int)$me['id'], 'toggle_shadowban', 'user', $uid);
            flash_set('success', 'Статус теневого бана обновлён.');
        }
    } elseif ($action === 'add_banned_word') {
        $word = mb_strtolower(trim((string)($_POST['word'] ?? '')), 'UTF-8');
        if ($word !== '' && mb_strlen($word, 'UTF-8') <= 100) {
            $pdo->prepare('INSERT IGNORE INTO banned_words (word) VALUES (?)')->execute([$word]);
            cache_forget('banned_words_list');
            log_admin_action($pdo, (int)$me['id'], 'add_banned_word', 'filter', null, $word);
            flash_set('success', "Стоп-слово «{$word}» добавлено в автофильтр.");
        }
    } elseif ($action === 'delete_banned_word') {
        $wid = (int)($_POST['word_id'] ?? 0);
        $pdo->prepare('DELETE FROM banned_words WHERE id = ?')->execute([$wid]);
        cache_forget('banned_words_list');
        flash_set('success', 'Стоп-слово удалено.');
    } elseif ($action === 'approve_appeal') {
        $aid = (int)($_POST['appeal_id'] ?? 0);
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare("UPDATE ban_appeals SET status = 'approved' WHERE id = ?")->execute([$aid]);
        $pdo->prepare('UPDATE users SET is_banned = 0, ban_reason = NULL WHERE id = ?')->execute([$uid]);
        log_admin_action($pdo, (int)$me['id'], 'approve_appeal', 'user', $uid, "Appeal #{$aid}");
        flash_set('success', 'Апелляция одобрена, пользователь разблокирован.');
    } elseif ($action === 'reject_appeal') {
        $aid = (int)($_POST['appeal_id'] ?? 0);
        $pdo->prepare("UPDATE ban_appeals SET status = 'rejected' WHERE id = ?")->execute([$aid]);
        log_admin_action($pdo, (int)$me['id'], 'reject_appeal', 'appeal', $aid);
        flash_set('success', 'Апелляция отклонена.');
    } elseif ($action === 'toggle_role') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$me['id']) {
            flash_set('error', 'Нельзя снять права администратора с самого себя.');
        } elseif ($uid > 0) {
            $pdo->prepare("UPDATE users SET role = IF(role = 'admin', 'user', 'admin') WHERE id = ?")->execute([$uid]);
            log_admin_action($pdo, (int)$me['id'], 'toggle_role', 'user', $uid);
            flash_set('success', 'Роль пользователя обновлена.');
        }
    } elseif ($action === 'delete_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$me['id']) {
            flash_set('error', 'Нельзя удалить собственный аккаунт из админки.');
        } elseif ($uid > 0) {
            $uAv = $pdo->prepare('SELECT avatar, username FROM users WHERE id = ?');
            $uAv->execute([$uid]);
            $uRow = $uAv->fetch();
            delete_uploaded_file($uRow['avatar'] ?? null);

            $pIds = $pdo->prepare('SELECT id FROM posts WHERE user_id = ?');
            $pIds->execute([$uid]);
            foreach ($pIds->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                delete_post_completely($pdo, (int)$pid);
            }
            $sImgs = $pdo->prepare('SELECT image_path FROM stories WHERE user_id = ? AND image_path IS NOT NULL');
            $sImgs->execute([$uid]);
            foreach ($sImgs->fetchAll(PDO::FETCH_COLUMN) as $img) {
                delete_uploaded_file($img);
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            log_admin_action($pdo, (int)$me['id'], 'delete_user', 'user', $uid, '@' . ($uRow['username'] ?? $uid));
            cache_forget('admin_stats');
            flash_set('success', 'Пользователь и все его материалы удалены.');
        }
    } elseif ($action === 'delete_post') {
        $pid = (int)($_POST['post_id'] ?? 0);
        delete_post_completely($pdo, $pid);
        log_admin_action($pdo, (int)$me['id'], 'delete_post', 'post', $pid);
        cache_forget('admin_stats');
        flash_set('success', 'Пост удалён.');
    } elseif ($action === 'delete_story') {
        $sid = (int)($_POST['story_id'] ?? 0);
        $st = $pdo->prepare('SELECT image_path FROM stories WHERE id = ?');
        $st->execute([$sid]);
        delete_uploaded_file($st->fetchColumn() ?: null);
        $pdo->prepare('DELETE FROM stories WHERE id = ?')->execute([$sid]);
        log_admin_action($pdo, (int)$me['id'], 'delete_story', 'story', $sid);
        flash_set('success', 'История удалена.');
    } elseif ($action === 'delete_group') {
        $gid = (int)($_POST['group_id'] ?? 0);
        $pdo->prepare('DELETE FROM `groups` WHERE id = ?')->execute([$gid]);
        log_admin_action($pdo, (int)$me['id'], 'delete_group', 'group', $gid);
        cache_forget('admin_stats');
        flash_set('success', 'Сообщество удалено.');
    } elseif ($action === 'resolve_report_delete') {
        $rid = (int)($_POST['report_id'] ?? 0);
        $pid = (int)($_POST['post_id'] ?? 0);
        delete_post_completely($pdo, $pid);
        $pdo->prepare("UPDATE reports SET status = 'resolved' WHERE id = ?")->execute([$rid]);
        log_admin_action($pdo, (int)$me['id'], 'resolve_report', 'post', $pid, 'Report #' . $rid);
        cache_forget('admin_stats');
        flash_set('success', 'Пост удалён, жалоба закрыта.');
    } elseif ($action === 'dismiss_report') {
        $rid = (int)($_POST['report_id'] ?? 0);
        $pdo->prepare("UPDATE reports SET status = 'dismissed' WHERE id = ?")->execute([$rid]);
        log_admin_action($pdo, (int)$me['id'], 'dismiss_report', 'report', $rid);
        flash_set('success', 'Жалоба отклонена.');
    }

    redirect('admin.php?tab=' . urlencode($returnTab));
}

$tab = $_GET['tab'] ?? 'dashboard';
if (!in_array($tab, ['dashboard', 'users', 'posts', 'stories', 'groups', 'reports', 'appeals', 'filter', 'audit'], true)) {
    $tab = 'dashboard';
}

$stats = cache_remember('admin_stats', 20, static function () use ($pdo): array {
    return array_map('intval', $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM users) AS users,
            (SELECT COUNT(*) FROM users WHERE last_seen >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS active_24h,
            (SELECT COUNT(*) FROM posts) AS posts,
            (SELECT COUNT(*) FROM comments) AS comments,
            (SELECT COUNT(*) FROM `groups`) AS groups_cnt,
            (SELECT COUNT(*) FROM stories WHERE expires_at > NOW()) AS stories,
            (SELECT COUNT(*) FROM reports WHERE status = 'open') AS open_reports, (SELECT COUNT(*) FROM ban_appeals WHERE status = 'open') AS open_appeals
    ")->fetch() ?: []);
});

$searchQ = trim((string)($_GET['q'] ?? ''));

$pageTitle = 'Админ-панель';
$activeNav = 'admin';
$hideRightSidebar = true;
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-head-row" style="margin-bottom:0;flex-wrap:wrap;gap:10px;">
        <h2 class="section-title" style="margin:0;">🛡️ Панель администратора</h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <input type="hidden" name="action" value="run_cleanup">
            <button type="submit" class="btn btn-sm btn-outline">🧹 Очистить кэш / истории / токены</button>
        </form>
    </div>
</div>

<div class="tabs admin-tabs">
    <a href="<?= e(base_url('admin.php?tab=dashboard')) ?>" class="tab <?= $tab === 'dashboard' ? 'active' : '' ?>">Сводка</a>
    <a href="<?= e(base_url('admin.php?tab=users')) ?>" class="tab <?= $tab === 'users' ? 'active' : '' ?>">Люди (<?= $stats['users'] ?>)</a>
    <a href="<?= e(base_url('admin.php?tab=posts')) ?>" class="tab <?= $tab === 'posts' ? 'active' : '' ?>">Посты (<?= $stats['posts'] ?>)</a>
    <a href="<?= e(base_url('admin.php?tab=groups')) ?>" class="tab <?= $tab === 'groups' ? 'active' : '' ?>">Сообщества (<?= $stats['groups_cnt'] ?>)</a>
    <a href="<?= e(base_url('admin.php?tab=stories')) ?>" class="tab <?= $tab === 'stories' ? 'active' : '' ?>">Истории (<?= $stats['stories'] ?>)</a>
    <a href="<?= e(base_url('admin.php?tab=reports')) ?>" class="tab <?= $tab === 'reports' ? 'active' : '' ?>">Жалобы<?= $stats['open_reports'] > 0 ? ' (' . $stats['open_reports'] . ')' : '' ?></a>
    <a href="<?= e(base_url('admin.php?tab=appeals')) ?>" class="tab <?= $tab === 'appeals' ? 'active' : '' ?>">⚖️ Апелляции<?= ($stats['open_appeals'] ?? 0) > 0 ? ' (' . $stats['open_appeals'] . ')' : '' ?></a>
    <a href="<?= e(base_url('admin.php?tab=filter')) ?>" class="tab <?= $tab === 'filter' ? 'active' : '' ?>">🚫 Стоп-слова</a>
    <a href="<?= e(base_url('admin.php?tab=audit')) ?>" class="tab <?= $tab === 'audit' ? 'active' : '' ?>">📜 Аудит-лог</a>
</div>

<?php if ($tab === 'dashboard'): ?>
    <div class="stats-grid">
        <div class="card stat-box"><div class="stat-val"><?= $stats['users'] ?></div><div class="muted small">Пользователей</div></div>
        <div class="card stat-box"><div class="stat-val"><?= $stats['active_24h'] ?></div><div class="muted small">Активны за 24 ч</div></div>
        <div class="card stat-box"><div class="stat-val"><?= $stats['posts'] ?></div><div class="muted small">Публикаций</div></div>
        <div class="card stat-box"><div class="stat-val"><?= $stats['groups_cnt'] ?></div><div class="muted small">Сообществ</div></div>
        <div class="card stat-box"><div class="stat-val"><?= $stats['stories'] ?></div><div class="muted small">Историй</div></div>
        <div class="card stat-box"><div class="stat-val" style="color:var(--danger);"><?= $stats['open_reports'] ?></div><div class="muted small">Жалоб</div></div>
    </div>

    <div class="card">
        <h3 class="widget-title">Последние регистрации</h3>
        <?php $recentUsers = $pdo->query('SELECT id, username, full_name, email, role, is_verified, is_banned, created_at FROM users ORDER BY id DESC LIMIT 8')->fetchAll(); ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>Пользователь</th><th>Email</th><th>Роль</th><th>Статус</th><th>Дата</th></tr></thead>
                <tbody>
                    <?php foreach ($recentUsers as $ru): ?>
                        <tr>
                            <td><a href="<?= e(profile_url($ru['username'])) ?>"><strong><?= e($ru['full_name']) ?></strong><?= render_verified_badge($ru) ?></a> <span class="muted small">@<?= e($ru['username']) ?></span></td>
                            <td><?= e($ru['email']) ?></td>
                            <td><?= $ru['role'] === 'admin' ? '<span class="role-badge">админ</span>' : 'user' ?></td>
                            <td><?= !empty($ru['is_banned']) ? '<span class="status-banned">Бан</span>' : '<span class="status-ok">Активен</span>' ?></td>
                            <td class="muted small"><?= date('d.m.Y H:i', strtotime($ru['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'users'): ?>
    <?php
    if ($searchQ !== '') {
        $like = '%' . $searchQ . '%';
        $st = $pdo->prepare('SELECT * FROM users WHERE username LIKE ? OR full_name LIKE ? OR email LIKE ? ORDER BY id DESC LIMIT 100');
        $st->execute([$like, $like, $like]);
        $users = $st->fetchAll();
    } else {
        $users = $pdo->query('SELECT * FROM users ORDER BY id DESC LIMIT 100')->fetchAll();
    }
    ?>
    <div class="card">
        <form method="get" class="search-inline" style="margin-bottom:14px;">
            <input type="hidden" name="tab" value="users">
            <input type="search" name="q" value="<?= e($searchQ) ?>" placeholder="Поиск по имени, @нику или email...">
            <button type="submit" class="btn btn-primary btn-sm">Найти</button>
        </form>
        <div class="table-wrap">
            <table class="admin-table">
                <thead><tr><th>ID</th><th>Пользователь</th><th>Роль / Статус</th><th>Действия</th></tr></thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td>#<?= (int)$u['id'] ?></td>
                            <td>
                                <a href="<?= e(profile_url($u['username'])) ?>"><strong><?= e($u['full_name']) ?></strong><?= render_verified_badge($u) ?></a>
                                <div class="muted small">@<?= e($u['username']) ?> · <?= e($u['email']) ?></div>
                            </td>
                            <td>
                                <?= $u['role'] === 'admin' ? '<span class="role-badge">админ</span> ' : '' ?>
                                <?= !empty($u['totp_enabled']) ? '<span class="role-badge">2FA</span> ' : '' ?><?= !empty($u['is_shadowbanned']) ? '<span class="status-banned">Теневой</span> ' : '' ?><?= is_user_muted($u) ? '<span class="status-banned">Мут до ' . date('d.m H:i', strtotime((string)$u['muted_until'])) . '</span> ' : '' ?>
                                <?php if (!empty($u['is_banned'])): ?>
                                    <span class="status-banned">Бан</span>
                                    <?php if (!empty($u['ban_reason'])): ?><div class="muted small"><?= e($u['ban_reason']) ?></div><?php endif; ?>
                                <?php else: ?>
                                    <span class="status-ok">Активен</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="admin-actions">
                                    <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="toggle_verified"><button type="submit" class="btn btn-sm btn-outline"><?= !empty($u['is_verified']) ? 'Снять ✓' : 'Выдать ✓' ?></button></form>
                                    <?php if ((int)$u['id'] !== (int)$me['id']): ?>
                                        <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="toggle_role"><button type="submit" class="btn btn-sm btn-outline"><?= $u['role'] === 'admin' ? 'Снять админа' : 'Админ' ?></button></form>
                                        <?php if (empty($u['is_banned'])): ?>
                                            <form method="post" class="js-prompt-form" data-prompt-title="Блокировка @<?= e($u['username']) ?>" data-prompt-msg="Укажите причину блокировки:" data-prompt-default="Нарушение правил сообщества" data-prompt-field="ban_reason"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="ban_user"><input type="hidden" name="ban_reason" value=""><button type="submit" class="btn btn-sm btn-outline">Забанить</button></form>
                                            <?php if (is_user_muted($u)): ?>
                                                <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="unmute_user"><button type="submit" class="btn btn-sm btn-outline">Снять мут</button></form>
                                            <?php else: ?>
                                                <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="mute_user"><input type="hidden" name="mute_hours" value="24"><button type="submit" class="btn btn-sm btn-outline">Мут 24ч</button></form>
                                            <?php endif; ?>
                                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="toggle_shadowban"><button type="submit" class="btn btn-sm btn-ghost"><?= !empty($u['is_shadowbanned']) ? 'Убрать тень' : 'Тень' ?></button></form>
                                        <?php else: ?>
                                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="unban_user"><button type="submit" class="btn btn-sm btn-primary">Разбанить</button></form>
                                        <?php endif; ?>
                                        <form method="post" class="js-confirm-form" data-confirm-title="Удаление пользователя" data-confirm-msg="Удалить @<?= e($u['username']) ?> и все его материалы безвозвратно?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="users"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="delete_user"><button type="submit" class="btn btn-sm btn-danger">Удалить</button></form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'posts'): ?>
    <?php
    $allPosts = $pdo->query("
        SELECT p.id, p.content, p.created_at, u.username, MIN(pm.file_path) AS first_media, COUNT(pm.id) AS media_count
        FROM posts p JOIN users u ON u.id = p.user_id LEFT JOIN post_media pm ON pm.post_id = p.id
        GROUP BY p.id, p.content, p.created_at, u.username ORDER BY p.id DESC LIMIT 80
    ")->fetchAll();
    ?>
    <div class="card"><div class="table-wrap"><table class="admin-table">
        <thead><tr><th>ID</th><th>Автор</th><th>Содержимое</th><th>Дата</th><th>Действие</th></tr></thead>
        <tbody>
        <?php foreach ($allPosts as $p): ?>
            <tr>
                <td><a href="<?= e(post_url((int)$p['id'])) ?>">#<?= (int)$p['id'] ?></a></td>
                <td>@<?= e($p['username']) ?></td>
                <td><?= e(mb_strimwidth($p['content'], 0, 120, '…')) ?><?php if (!empty($p['first_media'])): ?><div><a href="<?= e(media_url($p['first_media'])) ?>" target="_blank" class="small">🖼️ Фото (<?= (int)$p['media_count'] ?>)</a></div><?php endif; ?></td>
                <td class="muted small"><?= date('d.m.Y H:i', strtotime($p['created_at'])) ?></td>
                <td><form method="post" class="js-confirm-form" data-confirm-title="Удалить пост" data-confirm-msg="Удалить публикацию #<?= (int)$p['id'] ?>?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="posts"><input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="action" value="delete_post"><button type="submit" class="btn btn-sm btn-danger">Удалить</button></form></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>

<?php elseif ($tab === 'groups'): ?>
    <?php
    $allGroups = $pdo->query("
        SELECT g.*, u.username AS owner_username, COUNT(gm.user_id) AS members_count
        FROM `groups` g JOIN users u ON u.id = g.owner_id LEFT JOIN group_members gm ON gm.group_id = g.id
        GROUP BY g.id, u.username ORDER BY g.id DESC LIMIT 80
    ")->fetchAll();
    ?>
    <div class="card">
        <?php if ($allGroups): ?>
        <div class="table-wrap"><table class="admin-table">
            <thead><tr><th>Сообщество</th><th>Тип</th><th>Владелец</th><th>Участников</th><th>Действие</th></tr></thead>
            <tbody>
            <?php foreach ($allGroups as $g): ?>
                <tr>
                    <td><a href="<?= e(group_url($g['slug'])) ?>"><strong><?= e($g['name']) ?></strong></a> <span class="muted small">/g/<?= e($g['slug']) ?></span></td>
                    <td><?= $g['type'] === 'channel' ? 'Канал' : 'Группа' ?></td>
                    <td>@<?= e($g['owner_username']) ?></td>
                    <td><?= (int)$g['members_count'] ?></td>
                    <td><form method="post" class="js-confirm-form" data-confirm-title="Удалить сообщество" data-confirm-msg="Удалить «<?= e($g['name']) ?>»?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="groups"><input type="hidden" name="group_id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="action" value="delete_group"><button type="submit" class="btn btn-sm btn-danger">Удалить</button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><p class="muted empty-state">Сообществ пока нет.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'stories'): ?>
    <?php
    $allStories = $pdo->query("
        SELECT s.id, s.caption, s.image_path, s.expires_at, u.username, COUNT(sv.user_id) AS views_count
        FROM stories s JOIN users u ON u.id = s.user_id LEFT JOIN story_views sv ON sv.story_id = s.id
        WHERE s.expires_at > NOW() GROUP BY s.id, s.caption, s.image_path, s.expires_at, u.username ORDER BY s.id DESC LIMIT 60
    ")->fetchAll();
    ?>
    <div class="card">
        <?php if ($allStories): ?>
        <div class="table-wrap"><table class="admin-table">
            <thead><tr><th>ID</th><th>Автор</th><th>Контент</th><th>Просмотры</th><th>Истекает</th><th>Действие</th></tr></thead>
            <tbody>
            <?php foreach ($allStories as $s): ?>
                <tr>
                    <td>#<?= (int)$s['id'] ?></td><td>@<?= e($s['username']) ?></td>
                    <td><?= e(mb_strimwidth($s['caption'], 0, 100, '…')) ?></td>
                    <td><?= (int)$s['views_count'] ?></td>
                    <td class="muted small"><?= date('d.m H:i', strtotime($s['expires_at'])) ?></td>
                    <td><form method="post" class="js-confirm-form" data-confirm-title="Удалить историю" data-confirm-msg="Удалить историю #<?= (int)$s['id'] ?>?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="stories"><input type="hidden" name="story_id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="action" value="delete_story"><button type="submit" class="btn btn-sm btn-danger">Удалить</button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><p class="muted empty-state">Сейчас нет активных историй.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'reports'): ?>
    <?php
    $reports = $pdo->query("
        SELECT r.*, rep.username AS reporter_username, p.content AS post_content, au.username AS author_username
        FROM reports r JOIN users rep ON rep.id = r.reporter_id JOIN posts p ON p.id = r.post_id JOIN users au ON au.id = p.user_id
        ORDER BY (r.status = 'open') DESC, r.id DESC LIMIT 80
    ")->fetchAll();
    ?>
    <div class="card">
        <?php if ($reports): ?>
        <div class="table-wrap"><table class="admin-table">
            <thead><tr><th>Статус</th><th>Жалоба</th><th>Пост</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach ($reports as $r): ?>
                <tr>
                    <td><?= $r['status'] === 'open' ? '<span class="status-banned">Открыта</span>' : ($r['status'] === 'resolved' ? '<span class="status-ok">Решена</span>' : '<span class="muted small">Отклонена</span>') ?></td>
                    <td><strong><?= e($r['reason']) ?></strong><div class="muted small">От @<?= e($r['reporter_username']) ?> · <?= e(time_ago($r['created_at'])) ?></div></td>
                    <td><a href="<?= e(post_url((int)$r['post_id'])) ?>">Пост #<?= (int)$r['post_id'] ?></a> от @<?= e($r['author_username']) ?><div class="muted small"><?= e(mb_strimwidth($r['post_content'], 0, 100, '…')) ?></div></td>
                    <td>
                        <?php if ($r['status'] === 'open'): ?>
                        <div class="admin-actions">
                            <form method="post" class="js-confirm-form" data-confirm-title="Удалить пост" data-confirm-msg="Удалить пост #<?= (int)$r['post_id'] ?>?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="reports"><input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="post_id" value="<?= (int)$r['post_id'] ?>"><input type="hidden" name="action" value="resolve_report_delete"><button type="submit" class="btn btn-sm btn-danger">Удалить пост</button></form>
                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="reports"><input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="dismiss_report"><button type="submit" class="btn btn-sm btn-outline">Отклонить</button></form>
                        </div>
                        <?php else: ?><span class="muted small">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><p class="muted empty-state">Жалоб пока нет.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'appeals'): ?>
    <?php
    $appeals = $pdo->query("
        SELECT a.*, u.username, u.full_name, u.ban_reason
        FROM ban_appeals a JOIN users u ON u.id = a.user_id
        ORDER BY (a.status = 'open') DESC, a.id DESC LIMIT 60
    ")->fetchAll();
    ?>
    <div class="card">
        <h3 class="widget-title">⚖️ Обжалования блокировок</h3>
        <?php if ($appeals): ?>
        <div class="table-wrap"><table class="admin-table">
            <thead><tr><th>Статус</th><th>Пользователь</th><th>Обращение</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach ($appeals as $ap): ?>
                <tr>
                    <td><?= $ap['status'] === 'open' ? '<span class="status-banned">Открыта</span>' : ($ap['status'] === 'approved' ? '<span class="status-ok">Одобрена</span>' : '<span class="muted small">Отклонена</span>') ?></td>
                    <td><strong>@<?= e($ap['username']) ?></strong><div class="muted small">Бан: <?= e($ap['ban_reason'] ?: '—') ?></div></td>
                    <td><?= nl2br(e($ap['message'])) ?><div class="muted small"><?= date('d.m.Y H:i', strtotime($ap['created_at'])) ?></div></td>
                    <td>
                        <?php if ($ap['status'] === 'open'): ?>
                        <div class="admin-actions">
                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="appeals"><input type="hidden" name="appeal_id" value="<?= (int)$ap['id'] ?>"><input type="hidden" name="user_id" value="<?= (int)$ap['user_id'] ?>"><input type="hidden" name="action" value="approve_appeal"><button type="submit" class="btn btn-sm btn-primary">Разбанить</button></form>
                            <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="tab" value="appeals"><input type="hidden" name="appeal_id" value="<?= (int)$ap['id'] ?>"><input type="hidden" name="action" value="reject_appeal"><button type="submit" class="btn btn-sm btn-outline">Отклонить</button></form>
                        </div>
                        <?php else: ?><span class="muted small">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><p class="muted empty-state">Обращений пока нет.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'filter'): ?>
    <?php $words = $pdo->query('SELECT * FROM banned_words ORDER BY id DESC')->fetchAll(); ?>
    <div class="card">
        <h3 class="widget-title">🚫 Автофильтр стоп-слов и спам-доменов</h3>
        <p class="muted small">Посты, комментарии и сообщения, содержащие указанные слова или ссылки, будут автоматически отклоняться.</p>
        <form method="post" class="search-inline" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="tab" value="filter">
            <input type="hidden" name="action" value="add_banned_word">
            <input type="text" name="word" maxlength="100" placeholder="Введите стоп-слово или спам-домен..." required>
            <button type="submit" class="btn btn-primary btn-sm">Добавить</button>
        </form>
        <?php if ($words): ?>
            <div class="tag-cloud">
                <?php foreach ($words as $w): ?>
                    <form method="post" style="display:inline-flex;align-items:center;gap:4px;" class="tag-pill">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="tab" value="filter">
                        <input type="hidden" name="action" value="delete_banned_word">
                        <input type="hidden" name="word_id" value="<?= (int)$w['id'] ?>">
                        <span><?= e($w['word']) ?></span>
                        <button type="submit" style="border:none;background:transparent;color:inherit;cursor:pointer;font-weight:700;">×</button>
                    </form>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted small">Список стоп-слов пуст.</p>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'audit'): ?>
    <?php
    $logs = $pdo->query("
        SELECT l.*, u.username AS admin_username
        FROM admin_logs l JOIN users u ON u.id = l.admin_id
        ORDER BY l.id DESC LIMIT 120
    ")->fetchAll();
    ?>
    <div class="card">
        <h3 class="widget-title">📜 Журнал действий модераторов (последние 120)</h3>
        <?php if ($logs): ?>
        <div class="table-wrap"><table class="admin-table">
            <thead><tr><th>Время</th><th>Администратор</th><th>Действие</th><th>Объект</th><th>Детали / IP</th></tr></thead>
            <tbody>
            <?php foreach ($logs as $lg): ?>
                <tr>
                    <td class="muted small"><?= date('d.m.Y H:i:s', strtotime($lg['created_at'])) ?></td>
                    <td><strong>@<?= e($lg['admin_username']) ?></strong></td>
                    <td><code><?= e($lg['action']) ?></code></td>
                    <td class="small"><?= e($lg['target_type']) ?><?= !empty($lg['target_id']) ? ' #' . (int)$lg['target_id'] : '' ?></td>
                    <td class="muted small"><?= e($lg['details']) ?> <span style="opacity:.7;">(<?= e($lg['ip_address']) ?>)</span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php else: ?><p class="muted empty-state">Записей в журнале аудита пока нет.</p><?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
