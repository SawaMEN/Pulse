<?php
$me = $me ?? null;
$activeNav = $activeNav ?? "";
$unread = $unread ?? ["messages"=>0,"notifications"=>0,"requests"=>0,"reports"=>0];
?>
<?php if (empty($isAuthPage)): ?>
    </main>

    <?php if (empty($hideRightSidebar)): ?>
    <aside class="sidebar-right">
        <?php
        $tags = get_trending_tags($pdo, 8);
        $suggested = $me ? get_suggested_users($pdo, (int)$me['id'], 5) : get_suggested_users($pdo, 0, 5);
        ?>
        <div class="card widget">
            <h3 class="widget-title"><?= e(t('widget.tags')) ?></h3>
            <?php if ($tags): ?>
                <div class="tag-cloud">
                    <?php foreach ($tags as $tag => $cnt): ?>
                        <a class="tag-pill" href="<?= e(tag_url($tag)) ?>">#<?= e($tag) ?> <span><?= $cnt ?></span></a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="muted small">Пока нет хэштегов.</p>
            <?php endif; ?>
        </div>

        <div class="card widget">
            <h3 class="widget-title"><?= e(t('widget.who')) ?></h3>
            <?php if ($suggested): ?>
                <div class="user-list">
                    <?php foreach ($suggested as $su): ?>
                        <div class="user-row">
                            <a href="<?= e(profile_url($su['username'])) ?>" class="user-row-info">
                                <?= render_avatar($su, 'avatar-sm') ?>
                                <div>
                                    <div class="user-row-name"><?= e($su['full_name']) ?><?= render_verified_badge($su) ?></div>
                                    <div class="muted small">@<?= e($su['username']) ?></div>
                                </div>
                            </a>
                            <?php if ($me): ?>
                                <button type="button" class="btn btn-sm btn-outline js-follow-btn" data-user-id="<?= (int)$su['id'] ?>"><?= e(t('widget.follow')) ?></button>
                            <?php else: ?>
                                <a href="<?= e(profile_url($su['username'])) ?>" class="btn btn-sm btn-outline">Открыть</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="muted small">Пока нет рекомендаций.</p>
            <?php endif; ?>
        </div>
    </aside>
    <?php endif; ?>
</div>

<nav class="mobile-nav">
    <a href="<?= e(base_url('index.php')) ?>" class="<?= $activeNav === 'feed' ? 'active' : '' ?>">🏠</a>
    <a href="<?= e(base_url('explore.php')) ?>" class="<?= $activeNav === 'explore' ? 'active' : '' ?>">🔍</a>
    <a href="<?= e(base_url('groups.php')) ?>" class="<?= $activeNav === 'groups' ? 'active' : '' ?>">👥</a>
    <?php if ($me): ?>
        <a href="<?= e(base_url('messages.php')) ?>" class="<?= $activeNav === 'messages' ? 'active' : '' ?>">✉️<span class="dot" id="mobMsgDot" <?= $unread['messages'] > 0 ? '' : 'hidden' ?>></span></a>
        <a href="<?= e(profile_url($me['username'])) ?>" class="<?= $activeNav === 'profile' ? 'active' : '' ?>">👤</a>
    <?php else: ?>
        <a href="<?= e(base_url('login.php')) ?>">🔑</a>
    <?php endif; ?>
</nav>
<?php else: ?>
</div>
<?php endif; ?>

<div class="toast-container" id="toastContainer" aria-live="polite"></div>

<div class="modal-backdrop" id="pulseDialogModal" hidden>
    <div class="modal-card modal-sm">
        <div class="modal-header">
            <h3 id="pulseDialogTitle">Подтверждение</h3>
            <button type="button" class="icon-btn" id="pulseDialogClose">✕</button>
        </div>
        <p id="pulseDialogMsg" class="dialog-msg"></p>
        <div class="field" id="pulseDialogInputWrap" hidden>
            <textarea id="pulseDialogInput" rows="3" maxlength="3000"></textarea>
        </div>
        <div class="dialog-actions">
            <button type="button" class="btn btn-outline" id="pulseDialogCancel"><?= e(t('common.cancel')) ?></button>
            <button type="button" class="btn btn-primary" id="pulseDialogOk">ОК</button>
        </div>
    </div>
</div>

<div class="lightbox" id="pulseLightbox" hidden>
    <button type="button" class="lb-btn lb-close" id="lbClose" aria-label="Закрыть">✕</button>
    <button type="button" class="lb-btn lb-prev" id="lbPrev" aria-label="Назад">‹</button>
    <div class="lb-stage" id="lbStage">
        <img id="lbImg" src="" alt="Просмотр изображения">
    </div>
    <button type="button" class="lb-btn lb-next" id="lbNext" aria-label="Вперёд">›</button>
    <div class="lb-counter" id="lbCounter"></div>
</div>

<?php if ($me): ?>
<!-- WebRTC Модальное окно аудио/видеозвонка -->
<div class="modal-backdrop" id="webrtcCallModal" hidden>
    <div class="modal-card webrtc-card">
        <div class="modal-header">
            <h3 id="callModalTitle">📞 Звонок</h3>
            <span id="callStatusBadge" class="online-pill">соединение...</span>
        </div>
        <div class="webrtc-videos">
            <video id="remoteVideo" autoplay playsinline></video>
            <video id="localVideo" autoplay muted playsinline></video>
        </div>
        <div class="webrtc-controls">
            <button type="button" class="btn btn-primary btn-sm" id="acceptCallBtn" hidden>✅ Принять</button>
            <button type="button" class="btn btn-outline btn-sm" id="toggleMuteCallBtn">🎙️ Микрофон</button>
            <button type="button" class="btn btn-danger btn-sm" id="hangupCallBtn">📵 Завершить</button>
        </div>
    </div>
</div>

<?php endif; ?>
<script src="<?= e(asset_url('assets/js/app.js')) ?>"></script>
</body>
</html>
