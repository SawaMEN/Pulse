<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;

// Публикуем отложенные посты, время которых уже наступило (раз в минуту через кэш)
if (cache_get('sched_tick') === null) {
    publish_scheduled_posts($pdo);
    cache_set('sched_tick', 1, 60);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_post') {
    $me = require_login($pdo);
    if (!verify_csrf()) {
        flash_set('error', 'Ошибка безопасности (CSRF). Попробуйте снова.');
        redirect('index.php');
    }
    if (is_user_muted($me)) {
        flash_set('error', 'Вы находитесь в режиме «только чтение» (мут) до ' . date('d.m.Y H:i', strtotime((string)$me['muted_until'])) . '.');
        redirect('index.php');
    }
    if (!check_rate_limit($pdo, 'create_post', 'u_' . $me['id'], 15, 600)) {
        flash_set('error', 'Слишком много публикаций подряд. Подождите несколько минут.');
        redirect('index.php');
    }

    $content = trim((string)($_POST['content'] ?? ''));
    if (mb_strlen($content, 'UTF-8') > 3000) {
        flash_set('error', 'Пост не может превышать 3000 символов.');
        redirect('index.php');
    }
    if ($badWord = contains_banned_words($pdo, $content)) {
        flash_set('error', 'Публикация отклонена автофильтром (запрещённое слово: ' . $badWord . ').');
        redirect('index.php');
    }

    $postStatus = (string)($_POST['post_status'] ?? 'published');
    if (!in_array($postStatus, ['published', 'draft', 'scheduled'], true)) {
        $postStatus = 'published';
    }
    $publishedAt = null;
    if ($postStatus === 'scheduled') {
        $schedRaw = trim((string)($_POST['scheduled_at'] ?? ''));
        $schedTs = $schedRaw !== '' ? strtotime($schedRaw) : false;
        if (!$schedTs || $schedTs <= time() + 60) {
            flash_set('error', 'Укажите корректную дату/время в будущем для отложенной публикации.');
            redirect('index.php');
        }
        $publishedAt = date('Y-m-d H:i:s', $schedTs);
    }

    $uploadedPaths = [];
    if (!empty($_FILES['images']['name']) && is_array($_FILES['images']['name'])) {
        $count = min(count($_FILES['images']['name']), 6);
        for ($i = 0; $i < $count; $i++) {
            if (($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $res = upload_image([
                'name'     => $_FILES['images']['name'][$i],
                'type'     => $_FILES['images']['type'][$i],
                'tmp_name' => $_FILES['images']['tmp_name'][$i],
                'error'    => $_FILES['images']['error'][$i],
                'size'     => $_FILES['images']['size'][$i],
            ], 'posts', 8388608, 1600);
            if (!$res['ok']) {
                foreach ($uploadedPaths as $up) {
                    delete_uploaded_file($up);
                }
                flash_set('error', $res['error']);
                redirect('index.php');
            }
            if (!empty($res['path'])) {
                $uploadedPaths[] = $res['path'];
            }
        }
    }

    $videoUpload = upload_video($_FILES['video'] ?? []);
    if (!$videoUpload['ok']) {
        foreach ($uploadedPaths as $up) {
            delete_uploaded_file($up);
        }
        flash_set('error', $videoUpload['error']);
        redirect('index.php');
    }
    $videoPath = $videoUpload['path'];

    $pollQuestion = trim((string)($_POST['poll_question'] ?? ''));
    $pollOptions = [];
    if ($pollQuestion !== '' && !empty($_POST['poll_options']) && is_array($_POST['poll_options'])) {
        foreach ($_POST['poll_options'] as $opt) {
            $opt = trim((string)$opt);
            if ($opt !== '') {
                $pollOptions[] = mb_substr($opt, 0, 120, 'UTF-8');
            }
        }
        $pollOptions = array_slice(array_values(array_unique($pollOptions)), 0, 5);
    }

    $hasPoll = ($pollQuestion !== '' && count($pollOptions) >= 2);
    if ($pollQuestion !== '' && count($pollOptions) < 2) {
        foreach ($uploadedPaths as $up) {
            delete_uploaded_file($up);
        }
        delete_uploaded_file($videoPath);
        flash_set('error', 'Для опроса нужно минимум 2 варианта ответа.');
        redirect('index.php');
    }

    if ($content === '' && !$uploadedPaths && !$videoPath && !$hasPoll) {
        flash_set('error', 'Напишите текст, прикрепите фото/видео или создайте опрос.');
        redirect('index.php');
    }

    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO posts (user_id, content, video_path, status, published_at, hot_score) VALUES (?, ?, ?, ?, ?, 0.25)')
        ->execute([(int)$me['id'], $content, $videoPath, $postStatus, $publishedAt]);
    $postId = (int)$pdo->lastInsertId();

    if ($uploadedPaths) {
        $mIns = $pdo->prepare('INSERT INTO post_media (post_id, file_path, sort_order) VALUES (?, ?, ?)');
        foreach ($uploadedPaths as $idx => $path) {
            $mIns->execute([$postId, $path, $idx]);
        }
    }

    if ($videoPath) {
        queue_dispatch($pdo, $config, 'video_transcode', ['post_id' => $postId, 'video_path' => $videoPath]);
    }

    if ($hasPoll) {
        $durationHours = max(1, min(168, (int)($_POST['poll_hours'] ?? 24)));
        $pdo->prepare('INSERT INTO polls (post_id, question, ends_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))')
            ->execute([$postId, mb_substr($pollQuestion, 0, 255, 'UTF-8'), $durationHours]);
        $pollId = (int)$pdo->lastInsertId();
        $oIns = $pdo->prepare('INSERT INTO poll_options (poll_id, option_text, sort_order) VALUES (?, ?, ?)');
        foreach ($pollOptions as $idx => $optText) {
            $oIns->execute([$pollId, $optText, $idx]);
        }
    }

    $pdo->commit();
    if ($content !== '' && $postStatus === 'published') {
        sync_post_hashtags($pdo, $postId, $content);
        notify_mentions($pdo, (int)$me['id'], $content, $postId);
        require_once __DIR__ . '/includes/opengraph.php';
        if ($firstUrl = og_extract_first_url($content)) {
            og_fetch_and_cache($pdo, $firstUrl);
        }
    }

    $msg = match ($postStatus) {
        'draft'     => 'Черновик сохранён (смотрите в вашем профиле во вкладке «Черновики»).',
        'scheduled' => 'Публикация запланирована на ' . date('d.m.Y H:i', strtotime((string)$publishedAt)) . '.',
        default     => 'Пост опубликован!',
    };
    flash_set('success', $msg);
    redirect($postStatus === 'published' ? 'index.php' : profile_url($me['username'], ['tab' => 'drafts']));
}

$tab = $_GET['tab'] ?? 'all';
if (!in_array($tab, ['all', 'following', 'popular'], true)) {
    $tab = 'all';
}
if ($tab === 'following' && !$me) {
    $tab = 'all';
}
$perPage = 15;

if ($tab === 'following' && $me) {
    $where = "(p.user_id = :m1 OR p.user_id IN (SELECT following_id FROM follows WHERE follower_id = :m2 AND status = 'accepted') OR p.group_id IN (SELECT group_id FROM group_members WHERE user_id = :m3))";
    $posts = fetch_posts($pdo, $viewerId, $where, [':m1' => $viewerId, ':m2' => $viewerId, ':m3' => $viewerId], $perPage + 1);
} elseif ($tab === 'popular') {
    $posts = fetch_posts($pdo, $viewerId, '1=1', [], $perPage + 1, 0, false, true, 0);
} else {
    $posts = fetch_posts($pdo, $viewerId, '1=1', [], $perPage + 1);
}

$hasMore = count($posts) > $perPage;
if ($hasMore) {
    $posts = array_slice($posts, 0, $perPage);
}
$lastPostId = $posts ? (int)end($posts)['id'] : 0;
$storyGroups = $me ? fetch_active_stories_grouped($pdo, $viewerId) : [];

$pageTitle = t('nav.feed');
$activeNav = 'feed';
require __DIR__ . '/includes/header.php';
?>

<?php if ($me): ?>
<!-- Лента историй (24 часа) -->
<div class="card stories-card" data-stories="<?= e(json_encode($storyGroups, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="stories-strip">
        <button type="button" class="story-tile story-add-btn" id="openStoryCreator">
            <div class="story-ring add">
                <?= render_avatar($me, 'avatar-story') ?>
                <span class="story-plus">+</span>
            </div>
            <span class="story-label">Добавить</span>
        </button>

        <?php foreach ($storyGroups as $idx => $sg): ?>
            <button type="button" class="story-tile js-open-story" data-group-index="<?= $idx ?>">
                <div class="story-ring <?= $sg['has_unseen'] ? 'unseen' : 'seen' ?>">
                    <?php if ($sg['avatar']): ?>
                        <img class="avatar avatar-story" src="<?= e($sg['avatar']) ?>" alt="<?= e($sg['full_name']) ?>">
                    <?php else: ?>
                        <div class="avatar avatar-story avatar-fallback" style="background:<?= e($sg['cover_color']) ?>"><?= e($sg['initials']) ?></div>
                    <?php endif; ?>
                </div>
                <span class="story-label"><?= $sg['user_id'] === $viewerId ? 'Вы' : e(mb_strimwidth($sg['full_name'], 0, 12, '…')) ?></span>
            </button>
        <?php endforeach; ?>
    </div>
</div>

<!-- Создание поста (Markdown + Галерея + Видео + Опрос + Черновик/Отложка) -->
<div class="card composer-card">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_post">
        <div class="composer-top">
            <?= render_avatar($me, 'avatar-md') ?>
            <div style="flex:1;">
                <textarea name="content" id="composerTextarea" rows="3" maxlength="3000" placeholder="<?= e(t('feed.placeholder')) ?>"></textarea>
                <div class="md-toolbar">
                    <button type="button" class="md-btn js-md-wrap" data-wrap="**" title="Жирный"><strong>B</strong></button>
                    <button type="button" class="md-btn js-md-wrap" data-wrap="*" title="Курсив"><em>I</em></button>
                    <button type="button" class="md-btn js-md-wrap" data-wrap="`" title="Код">&lt;/&gt;</button>
                    <button type="button" class="md-btn js-md-wrap" data-wrap="||" title="Спойлер">👁️</button>
                    <span class="muted small" style="margin-left:auto;">Поддерживается Markdown</span>
                </div>
            </div>
        </div>

        <div id="multiImagePreview" class="multi-preview-grid" hidden></div>
        <div id="videoFileBadge" class="chat-attach-preview" style="border-radius:10px;margin-top:8px;" hidden>
            <span id="videoFileName"></span>
            <button type="button" class="icon-btn" id="videoFileClear">✕</button>
        </div>

        <div id="pollBuilder" class="poll-builder" hidden>
            <div class="poll-builder-head">
                <strong>📊 Новый опрос</strong>
                <button type="button" class="icon-btn" id="closePollBuilder" title="Убрать опрос">✕</button>
            </div>
            <input type="text" name="poll_question" id="pollQuestionInput" maxlength="255" placeholder="Вопрос опроса...">
            <div id="pollOptionsList" class="poll-options-inputs">
                <input type="text" name="poll_options[]" maxlength="120" placeholder="Вариант 1">
                <input type="text" name="poll_options[]" maxlength="120" placeholder="Вариант 2">
            </div>
            <div class="poll-builder-foot">
                <button type="button" class="btn btn-sm btn-ghost" id="addPollOption">+ Добавить вариант</button>
                <label class="small muted">Длительность:
                    <select name="poll_hours" class="select-sm">
                        <option value="24" selected>24 часа</option>
                        <option value="72">3 дня</option>
                        <option value="168">7 дней</option>
                    </select>
                </label>
            </div>
        </div>

        <div id="scheduleBox" class="schedule-box" hidden>
            <label class="small muted">Дата и время публикации:
                <input type="datetime-local" name="scheduled_at" id="scheduledAtInput" class="select-sm">
            </label>
        </div>

        <div class="composer-footer">
            <div class="composer-tools">
                <label class="btn btn-ghost btn-sm file-label">
                    <?= e(t('feed.photos')) ?>
                    <input type="file" name="images[]" id="postImageInput" accept="image/jpeg,image/png,image/gif,image/webp" multiple hidden>
                </label>
                <label class="btn btn-ghost btn-sm file-label">
                    <?= e(t('feed.video')) ?>
                    <input type="file" name="video" id="postVideoInput" accept="video/mp4,video/webm,video/quicktime" hidden>
                </label>
                <button type="button" class="btn btn-ghost btn-sm" id="togglePollBuilder"><?= e(t('feed.poll')) ?></button>
                <select name="post_status" id="postStatusSelect" class="select-sm">
                    <option value="published">Сейчас</option>
                    <option value="scheduled">⏰ Отложить</option>
                    <option value="draft">📝 Черновик</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary"><?= e(t('feed.publish')) ?></button>
        </div>
    </form>
</div>
<?php else: ?>
<div class="card guest-cta">
    <div>
        <h2 style="margin:0 0 4px;">Добро пожаловать в «<?= e($config['site_name'] ?? 'Пульс') ?>»</h2>
        <p class="muted small" style="margin:0;">Вы просматриваете открытую ленту в гостевом режиме. Войдите или создайте аккаунт, чтобы публиковать посты, общаться в чатах и подписываться на авторов.</p>
    </div>
    <div style="display:flex;gap:8px;flex-shrink:0;">
        <a href="<?= e(base_url('login.php')) ?>" class="btn btn-outline btn-sm">Войти</a>
        <a href="<?= e(base_url('register.php')) ?>" class="btn btn-primary btn-sm">Регистрация</a>
    </div>
</div>
<?php endif; ?>

<div class="tabs">
    <a href="<?= e(base_url('index.php?tab=all')) ?>" class="tab <?= $tab === 'all' ? 'active' : '' ?>"><?= e(t('feed.all')) ?></a>
    <?php if ($me): ?>
        <a href="<?= e(base_url('index.php?tab=following')) ?>" class="tab <?= $tab === 'following' ? 'active' : '' ?>"><?= e(t('feed.following')) ?></a>
    <?php endif; ?>
    <a href="<?= e(base_url('index.php?tab=popular')) ?>" class="tab <?= $tab === 'popular' ? 'active' : '' ?>"><?= e(t('feed.popular')) ?></a>
</div>

<div id="feedContainer">
<?php if ($posts): ?>
    <?php foreach ($posts as $post): ?>
        <?php require __DIR__ . '/includes/post_card.php'; ?>
    <?php endforeach; ?>
<?php else: ?>
    <div class="card empty-state">
        <h3><?= e(t('feed.empty_title')) ?></h3>
        <p class="muted"><?= e(t('feed.empty_desc')) ?></p>
    </div>
<?php endif; ?>
</div>

<?php if ($hasMore): ?>
    <div class="load-more-wrap">
        <button type="button"
                class="btn btn-outline btn-block js-load-more"
                id="loadMoreBtn"
                data-mode="<?= e($tab) ?>"
                data-before-id="<?= $lastPostId ?>"
                data-offset="<?= $perPage ?>">
            <?= e(t('feed.load_more')) ?>
        </button>
    </div>
<?php endif; ?>

<?php if ($me): ?>
<!-- Модальное окно создания истории (Фото, Видео или Текст) -->
<div class="modal-backdrop" id="storyCreateModal" hidden>
    <div class="modal-card">
        <div class="modal-header">
            <h3>Новая история (на 24 часа)</h3>
            <button type="button" class="icon-btn" id="closeStoryCreator">✕</button>
        </div>
        <form id="storyCreateForm" enctype="multipart/form-data" class="form-stack">
            <div class="story-preview-box" id="storyLivePreview" style="background: linear-gradient(135deg, #6366f1, #ec4899);">
                <img id="storyPreviewImg" src="" alt="" hidden>
                <div id="storyPreviewText" class="story-preview-text">Ваш текст истории...</div>
            </div>
            <div class="field">
                <label>Фото или короткое видео (до 25 МБ)</label>
                <input type="file" name="image" id="storyFileInput" accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm">
            </div>
            <div class="field">
                <label>Подпись или текст</label>
                <input type="text" name="caption" id="storyCaptionInput" maxlength="300" placeholder="Поделитесь моментом...">
            </div>
            <div class="field">
                <label>Фон для текстовой истории</label>
                <div class="gradient-swatches" id="storyBgSwatches">
                    <button type="button" class="swatch active" data-bg="linear-gradient(135deg, #6366f1, #ec4899)" style="background: linear-gradient(135deg, #6366f1, #ec4899);"></button>
                    <button type="button" class="swatch" data-bg="linear-gradient(135deg, #0ea5e9, #10b981)" style="background: linear-gradient(135deg, #0ea5e9, #10b981);"></button>
                    <button type="button" class="swatch" data-bg="linear-gradient(135deg, #f59e0b, #ef4444)" style="background: linear-gradient(135deg, #f59e0b, #ef4444);"></button>
                    <button type="button" class="swatch" data-bg="linear-gradient(135deg, #8b5cf6, #3b82f6)" style="background: linear-gradient(135deg, #8b5cf6, #3b82f6);"></button>
                    <button type="button" class="swatch" data-bg="linear-gradient(135deg, #111827, #334155)" style="background: linear-gradient(135deg, #111827, #334155);"></button>
                </div>
                <input type="hidden" name="bg_style" id="storyBgInput" value="linear-gradient(135deg, #6366f1, #ec4899)">
            </div>
            <div id="storyCreateError" class="alert alert-error" hidden></div>
            <button type="submit" class="btn btn-primary btn-block" id="storySubmitBtn">Опубликовать историю</button>
        </form>
    </div>
</div>

<!-- Полноэкранный просмотрщик историй (поддержка фото + видео!) -->
<div class="story-viewer" id="storyViewer" hidden>
    <div class="story-stage">
        <div class="story-bars" id="storyBars"></div>
        <div class="story-top">
            <a href="#" class="story-author-link" id="storyAuthorLink">
                <div id="storyAuthorAvatar"></div>
                <div>
                    <div class="story-author-name" id="storyAuthorName"></div>
                    <div class="story-author-time" id="storyAuthorTime"></div>
                </div>
            </a>
            <div class="story-top-actions">
                <button type="button" class="story-ctrl-btn" id="storyDeleteBtn" title="Удалить историю" hidden>🗑️</button>
                <button type="button" class="story-ctrl-btn" id="storyCloseBtn" title="Закрыть">✕</button>
            </div>
        </div>
        <div class="story-body" id="storyBody">
            <img id="storyViewerImg" src="" alt="" hidden>
            <video id="storyViewerVideo" autoplay muted playsinline hidden></video>
            <div id="storyViewerCaption" class="story-viewer-caption"></div>
            <button type="button" class="story-nav-zone prev" id="storyPrevZone" aria-label="Предыдущая"></button>
            <button type="button" class="story-nav-zone next" id="storyNextZone" aria-label="Следующая"></button>
        </div>
        <div class="story-footer" id="storyFooter"><span id="storyViewsLabel"></span></div>
    </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
