<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = require_login($pdo);

$convStmt = $pdo->prepare("
    SELECT
        u.id, u.username, u.full_name, u.avatar, u.cover_color, u.is_verified, u.last_seen,
        MAX(m.created_at) AS last_msg_time,
        SUM(CASE WHEN m.receiver_id = :me1 AND m.is_read = 0 AND m.is_deleted = 0 THEN 1 ELSE 0 END) AS unread_cnt
    FROM messages m
    JOIN users u ON u.id = IF(m.sender_id = :me2, m.receiver_id, m.sender_id)
    WHERE (m.sender_id = :me3 OR m.receiver_id = :me4) AND u.is_banned = 0
    GROUP BY u.id, u.username, u.full_name, u.avatar, u.cover_color, u.is_verified, u.last_seen
    ORDER BY last_msg_time DESC
");
$convStmt->execute([':me1' => $me['id'], ':me2' => $me['id'], ':me3' => $me['id'], ':me4' => $me['id']]);
$conversations = $convStmt->fetchAll();

// Групповые беседы со счётчиком непрочитанных (last_read_msg_id)
$gcStmt = $pdo->prepare("
    SELECT gc.id, gc.title, gc.owner_id, m.last_read_msg_id,
           (SELECT COUNT(*) FROM group_chat_members m2 WHERE m2.chat_id = gc.id) AS members_count,
           (SELECT COUNT(*) FROM group_chat_messages gcm WHERE gcm.chat_id = gc.id AND gcm.id > m.last_read_msg_id AND gcm.sender_id != ?) AS unread_cnt,
           (SELECT MAX(created_at) FROM group_chat_messages gcm2 WHERE gcm2.chat_id = gc.id) AS last_time
    FROM group_chats gc
    JOIN group_chat_members m ON m.chat_id = gc.id AND m.user_id = ?
    ORDER BY COALESCE(last_time, gc.created_at) DESC
");
$gcStmt->execute([$me['id'], $me['id']]);
$groupChats = $gcStmt->fetchAll();

$activeGroupChat = null;
$activeUser = null;
$chatSearch = trim((string)($_GET['mq'] ?? ''));
$isBlockedChat = false;
$chatMessages = [];
$msgReactionsMap = [];

$gcId = (int)($_GET['gc'] ?? 0);
if ($gcId > 0) {
    $gCheck = $pdo->prepare('SELECT gc.* FROM group_chats gc JOIN group_chat_members m ON m.chat_id = gc.id WHERE gc.id = ? AND m.user_id = ? LIMIT 1');
    $gCheck->execute([$gcId, $me['id']]);
    $activeGroupChat = $gCheck->fetch() ?: null;

    if ($activeGroupChat) {
        $gmSql = 'SELECT gm.*, u.username, u.full_name FROM group_chat_messages gm JOIN users u ON u.id = gm.sender_id WHERE gm.chat_id = ?';
        $gmParams = [$activeGroupChat['id']];
        if ($chatSearch !== '') {
            $gmSql .= ' AND (gm.content LIKE ? OR gm.attachment_name LIKE ?)';
            $like = '%' . $chatSearch . '%';
            $gmParams[] = $like;
            $gmParams[] = $like;
        }
        $gmSql .= ' ORDER BY gm.id ASC LIMIT 200';
        $gmSt = $pdo->prepare($gmSql);
        $gmSt->execute($gmParams);
        $chatMessages = $gmSt->fetchAll();

        if ($chatMessages) {
            $maxId = (int)end($chatMessages)['id'];
            $pdo->prepare('UPDATE group_chat_members SET last_read_msg_id = GREATEST(last_read_msg_id, ?) WHERE chat_id = ? AND user_id = ?')
                ->execute([$maxId, $activeGroupChat['id'], $me['id']]);
        }
    }
} else {
    $targetUsername = trim((string)($_GET['u'] ?? ''));
    if ($targetUsername !== '') {
        $uStmt = $pdo->prepare('SELECT id, username, full_name, avatar, cover_color, is_verified, last_seen FROM users WHERE username = ? AND id != ? AND is_banned = 0 LIMIT 1');
        $uStmt->execute([$targetUsername, $me['id']]);
        $activeUser = $uStmt->fetch() ?: null;
    } elseif (!empty($conversations)) {
        $activeUser = $conversations[0];
    }

    if ($activeUser) {
        $isBlockedChat = is_blocked_between($pdo, (int)$me['id'], (int)$activeUser['id']);
        $pdo->prepare('UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0')
            ->execute([$activeUser['id'], $me['id']]);

        $mSql = '
            SELECT m.id, m.sender_id, m.receiver_id, m.reply_to_id, m.content, m.attachment_path, m.attachment_name,
                   m.attachment_type, m.is_read, m.is_deleted, m.created_at, m.updated_at,
                   rm.content AS reply_content, ru.full_name AS reply_author
            FROM messages m
            LEFT JOIN messages rm ON rm.id = m.reply_to_id
            LEFT JOIN users ru ON ru.id = rm.sender_id
            WHERE ((m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?))
        ';
        $mParams = [$me['id'], $activeUser['id'], $activeUser['id'], $me['id']];
        if ($chatSearch !== '') {
            $mSql .= ' AND m.is_deleted = 0 AND (m.content LIKE ? OR m.attachment_name LIKE ?)';
            $like = '%' . $chatSearch . '%';
            $mParams[] = $like;
            $mParams[] = $like;
        }
        $mSql .= ' ORDER BY m.id ASC LIMIT 200';
        $mStmt = $pdo->prepare($mSql);
        $mStmt->execute($mParams);
        $chatMessages = $mStmt->fetchAll();

        if ($chatMessages) {
            $mIds = implode(',', array_map(static fn($x) => (int)$x['id'], $chatMessages));
            foreach ($pdo->query("SELECT message_id, emoji, COUNT(*) AS cnt FROM message_reactions WHERE message_id IN ({$mIds}) GROUP BY message_id, emoji") as $mr) {
                $msgReactionsMap[(int)$mr['message_id']][$mr['emoji']] = (int)$mr['cnt'];
            }
        }
    }
}

$allContacts = $pdo->prepare('SELECT id, username, full_name FROM users WHERE id != ? AND is_banned = 0 ORDER BY full_name ASC LIMIT 50');
$allContacts->execute([$me['id']]);
$contactOptions = $allContacts->fetchAll();

$pageTitle = t('nav.messages');
$activeNav = 'messages';
$hideRightSidebar = true;
require __DIR__ . '/includes/header.php';
?>

<div class="card chat-shell">
    <div class="chat-sidebar">
        <div class="chat-sidebar-head" style="display:flex;justify-content:space-between;align-items:center;">
            <span><?= e(t('chat.direct')) ?> / <?= e(t('chat.groups')) ?></span>
            <button type="button" class="btn btn-sm btn-outline" id="openNewGroupChatBtn"><?= e(t('chat.new_group')) ?></button>
        </div>

        <?php if ($groupChats): ?>
            <div class="chat-section-label">👥 <?= e(t('chat.groups')) ?></div>
            <?php foreach ($groupChats as $gc): ?>
                <a href="<?= e(base_url('messages.php?gc=' . (int)$gc['id'])) ?>"
                   class="chat-contact <?= ($activeGroupChat && (int)$activeGroupChat['id'] === (int)$gc['id']) ? 'active' : '' ?>">
                    <div class="avatar avatar-md avatar-fallback" style="background:#8b5cf6;">👥</div>
                    <div class="chat-contact-meta">
                        <div class="chat-contact-name"><?= e($gc['title']) ?></div>
                        <div class="muted small"><?= (int)$gc['members_count'] ?> уч.</div>
                    </div>
                    <?php if ((int)$gc['unread_cnt'] > 0 && (!$activeGroupChat || (int)$activeGroupChat['id'] !== (int)$gc['id'])): ?>
                        <span class="badge"><?= (int)$gc['unread_cnt'] ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

        <div class="chat-section-label">✉️ <?= e(t('chat.direct')) ?></div>
        <?php if ($conversations): ?>
            <?php foreach ($conversations as $c): ?>
                <a href="<?= e(base_url('messages.php?u=' . urlencode($c['username']))) ?>"
                   class="chat-contact <?= ($activeUser && (int)$activeUser['id'] === (int)$c['id']) ? 'active' : '' ?>">
                    <?= render_avatar($c, 'avatar-md') ?>
                    <div class="chat-contact-meta">
                        <div class="chat-contact-name"><?= e($c['full_name']) ?><?= render_verified_badge($c) ?></div>
                        <div class="muted small">@<?= e($c['username']) ?></div>
                    </div>
                    <?php if ((int)$c['unread_cnt'] > 0): ?>
                        <span class="badge"><?= (int)$c['unread_cnt'] ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="muted small" style="padding:14px;">Нет личных диалогов. Откройте профиль пользователя и нажмите «Написать».</div>
        <?php endif; ?>
    </div>

    <div class="chat-main">
        <?php if ($activeGroupChat || $activeUser): ?>
            <div class="chat-header">
                <?php if ($activeGroupChat): ?>
                    <div class="post-author">
                        <div class="avatar avatar-sm avatar-fallback" style="background:#8b5cf6;">👥</div>
                        <div>
                            <div class="author-name"><?= e($activeGroupChat['title']) ?></div>
                            <div class="muted small">Групповая беседа</div>
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <form method="get" class="chat-search-form">
                            <input type="hidden" name="gc" value="<?= (int)$activeGroupChat['id'] ?>">
                            <input type="search" name="mq" value="<?= e($chatSearch) ?>" placeholder="Поиск...">
                        </form>
                        <button type="button" class="btn btn-sm btn-ghost js-leave-group-chat" data-chat-id="<?= (int)$activeGroupChat['id'] ?>">Выйти</button>
                    </div>
                <?php else: ?>
                    <a href="<?= e(profile_url($activeUser['username'])) ?>" class="post-author">
                        <?= render_avatar($activeUser, 'avatar-sm') ?>
                        <div>
                            <div class="author-name"><?= e($activeUser['full_name']) ?><?= render_verified_badge($activeUser) ?></div>
                            <div class="muted small" id="chatPartnerStatus">
                                <span id="typingIndicator" class="typing-text" hidden><?= e(t('chat.typing')) ?></span>
                                <span id="onlineStatusText"><?= is_online($activeUser['last_seen']) ? 'в сети' : '@' . e($activeUser['username']) ?></span>
                            </div>
                        </div>
                    </a>
                    <div style="display:flex;gap:6px;align-items:center;">
                        <?php if (!$isBlockedChat): ?>
                            <button type="button" class="icon-btn js-start-call" data-partner-id="<?= (int)$activeUser['id'] ?>" data-partner-name="<?= e($activeUser['full_name']) ?>" data-video="0" title="Аудиозвонок WebRTC">📞</button>
                            <button type="button" class="icon-btn js-start-call" data-partner-id="<?= (int)$activeUser['id'] ?>" data-partner-name="<?= e($activeUser['full_name']) ?>" data-video="1" title="Видеозвонок WebRTC">📹</button>
                        <?php endif; ?>
                        <form method="get" class="chat-search-form">
                            <input type="hidden" name="u" value="<?= e($activeUser['username']) ?>">
                            <input type="search" name="mq" value="<?= e($chatSearch) ?>" placeholder="Поиск...">
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($chatSearch !== ''): ?>
                <div class="chat-search-bar">
                    Поиск: <strong>«<?= e($chatSearch) ?>»</strong> (найдено: <?= count($chatMessages) ?>) ·
                    <a href="<?= $activeGroupChat ? e(base_url('messages.php?gc=' . (int)$activeGroupChat['id'])) : e(base_url('messages.php?u=' . urlencode($activeUser['username']))) ?>">Сбросить</a>
                </div>
            <?php endif; ?>

            <div class="chat-messages" id="chatMessages"
                 data-mode="<?= $activeGroupChat ? 'group' : 'direct' ?>"
                 data-chat-id="<?= $activeGroupChat ? (int)$activeGroupChat['id'] : 0 ?>"
                 data-partner-id="<?= $activeUser ? (int)$activeUser['id'] : 0 ?>"
                 data-me-id="<?= (int)$me['id'] ?>"
                 data-last-id="<?= !empty($chatMessages) ? (int)end($chatMessages)['id'] : 0 ?>">
                <?php foreach ($chatMessages as $msg): ?>
                    <?php
                    $isMine = ((int)$msg['sender_id'] === (int)$me['id']);
                    $isDeleted = !empty($msg['is_deleted']);
                    $mRx = $msgReactionsMap[(int)$msg['id']] ?? [];
                    ?>
                    <div class="msg-row <?= $isMine ? 'mine' : 'theirs' ?>" data-msg-id="<?= (int)$msg['id'] ?>">
                        <div class="msg-bubble <?= $isDeleted ? 'msg-deleted' : '' ?>">
                            <?php if ($activeGroupChat && !$isMine): ?>
                                <div class="msg-sender-name"><?= e($msg['full_name'] ?? '') ?></div>
                            <?php endif; ?>

                            <?php if (!$activeGroupChat && !empty($msg['reply_to_id'])): ?>
                                <div class="msg-quote">
                                    <strong><?= e($msg['reply_author'] ?? 'Сообщение') ?></strong>
                                    <div><?= e(mb_strimwidth((string)($msg['reply_content'] ?? 'Вложение'), 0, 80, '…')) ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if ($isDeleted): ?>
                                <div class="muted small"><em>Сообщение удалено</em></div>
                            <?php else: ?>
                                <?php if (!empty($msg['attachment_path'])): ?>
                                    <?php $attUrl = media_url($msg['attachment_path']); ?>
                                    <?php if ($msg['attachment_type'] === 'image'): ?>
                                        <div class="msg-img-wrap"><img src="<?= e($attUrl) ?>" alt="" class="js-lightbox-single" data-src="<?= e($attUrl) ?>"></div>
                                    <?php elseif ($msg['attachment_type'] === 'voice'): ?>
                                        <audio controls preload="metadata" class="voice-player" src="<?= e($attUrl) ?>"></audio>
                                    <?php else: ?>
                                        <a href="<?= e($attUrl) ?>" download="<?= e($msg['attachment_name'] ?? 'file') ?>" class="msg-file-link">📎 <?= e($msg['attachment_name'] ?? 'Файл') ?></a>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (trim((string)$msg['content']) !== ''): ?>
                                    <div class="js-msg-text"><?= nl2br(e($msg['content'])) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!$activeGroupChat && !$isDeleted): ?>
                                <div class="msg-tools">
                                    <button type="button" class="msg-tool-btn js-msg-reply" data-msg-id="<?= (int)$msg['id'] ?>" data-snippet="<?= e(mb_strimwidth((string)$msg['content'], 0, 60, '…')) ?>" title="Ответить">↩</button>
                                    <button type="button" class="msg-tool-btn js-msg-react" data-msg-id="<?= (int)$msg['id'] ?>" data-emoji="❤️" title="Реакция">❤️</button>
                                    <button type="button" class="msg-tool-btn js-msg-react" data-msg-id="<?= (int)$msg['id'] ?>" data-emoji="👍" title="Реакция">👍</button>
                                    <?php if ($isMine): ?>
                                        <button type="button" class="msg-tool-btn js-msg-edit" data-msg-id="<?= (int)$msg['id'] ?>" data-raw="<?= e($msg['content']) ?>" title="Редактировать">✏️</button>
                                        <button type="button" class="msg-tool-btn js-msg-delete" data-msg-id="<?= (int)$msg['id'] ?>" title="Удалить">🗑️</button>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($mRx): ?>
                                <div class="msg-rx-row js-msg-rx">
                                    <?php foreach ($mRx as $em => $cnt): ?><span><?= e($em) ?> <?= $cnt ?></span><?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="msg-rx-row js-msg-rx" hidden></div>
                            <?php endif; ?>

                            <span class="msg-time">
                                <?php if (!empty($msg['updated_at']) && !$isDeleted): ?><span class="js-msg-edited">ред.</span> <?php endif; ?>
                                <?= date('H:i', strtotime($msg['created_at'])) ?>
                                <?php if (!$activeGroupChat && $isMine): ?>
                                    <span class="read-ticks js-read-tick" data-msg-id="<?= (int)$msg['id'] ?>"><?= !empty($msg['is_read']) ? '✓✓' : '✓' ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($isBlockedChat): ?>
                <div class="chat-blocked-bar">Переписка недоступна: один из пользователей находится в чёрном списке.</div>
            <?php else: ?>
                <div id="chatReplyBar" class="chat-attach-preview" hidden>
                    <span>↩ Ответ на: <strong id="chatReplySnippet"></strong></span>
                    <button type="button" class="icon-btn" id="chatReplyClear">✕</button>
                </div>
                <div id="chatAttachPreview" class="chat-attach-preview" hidden>
                    <span id="chatAttachName"></span>
                    <button type="button" class="icon-btn" id="chatAttachClear">✕</button>
                </div>
                <form class="chat-form" id="chatForm" enctype="multipart/form-data">
                    <input type="hidden" name="reply_to_id" id="chatReplyInput" value="">
                    <label class="icon-btn chat-attach-btn" title="Прикрепить фото или файл">
                        📎
                        <input type="file" name="attachment" id="chatFileInput" hidden>
                    </label>
                    <button type="button" class="icon-btn chat-voice-btn" id="voiceRecordBtn" title="Записать голосовое сообщение">🎙️</button>
                    <input type="text" name="content" id="chatInput" placeholder="<?= e(t('chat.placeholder')) ?>" maxlength="2000" autocomplete="off">
                    <button type="submit" class="btn btn-primary"><?= e(t('chat.send')) ?></button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <div class="empty-state" style="margin:auto;">
                <h3>Выберите диалог или создайте беседу</h3>
                <p class="muted">Найдите собеседника в разделе <a href="<?= e(base_url('explore.php')) ?>">Обзор</a> или нажмите «+ Беседа».</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Модалка создания групповой беседы -->
<div class="modal-backdrop" id="newGroupChatModal" hidden>
    <div class="modal-card">
        <div class="modal-header">
            <h3>Новая групповая беседа</h3>
            <button type="button" class="icon-btn" id="closeNewGroupChatBtn">✕</button>
        </div>
        <form id="newGroupChatForm" class="form-stack">
            <div class="field"><label>Название беседы</label><input type="text" name="title" maxlength="100" required placeholder="Команда проекта"></div>
            <div class="field">
                <label>Участники</label>
                <div class="member-checklist">
                    <?php foreach ($contactOptions as $co): ?>
                        <label class="checkbox-row">
                            <input type="checkbox" name="members[]" value="<?= (int)$co['id'] ?>">
                            <span><?= e($co['full_name']) ?> <span class="muted small">@<?= e($co['username']) ?></span></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Создать беседу</button>
        </form>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
