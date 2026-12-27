<?php
$post = $post ?? throw new LogicException("Post template requires a post");
$me = $me ?? null;
$showAllComments = $showAllComments ?? false;
$postId = (int)$post['id'];
$isLoggedIn = !empty($me);
$canDeletePost = $isLoggedIn && (((int)$post['user_id'] === (int)$me['id']) || is_admin($me));
$canEditPost = $isLoggedIn && ((int)$post['user_id'] === (int)$me['id']);
$canPinPost = $isLoggedIn && ((int)$post['user_id'] === (int)$me['id']);
$mediaList = $post['media'] ?? [];
$poll = $post['poll'] ?? null;
$repostOrigin = $post['repost_origin'] ?? null;
$linkPreview = $post['link_preview'] ?? null;
$postComments = $post['comments'] ?? [];
$emojiMap = reaction_emoji_map();
$userRx = $post['user_reaction'] ?? null;
$reactions = $post['reactions'] ?? [];
$galleryJson = e(json_encode(array_map('media_url', $mediaList), JSON_UNESCAPED_UNICODE));
$postStatus = $post['status'] ?? 'published';
?>
<article class="card post-card <?= !empty($post['is_pinned']) ? 'is-pinned' : '' ?>" data-post-id="<?= $postId ?>">
    <?php if (!empty($post['is_pinned'])): ?>
        <div class="pinned-banner">📌 Закреплённая публикация</div>
    <?php endif; ?>
    <?php if ($postStatus !== "published" && (int)$post["user_id"] === (int)($me["id"]??0)): ?><button type="button" class="btn btn-primary js-publish" data-id="<?= (int)$post["id"] ?>">Опубликовать сейчас</button><?php endif; ?>
    <?php if ($postStatus === 'draft'): ?>
        <div class="status-banner draft">📝 Черновик (виден только вам)</div>
    <?php elseif ($postStatus === 'scheduled'): ?>
        <div class="status-banner scheduled">⏰ Отложенная публикация · выйдет <?= e(date('d.m.Y H:i', strtotime((string)$post['published_at']))) ?></div>
    <?php endif; ?>

    <div class="post-header">
        <a href="<?= e(profile_url($post['username'])) ?>" class="post-author">
            <?= render_avatar($post, 'avatar-md') ?>
            <div>
                <div class="author-name">
                    <?= e($post['full_name']) ?><?= render_verified_badge($post) ?>
                    <?php if (($post['role'] ?? 'user') === 'admin'): ?>
                        <span class="role-badge">админ</span>
                    <?php endif; ?>
                    <?php if (!empty($post['group_slug'])): ?>
                        <span class="muted small"> в <a href="<?= e(group_url($post['group_slug'])) ?>" class="group-pill"><?= ($post['group_type'] ?? 'group') === 'channel' ? '📢' : '👥' ?> <?= e($post['group_name']) ?></a></span>
                    <?php endif; ?>
                </div>
                <div class="author-meta">
                    @<?= e($post['username']) ?> · <a href="<?= e(post_url($postId)) ?>"><?= e(time_ago($post['created_at'])) ?></a>
                    <?php if (!empty($post['updated_at'])): ?>
                        <span class="edited-tag js-edited-tag"><?= e(t('common.edited')) ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </a>
        <div class="post-header-controls">
            <?php if ($canPinPost && $postStatus === 'published'): ?>
                <button type="button" class="icon-btn js-pin-post" data-post-id="<?= $postId ?>" title="<?= !empty($post['is_pinned']) ? 'Открепить' : 'Закрепить в профиле' ?>">📌</button>
            <?php endif; ?>
            <?php if ($canEditPost): ?>
                <button type="button" class="icon-btn js-edit-post" data-post-id="<?= $postId ?>" data-raw="<?= e($post['content']) ?>" title="Редактировать">✏️</button>
            <?php endif; ?>
            <?php if ($isLoggedIn && (int)$post['user_id'] !== (int)$me['id']): ?>
                <button type="button" class="icon-btn js-report-post" data-post-id="<?= $postId ?>" title="Пожаловаться">🚩</button>
            <?php endif; ?>
            <?php if ($canDeletePost): ?>
                <button type="button" class="icon-btn danger-hover js-delete-post" data-post-id="<?= $postId ?>" title="Удалить пост">✕</button>
            <?php endif; ?>
        </div>
    </div>

    <div class="post-content js-post-content" <?= trim((string)$post['content']) === '' ? 'hidden' : '' ?>>
        <?= trim((string)$post['content']) !== '' ? format_post_text($post['content']) : '' ?>
    </div>

    <?php if ($linkPreview): ?>
        <a class="og-card" href="<?= e($linkPreview['url']) ?>" target="_blank" rel="noopener noreferrer">
            <?php if (!empty($linkPreview['image'])): ?>
                <div class="og-img"><img src="<?= e($linkPreview['image']) ?>" alt="" loading="lazy"></div>
            <?php endif; ?>
            <div class="og-body">
                <div class="og-site muted small"><?= e($linkPreview['site_name']) ?></div>
                <div class="og-title"><?= e($linkPreview['title']) ?></div>
                <?php if (!empty($linkPreview['description'])): ?>
                    <div class="og-desc muted small"><?= e(mb_strimwidth($linkPreview['description'], 0, 150, '…')) ?></div>
                <?php endif; ?>
            </div>
        </a>
    <?php endif; ?>

    <?php if (!empty($post['video_path'])): ?>
        <div class="post-video-wrap">
            <video controls preload="metadata" playsinline
                   <?= !empty($post['video_poster']) ? 'poster="' . e(media_url($post['video_poster'])) . '"' : '' ?>
                   src="<?= e(media_url($post['video_path'])) ?>"></video>
        </div>
    <?php endif; ?>

    <?php if ($mediaList): ?>
        <div class="post-gallery gallery-<?= min(count($mediaList), 6) ?>" data-gallery="<?= $galleryJson ?>">
            <?php foreach ($mediaList as $idx => $mPath): ?>
                <button type="button" class="gallery-item js-lightbox-open" data-index="<?= $idx ?>">
                    <img src="<?= e(media_url($mPath)) ?>" alt="Фото <?= $idx + 1 ?>" loading="lazy">
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($poll): ?>
        <?php $hasVoted = !$isLoggedIn || $poll['user_vote'] !== null || $poll['is_closed']; ?>
        <div class="poll-box" data-poll-id="<?= (int)$poll['id'] ?>">
            <div class="poll-question">📊 <?= e($poll['question']) ?></div>
            <div class="poll-options">
                <?php foreach ($poll['options'] as $opt): ?>
                    <?php
                    $pct = $poll['total_votes'] > 0 ? (int)round(($opt['votes'] / $poll['total_votes']) * 100) : 0;
                    $isMine = ((int)$poll['user_vote'] === (int)$opt['id']);
                    ?>
                    <button type="button"
                            class="poll-opt-btn <?= $isLoggedIn ? 'js-poll-vote' : '' ?> <?= $hasVoted ? 'voted' : '' ?> <?= $isMine ? 'selected' : '' ?>"
                            data-poll-id="<?= (int)$poll['id'] ?>"
                            data-option-id="<?= (int)$opt['id'] ?>"
                            <?= (!$isLoggedIn || $poll['is_closed']) ? 'disabled' : '' ?>>
                        <span class="poll-opt-bar" style="width:<?= $hasVoted ? $pct : 0 ?>%"></span>
                        <span class="poll-opt-label"><?= e($opt['option_text']) ?><?= $isMine ? ' ✓' : '' ?></span>
                        <span class="poll-opt-pct"><?= $hasVoted ? ($pct . '%') : '' ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="poll-meta muted small js-poll-total">
                Голосов: <?= (int)$poll['total_votes'] ?><?= $poll['is_closed'] ? ' · Опрос завершён' : '' ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($post['repost_of_id'])): ?>
        <?php if ($repostOrigin): ?>
            <div class="repost-embed">
                <a href="<?= e(profile_url($repostOrigin['username'])) ?>" class="post-author">
                    <?= render_avatar($repostOrigin, 'avatar-sm') ?>
                    <div>
                        <div class="author-name"><?= e($repostOrigin['full_name']) ?><?= render_verified_badge($repostOrigin) ?></div>
                        <div class="author-meta">@<?= e($repostOrigin['username']) ?> · <a href="<?= e(post_url((int)$repostOrigin['id'])) ?>"><?= e(time_ago($repostOrigin['created_at'])) ?></a></div>
                    </div>
                </a>
                <?php if (trim((string)$repostOrigin['content']) !== ''): ?>
                    <div class="repost-body"><?= format_post_text($repostOrigin['content']) ?></div>
                <?php endif; ?>
                <?php if (!empty($repostOrigin['first_media'])): ?>
                    <div class="repost-media">
                        <img src="<?= e(media_url($repostOrigin['first_media'])) ?>" alt="Фото из оригинального поста" loading="lazy" class="js-lightbox-single" data-src="<?= e(media_url($repostOrigin['first_media'])) ?>">
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="repost-embed muted small">Оригинальная публикация была удалена или недоступна.</div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="reactions-summary js-rx-summary" <?= empty($reactions) ? 'hidden' : '' ?>>
        <?php foreach ($reactions as $rk => $rc): ?>
            <span class="rx-chip <?= $userRx === $rk ? 'mine' : '' ?>"><?= $emojiMap[$rk] ?? '❤️' ?> <?= (int)$rc ?></span>
        <?php endforeach; ?>
    </div>

    <div class="post-actions">
        <?php if ($isLoggedIn): ?>
            <div class="reaction-wrap">
                <button type="button" class="action-btn js-like-btn <?= $userRx ? 'active liked' : '' ?>" data-post-id="<?= $postId ?>" data-reaction="<?= e($userRx ?: 'heart') ?>">
                    <span class="action-icon"><?= $userRx ? ($emojiMap[$userRx] ?? '❤️') : '🤍' ?></span>
                    <span class="js-like-count"><?= (int)$post['likes_count'] ?></span>
                </button>
                <div class="reaction-tray" role="group" aria-label="Реакции">
                    <?php foreach ($emojiMap as $rKey => $rEmoji): ?>
                        <button type="button" class="rx-pick-btn js-react-btn <?= $userRx === $rKey ? 'selected' : '' ?>" data-post-id="<?= $postId ?>" data-reaction="<?= e($rKey) ?>"><?= $rEmoji ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <button type="button" class="action-btn js-toggle-comments" data-post-id="<?= $postId ?>">
                <span class="action-icon">💬</span>
                <span class="js-comment-count"><?= (int)$post['comments_count'] ?></span>
            </button>
            <button type="button" class="action-btn js-repost-btn" data-post-id="<?= (int)($post['repost_of_id'] ?: $postId) ?>" title="Сделать репост">
                <span class="action-icon">🔁</span>
                <span class="js-repost-count"><?= (int)$post['reposts_count'] ?></span>
            </button>
            <button type="button" class="action-btn js-bookmark-btn <?= !empty($post['is_bookmarked']) ? 'active' : '' ?>" data-post-id="<?= $postId ?>" title="В закладки">
                <span class="action-icon"><?= !empty($post['is_bookmarked']) ? '🔖' : '📑' ?></span>
            </button>
        <?php else: ?>
            <a href="<?= e(base_url('login.php')) ?>" class="action-btn">🤍 <?= (int)$post['likes_count'] ?></a>
            <button type="button" class="action-btn js-toggle-comments" data-post-id="<?= $postId ?>">💬 <?= (int)$post['comments_count'] ?></button>
            <a href="<?= e(base_url('login.php')) ?>" class="action-btn">🔁 <?= (int)$post['reposts_count'] ?></a>
        <?php endif; ?>
    </div>

    <div class="comments-box <?= $showAllComments ? 'open' : '' ?>" id="comments-<?= $postId ?>">
        <div class="comments-list">
            <?php foreach ($postComments as $cm): ?>
                <div class="comment-thread" data-comment-id="<?= (int)$cm['id'] ?>">
                    <?= render_comment_html($cm, $postId, $me, false) ?>
                    <?php if (!empty($cm['replies'])): ?>
                        <div class="comment-replies">
                            <?php foreach ($cm['replies'] as $rep): ?>
                                <?= render_comment_html($rep, $postId, $me, true) ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!$showAllComments && (int)$post['comments_count'] > 3): ?>
            <a class="view-all-comments" href="<?= e(post_url($postId)) ?>">Показать все комментарии (<?= (int)$post['comments_count'] ?>)</a>
        <?php endif; ?>

        <?php if ($isLoggedIn): ?>
            <div class="reply-indicator js-reply-indicator" hidden>
                <span>Ответ на <strong class="js-reply-target"></strong></span>
                <button type="button" class="icon-btn js-cancel-reply">✕</button>
            </div>
            <form class="comment-form js-comment-form" data-post-id="<?= $postId ?>">
                <input type="hidden" name="parent_id" value="">
                <input type="text" name="content" placeholder="Написать комментарий..." maxlength="1000" required autocomplete="off">
                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('chat.send')) ?></button>
            </form>
        <?php else: ?>
            <p class="muted small" style="margin:8px 0 0;"><a href="<?= e(base_url('login.php')) ?>">Войдите</a>, чтобы оставлять комментарии и реакции.</p>
        <?php endif; ?>
    </div>
</article>
