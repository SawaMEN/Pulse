(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const bodyDs = document.body?.dataset || {};
    const base = (bodyDs.base || '').replace(/\/+$/, '');
    const ME_ID = Number(bodyDs.meId || 0);
    const IS_ADMIN = bodyDs.isAdmin === '1';
    const VAPID_KEY = bodyDs.vapid || '';
    let REALTIME_CFG = { driver: 'sse' };
    try { REALTIME_CFG = JSON.parse(bodyDs.realtime || '{"driver":"sse"}'); } catch (_) {}

    // === 1. КАСТОМНЫЕ TOAST-УВЕДОМЛЕНИЯ И МОДАЛЬНЫЕ ДИАЛОГИ (без alert/confirm/prompt) ===
    const toastContainer = document.getElementById('toastContainer');
    const dialogModal = document.getElementById('pulseDialogModal');
    const dialogTitle = document.getElementById('pulseDialogTitle');
    const dialogMsg = document.getElementById('pulseDialogMsg');
    const dialogInputWrap = document.getElementById('pulseDialogInputWrap');
    const dialogInput = document.getElementById('pulseDialogInput');
    const dialogOk = document.getElementById('pulseDialogOk');
    const dialogCancel = document.getElementById('pulseDialogCancel');
    const dialogClose = document.getElementById('pulseDialogClose');

    const PulseUI = {
        toast(message, type = 'info') {
            if (!toastContainer) return;
            const el = document.createElement('div');
            el.className = `toast toast-${type}`;
            el.textContent = message;
            toastContainer.appendChild(el);
            setTimeout(() => {
                el.style.opacity = '0';
                el.style.transition = 'opacity 0.25s ease';
                setTimeout(() => el.remove(), 260);
            }, 3400);
        },

        _openDialog({ title, message, showInput = false, defaultValue = '', okText = 'ОК', danger = false }) {
            return new Promise((resolve) => {
                if (!dialogModal) return resolve(null);
                dialogTitle.textContent = title || 'Подтверждение';
                dialogMsg.textContent = message || '';
                dialogInputWrap.hidden = !showInput;
                dialogInput.value = defaultValue;
                dialogOk.textContent = okText;
                dialogOk.className = `btn ${danger ? 'btn-danger' : 'btn-primary'}`;
                dialogModal.hidden = false;
                if (showInput) setTimeout(() => dialogInput.focus(), 40);

                const cleanup = (val) => {
                    dialogModal.hidden = true;
                    dialogOk.onclick = null;
                    dialogCancel.onclick = null;
                    dialogClose.onclick = null;
                    dialogModal.onclick = null;
                    resolve(val);
                };

                dialogOk.onclick = () => cleanup(showInput ? dialogInput.value : true);
                dialogCancel.onclick = () => cleanup(null);
                dialogClose.onclick = () => cleanup(null);
                dialogModal.onclick = (e) => { if (e.target === dialogModal) cleanup(null); };
            });
        },

        confirm(title, message, danger = true) {
            return this._openDialog({ title, message, showInput: false, okText: danger ? 'Удалить' : 'Подтвердить', danger });
        },

        prompt(title, message, defaultValue = '', okText = 'Сохранить') {
            return this._openDialog({ title, message, showInput: true, defaultValue, okText, danger: false });
        },
    };
    window.PulseUI = PulseUI;

    async function apiPost(endpoint, payload) {
        try {
            const body = new URLSearchParams(payload);
            body.append('csrf_token', csrf);
            const res = await fetch(`${base}/api/${endpoint}`, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrf },
                body,
            });
            return await res.json();
        } catch (_) {
            return { ok: false, error: 'Ошибка сети. Проверьте подключение.' };
        }
    }

    async function apiForm(endpoint, formData) {
        try {
            formData.append('csrf_token', csrf);
            const res = await fetch(`${base}/api/${endpoint}`, {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrf },
                body: formData,
            });
            return await res.json();
        } catch (_) {
            return { ok: false, error: 'Ошибка сети при загрузке.' };
        }
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str ?? '';
        return div.innerHTML.replace(/\n/g, '<br>');
    }

    // === 2. СИСТЕМА 5 ТЕМ ОФОРМЛЕНИЯ ===
    const VALID_THEMES = ['default', 'colorful', 'material3', 'cyberpunk', 'dark'];

    function syncThemeUI(theme) {
        document.querySelectorAll('[data-set-theme]').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.setTheme === theme);
        });
    }

    async function applyTheme(theme, persist = true) {
        if (!VALID_THEMES.includes(theme)) theme = 'default';
        document.documentElement.setAttribute('data-theme', theme);
        localStorage.setItem('pulse_theme', theme);
        syncThemeUI(theme);

        if (persist && ME_ID > 0) {
            try {
                await apiPost('theme.php', { theme });
                PulseUI.toast('Тема оформления сохранена', 'success');
            } catch (_) {}
        }
    }

    syncThemeUI(document.documentElement.getAttribute('data-theme') || 'default');

    // === 3. ПРЕДПРОСМОТР ГАЛЕРЕИ И КОНСТРУКТОР ОПРОСА ===
    const fileInput = document.getElementById('postImageInput');
    const multiPreview = document.getElementById('multiImagePreview');

    fileInput?.addEventListener('change', () => {
        if (!multiPreview) return;
        const files = Array.from(fileInput.files || []).slice(0, 6);
        multiPreview.innerHTML = '';
        if (!files.length) {
            multiPreview.hidden = true;
            return;
        }
        multiPreview.hidden = false;
        files.forEach((f) => {
            const reader = new FileReader();
            reader.onload = (ev) => {
                const div = document.createElement('div');
                div.className = 'multi-prev-item';
                div.innerHTML = `<img src="${ev.target.result}" alt="">`;
                multiPreview.appendChild(div);
            };
            reader.readAsDataURL(f);
        });
    });

    const pollBuilder = document.getElementById('pollBuilder');
    const pollOptionsList = document.getElementById('pollOptionsList');
    document.getElementById('togglePollBuilder')?.addEventListener('click', () => {
        if (pollBuilder) pollBuilder.hidden = !pollBuilder.hidden;
    });
    document.getElementById('closePollBuilder')?.addEventListener('click', () => {
        if (!pollBuilder) return;
        pollBuilder.hidden = true;
        const q = document.getElementById('pollQuestionInput');
        if (q) q.value = '';
        pollOptionsList?.querySelectorAll('input').forEach((i) => (i.value = ''));
    });
    document.getElementById('addPollOption')?.addEventListener('click', () => {
        if (!pollOptionsList) return;
        const cnt = pollOptionsList.querySelectorAll('input').length;
        if (cnt >= 5) {
            PulseUI.toast('Максимум 5 вариантов ответа', 'info');
            return;
        }
        const inp = document.createElement('input');
        inp.type = 'text';
        inp.name = 'poll_options[]';
        inp.maxLength = 120;
        inp.placeholder = `Вариант ${cnt + 1}`;
        pollOptionsList.appendChild(inp);
    });

    // === 4. LIGHTBOX ДЛЯ ФОТО И ГАЛЕРЕЙ ===
    const lb = document.getElementById('pulseLightbox');
    const lbImg = document.getElementById('lbImg');
    const lbPrev = document.getElementById('lbPrev');
    const lbNext = document.getElementById('lbNext');
    const lbCounter = document.getElementById('lbCounter');
    let lbList = [];
    let lbIdx = 0;

    function renderLightbox() {
        if (!lb || !lbImg || !lbList.length) return;
        lb.hidden = false;
        lbImg.classList.remove('zoomed');
        lbImg.src = lbList[lbIdx];
        const multi = lbList.length > 1;
        if (lbPrev) lbPrev.hidden = !multi;
        if (lbNext) lbNext.hidden = !multi;
        if (lbCounter) lbCounter.textContent = multi ? `${lbIdx + 1} / ${lbList.length}` : '';
    }
    function closeLightbox() {
        if (lb) lb.hidden = true;
    }
    document.getElementById('lbClose')?.addEventListener('click', closeLightbox);
    lbPrev?.addEventListener('click', () => { lbIdx = (lbIdx - 1 + lbList.length) % lbList.length; renderLightbox(); });
    lbNext?.addEventListener('click', () => { lbIdx = (lbIdx + 1) % lbList.length; renderLightbox(); });
    lbImg?.addEventListener('click', () => lbImg.classList.toggle('zoomed'));
    lb?.addEventListener('click', (e) => { if (e.target === lb) closeLightbox(); });

    // === 5. ДЕЛЕГИРОВАНИЕ ВСЕХ КЛИКОВ ===
    document.addEventListener('click', async (e) => {
        // Меню тем
        const trigger = e.target.closest('.theme-trigger');
        if (trigger) {
            const menu = trigger.closest('[data-theme-picker]')?.querySelector('.theme-menu');
            if (!menu) return;
            const willOpen = menu.hidden;
            document.querySelectorAll('.theme-menu').forEach((m) => (m.hidden = true));
            menu.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            return;
        }
        const themeOpt = e.target.closest('[data-set-theme]');
        if (themeOpt) {
            applyTheme(themeOpt.dataset.setTheme, true);
            const menu = themeOpt.closest('.theme-menu');
            if (menu) menu.hidden = true;
            return;
        }
        if (!e.target.closest('[data-theme-picker]')) {
            document.querySelectorAll('.theme-menu').forEach((m) => (m.hidden = true));
        }

        // Lightbox из галереи поста
        const lbBtn = e.target.closest('.js-lightbox-open');
        if (lbBtn) {
            const gallery = lbBtn.closest('.post-gallery');
            try {
                lbList = JSON.parse(gallery?.dataset.gallery || '[]');
            } catch (_) { lbList = []; }
            lbIdx = Number(lbBtn.dataset.index || 0);
            renderLightbox();
            return;
        }
        // Lightbox из одиночного фото (чат/репост)
        const lbSingle = e.target.closest('.js-lightbox-single');
        if (lbSingle) {
            lbList = [lbSingle.dataset.src || lbSingle.src];
            lbIdx = 0;
            renderLightbox();
            return;
        }

        // Лайк / Эмодзи-реакция на пост
        const reactBtn = e.target.closest('.js-react-btn') || e.target.closest('.js-like-btn');
        if (reactBtn) {
            const postId = reactBtn.dataset.postId;
            const reaction = reactBtn.dataset.reaction || 'heart';
            const data = await apiPost('like.php', { post_id: postId, reaction });
            if (data.ok) {
                const card = reactBtn.closest('.post-card');
                const mainBtn = card?.querySelector('.js-like-btn');
                if (mainBtn) {
                    mainBtn.classList.toggle('active', data.liked);
                    mainBtn.classList.toggle('liked', data.liked);
                    mainBtn.dataset.reaction = data.user_reaction || 'heart';
                    mainBtn.querySelector('.action-icon').textContent = data.emoji || '🤍';
                    mainBtn.querySelector('.js-like-count').textContent = data.count;
                }
                card?.querySelectorAll('.js-react-btn').forEach((b) => {
                    b.classList.toggle('selected', b.dataset.reaction === data.user_reaction);
                });
                const sumEl = card?.querySelector('.js-rx-summary');
                if (sumEl && data.reactions) {
                    const eMap = { heart: '❤️', like: '👍', fire: '🔥', laugh: '😂', wow: '😮', sad: '😢' };
                    const entries = Object.entries(data.reactions).filter(([, c]) => c > 0);
                    sumEl.hidden = entries.length === 0;
                    sumEl.innerHTML = entries.map(([k, c]) => `<span class="rx-chip ${k === data.user_reaction ? 'mine' : ''}">${eMap[k] || '❤️'} ${c}</span>`).join('');
                }
            }
            return;
        }

        // Переключение языка (RU / EN)
        const langBtn = e.target.closest('.js-lang-toggle');
        if (langBtn) {
            const data = await apiPost('lang.php', { lang: langBtn.dataset.nextLang });
            if (data.ok) window.location.reload();
            return;
        }

        // Вступить / Покинуть сообщество
        const grpBtn = e.target.closest('.js-group-join');
        if (grpBtn) {
            const data = await apiPost('groups.php', { action: 'toggle_join', group_id: grpBtn.dataset.groupId });
            if (data.ok) {
                grpBtn.textContent = data.joined ? 'Покинуть' : 'Вступить';
                grpBtn.classList.toggle('btn-outline', data.joined);
                grpBtn.classList.toggle('btn-primary', !data.joined);
                const cnt = document.getElementById('groupMembersCnt');
                if (cnt) cnt.textContent = data.members_count;
                PulseUI.toast(data.joined ? 'Вы вступили в сообщество' : 'Вы покинули сообщество', 'info');
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Смена роли редактора в сообществе
        const grpRoleBtn = e.target.closest('.js-group-role');
        if (grpRoleBtn) {
            const data = await apiPost('groups.php', {
                action: 'toggle_role',
                group_id: grpRoleBtn.dataset.groupId,
                user_id: grpRoleBtn.dataset.userId,
            });
            if (data.ok) {
                PulseUI.toast('Роль обновлена: ' + data.role, 'success');
                setTimeout(() => window.location.reload(), 400);
            }
            return;
        }

        // Выйти из групповой беседы
        const leaveGcBtn = e.target.closest('.js-leave-group-chat');
        if (leaveGcBtn) {
            const ok = await PulseUI.confirm('Покинуть беседу', 'Вы уверены, что хотите выйти из групповой беседы?', true);
            if (!ok) return;
            const data = await apiPost('group_chat.php', { action: 'leave', chat_id: leaveGcBtn.dataset.chatId });
            if (data.ok && data.redirect) window.location.href = data.redirect;
            return;
        }

        // Завершение одного или всех остальных сеансов
        const revOne = e.target.closest('.js-revoke-session');
        if (revOne) {
            const data = await apiPost('sessions.php', { action: 'revoke_one', sid: revOne.dataset.sid });
            if (data.ok) {
                revOne.closest('.js-session-row')?.remove();
                PulseUI.toast('Сеанс завершён', 'success');
            }
            return;
        }
        const revOthers = e.target.closest('.js-revoke-other-sessions');
        if (revOthers) {
            const ok = await PulseUI.confirm('Завершить сеансы', 'Выйти из аккаунта на всех остальных устройствах?', true);
            if (!ok) return;
            const data = await apiPost('sessions.php', { action: 'revoke_others' });
            if (data.ok) {
                PulseUI.toast(`Завершено сеансов: ${data.revoked}`, 'success');
                setTimeout(() => window.location.reload(), 500);
            }
            return;
        }

        // Закладка
        const bmBtn = e.target.closest('.js-bookmark-btn');
        if (bmBtn) {
            const data = await apiPost('bookmark.php', { post_id: bmBtn.dataset.postId });
            if (data.ok) {
                bmBtn.classList.toggle('active', data.bookmarked);
                bmBtn.querySelector('.action-icon').textContent = data.bookmarked ? '🔖' : '📑';
                PulseUI.toast(data.bookmarked ? 'Добавлено в закладки' : 'Убрано из закладок', 'info');
            }
            return;
        }

        // Репост
        const repostBtn = e.target.closest('.js-repost-btn');
        if (repostBtn) {
            const comment = await PulseUI.prompt('Сделать репост', 'Добавьте комментарий к репосту (можно оставить пустым):', '', 'Опубликовать репост');
            if (comment === null) return;
            const data = await apiPost('repost.php', { post_id: repostBtn.dataset.postId, content: comment });
            if (data.ok) {
                const cnt = repostBtn.querySelector('.js-repost-count');
                if (cnt) cnt.textContent = data.count;
                PulseUI.toast('Репост опубликован в вашей ленте!', 'success');
            } else {
                PulseUI.toast(data.error || 'Не удалось сделать репост', 'error');
            }
            return;
        }

        // Редактирование поста
        const editBtn = e.target.closest('.js-edit-post');
        if (editBtn) {
            const raw = editBtn.dataset.raw || '';
            const updated = await PulseUI.prompt('Редактировать пост', 'Измените текст публикации:', raw, 'Сохранить');
            if (updated === null) return;
            const data = await apiPost('edit_post.php', { post_id: editBtn.dataset.postId, content: updated });
            if (data.ok) {
                const card = editBtn.closest('.post-card');
                const contentEl = card?.querySelector('.js-post-content');
                if (contentEl) {
                    contentEl.innerHTML = data.html;
                    contentEl.hidden = data.raw === '';
                }
                editBtn.dataset.raw = data.raw;
                const meta = card?.querySelector('.author-meta');
                if (meta && !meta.querySelector('.js-edited-tag')) {
                    meta.insertAdjacentHTML('beforeend', ' <span class="edited-tag js-edited-tag">(изменено)</span>');
                }
                PulseUI.toast('Пост обновлён', 'success');
            } else {
                PulseUI.toast(data.error || 'Ошибка сохранения', 'error');
            }
            return;
        }

        // Голосование в опросе
        const pollOpt = e.target.closest('.js-poll-vote');
        if (pollOpt) {
            const data = await apiPost('poll_vote.php', {
                poll_id: pollOpt.dataset.pollId,
                option_id: pollOpt.dataset.optionId,
            });
            if (data.ok) {
                const box = pollOpt.closest('.poll-box');
                data.options.forEach((opt) => {
                    const btn = box?.querySelector(`.js-poll-vote[data-option-id="${opt.id}"]`);
                    if (!btn) return;
                    btn.classList.add('voted');
                    btn.classList.toggle('selected', opt.selected);
                    btn.querySelector('.poll-opt-bar').style.width = `${opt.pct}%`;
                    btn.querySelector('.poll-opt-label').textContent = opt.text + (opt.selected ? ' ✓' : '');
                    btn.querySelector('.poll-opt-pct').textContent = `${opt.pct}%`;
                });
                const tot = box?.querySelector('.js-poll-total');
                if (tot) tot.textContent = `Голосов: ${data.total}`;
            } else {
                PulseUI.toast(data.error || 'Не удалось проголосовать', 'error');
            }
            return;
        }

        // Показ комментариев
        const toggleComments = e.target.closest('.js-toggle-comments');
        if (toggleComments) {
            const box = document.getElementById(`comments-${toggleComments.dataset.postId}`);
            box?.classList.toggle('open');
            box?.querySelector('input[name="content"]')?.focus();
            return;
        }

        // Ответ на комментарий
        const replyBtn = e.target.closest('.js-reply-comment');
        if (replyBtn) {
            const box = document.getElementById(`comments-${replyBtn.dataset.postId}`);
            if (!box) return;
            box.classList.add('open');
            const form = box.querySelector('.js-comment-form');
            const ind = box.querySelector('.js-reply-indicator');
            if (form) form.querySelector('input[name="parent_id"]').value = replyBtn.dataset.parentId;
            if (ind) {
                ind.hidden = false;
                ind.querySelector('.js-reply-target').textContent = replyBtn.dataset.author;
            }
            const inp = form?.querySelector('input[name="content"]');
            if (inp) {
                inp.focus();
                if (!inp.value.startsWith(replyBtn.dataset.author)) {
                    inp.value = `${replyBtn.dataset.author}, ` + inp.value;
                }
            }
            return;
        }

        const cancelReply = e.target.closest('.js-cancel-reply');
        if (cancelReply) {
            const box = cancelReply.closest('.comments-box');
            box.querySelector('.js-reply-indicator').hidden = true;
            box.querySelector('input[name="parent_id"]').value = '';
            return;
        }

        // Лайк комментария
        const clBtn = e.target.closest('.js-comment-like');
        if (clBtn) {
            const data = await apiPost('comment_like.php', { comment_id: clBtn.dataset.commentId });
            if (data.ok) {
                clBtn.classList.toggle('liked', data.liked);
                clBtn.querySelector('span:first-child').textContent = data.liked ? '❤️' : '🤍';
                clBtn.querySelector('.js-cl-cnt').textContent = data.count;
            }
            return;
        }

        // Подписка / заявка на подписку
        const followBtn = e.target.closest('.js-follow-btn');
        if (followBtn) {
            const data = await apiPost('follow.php', { user_id: followBtn.dataset.userId });
            if (data.ok) {
                if (data.status === 'accepted') {
                    followBtn.textContent = 'Вы подписаны';
                    followBtn.classList.remove('btn-primary');
                    followBtn.classList.add('btn-outline');
                } else if (data.status === 'pending') {
                    followBtn.textContent = 'Заявка отправлена';
                    followBtn.classList.remove('btn-primary');
                    followBtn.classList.add('btn-outline');
                    PulseUI.toast('Заявка на подписку отправлена', 'info');
                } else {
                    followBtn.textContent = followBtn.dataset.private === '1' ? 'Запросить подписку' : 'Подписаться';
                    followBtn.classList.add('btn-primary');
                    followBtn.classList.remove('btn-outline');
                }
                const cntEl = document.getElementById('followersCount');
                if (cntEl && typeof data.followers_count === 'number') {
                    cntEl.textContent = data.followers_count;
                }
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Обработка заявки на подписку (принять/отклонить)
        const reqBtn = e.target.closest('.js-handle-request');
        if (reqBtn) {
            const data = await apiPost('follow_request.php', {
                follow_id: reqBtn.dataset.followId,
                decision: reqBtn.dataset.decision,
            });
            if (data.ok) {
                reqBtn.closest('.js-request-row')?.remove();
                PulseUI.toast(data.message, 'success');
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Блокировка / разблокировка (ЧС)
        const blkBtn = e.target.closest('.js-block-btn');
        if (blkBtn) {
            const isUnblock = blkBtn.textContent.includes('Разблокировать');
            const ok = isUnblock
                ? true
                : await PulseUI.confirm('Чёрный список', 'Заблокировать пользователя? Вы перестанете видеть посты и сообщения друг друга.', true);
            if (!ok) return;
            const data = await apiPost('block.php', { user_id: blkBtn.dataset.userId });
            if (data.ok) {
                PulseUI.toast(data.message, 'info');
                setTimeout(() => window.location.reload(), 650);
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Удаление поста
        const delPostBtn = e.target.closest('.js-delete-post');
        if (delPostBtn) {
            const ok = await PulseUI.confirm('Удалить пост', 'Удалить эту публикацию безвозвратно?', true);
            if (!ok) return;
            const data = await apiPost('delete_post.php', { post_id: delPostBtn.dataset.postId });
            if (data.ok) {
                delPostBtn.closest('.post-card')?.remove();
                PulseUI.toast('Пост удалён', 'success');
            } else {
                PulseUI.toast(data.error || 'Ошибка удаления', 'error');
            }
            return;
        }

        // Удаление комментария
        const delCommentBtn = e.target.closest('.js-delete-comment');
        if (delCommentBtn) {
            const postId = delCommentBtn.dataset.postId;
            const data = await apiPost('comment.php', {
                action: 'delete',
                comment_id: delCommentBtn.dataset.commentId,
            });
            if (data.ok) {
                const item = delCommentBtn.closest('.comment-item');
                const thread = item?.parentElement?.classList.contains('comment-thread') ? item.parentElement : null;
                (thread || item)?.remove();
                const card = document.querySelector(`.post-card[data-post-id="${postId}"]`);
                const cnt = card?.querySelector('.js-comment-count');
                if (cnt) cnt.textContent = data.count;
            }
            return;
        }

        // Жалоба на пост
        const repBtn = e.target.closest('.js-report-post');
        if (repBtn) {
            const reason = await PulseUI.prompt('Жалоба на публикацию', 'Укажите причину (спам, оскорбления, запрещённый контент):', '', 'Отправить жалобу');
            if (!reason || !reason.trim()) return;
            const data = await apiPost('report.php', { post_id: repBtn.dataset.postId, reason: reason.trim() });
            PulseUI.toast(data.ok ? (data.message || 'Жалоба отправлена') : (data.error || 'Ошибка'), data.ok ? 'success' : 'error');
            return;
        }

        // Открытие истории
        const storyTile = e.target.closest('.js-open-story');
        if (storyTile) {
            curGroupIdx = Number(storyTile.dataset.groupIndex || 0);
            curItemIdx = 0;
            renderStory();
            return;
        }

        // Загрузить ещё (cursor-пагинация)
        const publish = e.target.closest(".js-publish");
        if (publish) {
            publish.disabled = true;
            const result = await apiPost("publish.php", {post_id:publish.dataset.id});
            if (result.ok) location.assign(result.redirect);
            else { publish.disabled=false; PulseUI.toast(result.error,"error"); }
            return;
        }
        const loadMore = e.target.closest('.js-load-more');
        if (loadMore) {
            loadNextFeedPage(loadMore);
        }
    });

    // === 6. КАСТОМНЫЕ CONFIRM/PROMPT ФОРМЫ В АДМИНКЕ ===
    document.addEventListener('submit', async (e) => {
        const confirmForm = e.target.closest('.js-confirm-form');
        if (confirmForm && !confirmForm.dataset.confirmed) {
            e.preventDefault();
            const ok = await PulseUI.confirm(
                confirmForm.dataset.confirmTitle || 'Подтверждение',
                confirmForm.dataset.confirmMsg || 'Вы уверены?',
                true
            );
            if (ok) {
                confirmForm.dataset.confirmed = '1';
                confirmForm.submit();
            }
            return;
        }

        const promptForm = e.target.closest('.js-prompt-form');
        if (promptForm && !promptForm.dataset.prompted) {
            e.preventDefault();
            const val = await PulseUI.prompt(
                promptForm.dataset.promptTitle || 'Ввод',
                promptForm.dataset.promptMsg || '',
                promptForm.dataset.promptDefault || '',
                'Подтвердить'
            );
            if (val !== null) {
                const field = promptForm.querySelector(`input[name="${promptForm.dataset.promptField}"]`);
                if (field) field.value = val;
                promptForm.dataset.prompted = '1';
                promptForm.submit();
            }
            return;
        }

        // Отправка комментария / ответа
        const commentForm = e.target.closest('.js-comment-form');
        if (commentForm) {
            e.preventDefault();
            const postId = commentForm.dataset.postId;
            const input = commentForm.querySelector('input[name="content"]');
            const parentInput = commentForm.querySelector('input[name="parent_id"]');
            const content = input.value.trim();
            if (!content) return;

            const data = await apiPost('comment.php', {
                post_id: postId,
                parent_id: parentInput?.value || '',
                content,
            });
            if (data.ok) {
                const box = commentForm.closest('.comments-box');
                const list = box.querySelector('.comments-list');
                if (data.parent_id) {
                    const parentThread = list.querySelector(`.comment-thread[data-comment-id="${data.parent_id}"]`);
                    if (parentThread) {
                        let repliesWrap = parentThread.querySelector('.comment-replies');
                        if (!repliesWrap) {
                            repliesWrap = document.createElement('div');
                            repliesWrap.className = 'comment-replies';
                            parentThread.appendChild(repliesWrap);
                        }
                        repliesWrap.insertAdjacentHTML('beforeend', data.html);
                    } else {
                        list.insertAdjacentHTML('beforeend', data.html);
                    }
                } else {
                    list.insertAdjacentHTML('beforeend', data.html);
                }
                input.value = '';
                if (parentInput) parentInput.value = '';
                const ind = box.querySelector('.js-reply-indicator');
                if (ind) ind.hidden = true;
                const card = document.querySelector(`.post-card[data-post-id="${postId}"]`);
                const cnt = card?.querySelector('.js-comment-count');
                if (cnt) cnt.textContent = data.count;
            } else {
                PulseUI.toast(data.error || 'Не удалось отправить комментарий', 'error');
            }
        }
    });

    // === 7. БЕСКОНЕЧНАЯ ПРОКРУТКА (CURSOR PAGINATION) ===
    let isLoadingPage = false;
    async function loadNextFeedPage(btn) {
        if (!btn || isLoadingPage) return;
        isLoadingPage = true;
        btn.disabled = true;
        btn.textContent = 'Загрузка...';
        try {
            const params = new URLSearchParams({
                mode: btn.dataset.mode || 'all',
                group_id: btn.dataset.groupId || '0',
                before_id: btn.dataset.beforeId || '0',
                offset: btn.dataset.offset || '0',
                user_id: btn.dataset.userId || '0',
                tag: btn.dataset.tag || '',
                q: btn.dataset.q || '',
            });
            const res = await fetch(`${base}/api/feed.php?${params.toString()}`);
            const data = await res.json();
            if (data.ok && data.html) {
                document.getElementById('feedContainer')?.insertAdjacentHTML('beforeend', data.html);
                if (data.has_more && data.next_before_id) {
                    btn.dataset.beforeId = data.next_before_id;
                    if (typeof data.next_offset === 'number') btn.dataset.offset = data.next_offset;
                    btn.disabled = false;
                    btn.textContent = 'Загрузить ещё';
                } else {
                    btn.closest('.load-more-wrap')?.remove();
                }
            } else {
                btn.closest('.load-more-wrap')?.remove();
            }
        } catch (_) {
            btn.disabled = false;
            btn.textContent = 'Загрузить ещё';
        } finally {
            isLoadingPage = false;
        }
    }

    const loadMoreBtn = document.getElementById('loadMoreBtn');
    if (loadMoreBtn && 'IntersectionObserver' in window) {
        const obs = new IntersectionObserver((entries) => {
            if (entries[0].isIntersecting) loadNextFeedPage(loadMoreBtn);
        }, { rootMargin: '240px' });
        obs.observe(loadMoreBtn);
    }

    // === 8. ИСТОРИИ (STORIES) ===
    const storyCreateModal = document.getElementById('storyCreateModal');
    const storyCreateForm = document.getElementById('storyCreateForm');
    const storyFileInput = document.getElementById('storyFileInput');
    const storyCaptionInput = document.getElementById('storyCaptionInput');
    const storyLivePreview = document.getElementById('storyLivePreview');
    const storyPreviewImg = document.getElementById('storyPreviewImg');
    const storyPreviewText = document.getElementById('storyPreviewText');
    const storyBgInput = document.getElementById('storyBgInput');
    const storyCreateError = document.getElementById('storyCreateError');

    document.getElementById('openStoryCreator')?.addEventListener('click', () => {
        if (storyCreateModal) storyCreateModal.hidden = false;
    });
    document.getElementById('closeStoryCreator')?.addEventListener('click', () => {
        if (storyCreateModal) storyCreateModal.hidden = true;
    });
    storyCreateModal?.addEventListener('click', (e) => {
        if (e.target === storyCreateModal) storyCreateModal.hidden = true;
    });
    document.getElementById('storyBgSwatches')?.addEventListener('click', (e) => {
        const btn = e.target.closest('.swatch');
        if (!btn) return;
        document.querySelectorAll('#storyBgSwatches .swatch').forEach((s) => s.classList.remove('active'));
        btn.classList.add('active');
        if (storyBgInput) storyBgInput.value = btn.dataset.bg;
        if (storyLivePreview) storyLivePreview.style.background = btn.dataset.bg;
    });
    storyCaptionInput?.addEventListener('input', () => {
        if (storyPreviewText) storyPreviewText.textContent = storyCaptionInput.value.trim() || 'Ваш текст истории...';
    });
    storyFileInput?.addEventListener('change', () => {
        const file = storyFileInput.files?.[0];
        if (!file || !storyPreviewImg) return;
        const reader = new FileReader();
        reader.onload = (ev) => { storyPreviewImg.src = ev.target.result; storyPreviewImg.hidden = false; };
        reader.readAsDataURL(file);
    });
    storyCreateForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (storyCreateError) storyCreateError.hidden = true;
        const submitBtn = document.getElementById('storySubmitBtn');
        if (submitBtn) submitBtn.disabled = true;
        try {
            const fd = new FormData(storyCreateForm);
            fd.append('action', 'create');
            const data = await apiForm('stories.php', fd);
            if (data.ok) window.location.reload();
            else if (storyCreateError) { storyCreateError.textContent = data.error || 'Ошибка'; storyCreateError.hidden = false; }
        } catch (_) {
            if (storyCreateError) { storyCreateError.textContent = 'Ошибка сети'; storyCreateError.hidden = false; }
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });

    const storyGroups = (() => { try { return JSON.parse(document.querySelector('.stories-card')?.dataset.stories || '[]'); } catch (_) { return []; } })();
    const viewer = document.getElementById('storyViewer');
    const barsEl = document.getElementById('storyBars');
    const authorLink = document.getElementById('storyAuthorLink');
    const authorAvatar = document.getElementById('storyAuthorAvatar');
    const authorName = document.getElementById('storyAuthorName');
    const authorTime = document.getElementById('storyAuthorTime');
    const viewerBody = document.getElementById('storyBody');
    const viewerImg = document.getElementById('storyViewerImg');
    const viewerCaption = document.getElementById('storyViewerCaption');
    const viewsLabel = document.getElementById('storyViewsLabel');
    const delStoryBtn = document.getElementById('storyDeleteBtn');
    let curGroupIdx = 0;
    let curItemIdx = 0;
    let storyTimer = null;

    const viewerVideo = document.getElementById('storyViewerVideo');
    function closeViewer() {
        if (storyTimer) { clearTimeout(storyTimer); storyTimer = null; }
        if (viewerVideo) { viewerVideo.pause(); viewerVideo.removeAttribute('src'); viewerVideo.hidden = true; }
        if (viewer) viewer.hidden = true;
    }
    function renderStory() {
        const group = storyGroups[curGroupIdx];
        if (!group || !group.items[curItemIdx]) return closeViewer();
        const item = group.items[curItemIdx];
        if (storyTimer) clearTimeout(storyTimer);
        if (viewer) viewer.hidden = false;
        if (authorLink) authorLink.href = group.profile_url || `${base}/profile.php?u=${encodeURIComponent(group.username)}`;
        if (authorName) authorName.textContent = group.full_name;
        if (authorTime) authorTime.textContent = item.time_ago;
        if (authorAvatar) {
            authorAvatar.innerHTML = group.avatar
                ? `<img class="avatar avatar-sm" src="${group.avatar}" alt="">`
                : `<div class="avatar avatar-sm avatar-fallback" style="background:${group.cover_color}">${escapeHtml(group.initials)}</div>`;
        }
        if (barsEl) {
            barsEl.innerHTML = group.items.map((_, i) => `<div class="story-bar"><div class="story-bar-fill" style="width:${i < curItemIdx ? '100%' : '0%'}"></div></div>`).join('');
            const activeFill = barsEl.children[curItemIdx]?.querySelector('.story-bar-fill');
            if (activeFill) requestAnimationFrame(() => { activeFill.style.transition = 'width 5s linear'; activeFill.style.width = '100%'; });
        }
        if (viewerVideo) { viewerVideo.pause(); viewerVideo.hidden = true; }
        if (item.video_url && viewerVideo) {
            viewerBody.style.background = '#000';
            viewerImg.hidden = true;
            viewerVideo.src = item.video_url;
            viewerVideo.hidden = false;
            viewerVideo.play().catch(() => {});
            viewerCaption.textContent = item.caption || '';
            viewerCaption.hidden = !item.caption;
            viewerCaption.className = 'story-viewer-caption bottom-cap';
        } else if (item.image_url) {
            viewerBody.style.background = '#000';
            viewerImg.src = item.image_url;
            viewerImg.hidden = false;
            viewerCaption.textContent = item.caption || '';
            viewerCaption.hidden = !item.caption;
            viewerCaption.className = 'story-viewer-caption bottom-cap';
        } else {
            viewerBody.style.background = item.bg_style || 'linear-gradient(135deg, #6366f1, #ec4899)';
            viewerImg.hidden = true;
            viewerCaption.textContent = item.caption || '';
            viewerCaption.hidden = false;
            viewerCaption.className = 'story-viewer-caption';
        }
        const isOwner = Number(item.user_id) === ME_ID;
        if (delStoryBtn) { delStoryBtn.hidden = !(isOwner || IS_ADMIN); delStoryBtn.dataset.storyId = item.id; }
        if (viewsLabel) viewsLabel.textContent = isOwner ? `👁️ Просмотров: ${item.views_count}` : '';
        apiPost('stories.php', { action: 'view', story_id: item.id }).catch(() => {});
        const tileRing = document.querySelector(`.js-open-story[data-group-index="${curGroupIdx}"] .story-ring`);
        if (tileRing && curItemIdx === group.items.length - 1) { tileRing.classList.remove('unseen'); tileRing.classList.add('seen'); }
        storyTimer = setTimeout(nextStory, 5000);
    }
    function nextStory() {
        const group = storyGroups[curGroupIdx];
        if (!group) return closeViewer();
        if (curItemIdx + 1 < group.items.length) { curItemIdx++; renderStory(); }
        else if (curGroupIdx + 1 < storyGroups.length) { curGroupIdx++; curItemIdx = 0; renderStory(); }
        else closeViewer();
    }
    function prevStory() {
        if (curItemIdx > 0) { curItemIdx--; renderStory(); }
        else if (curGroupIdx > 0) { curGroupIdx--; curItemIdx = storyGroups[curGroupIdx].items.length - 1; renderStory(); }
    }
    document.getElementById('storyCloseBtn')?.addEventListener('click', closeViewer);
    document.getElementById('storyNextZone')?.addEventListener('click', nextStory);
    document.getElementById('storyPrevZone')?.addEventListener('click', prevStory);
    viewer?.addEventListener('click', (e) => { if (e.target === viewer) closeViewer(); });
    delStoryBtn?.addEventListener('click', async () => {
        const ok = await PulseUI.confirm('Удалить историю', 'Удалить эту историю?', true);
        if (!ok) return;
        const data = await apiPost('stories.php', { action: 'delete', story_id: delStoryBtn.dataset.storyId });
        if (data.ok) window.location.reload();
    });

    // Горячие клавиши для модалок, Lightbox и Stories
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            document.querySelectorAll('.theme-menu').forEach((m) => (m.hidden = true));
            if (lb && !lb.hidden) closeLightbox();
            if (viewer && !viewer.hidden) closeViewer();
            if (storyCreateModal && !storyCreateModal.hidden) storyCreateModal.hidden = true;
        }
        if (lb && !lb.hidden) {
            if (e.key === 'ArrowRight' && lbList.length > 1) { lbIdx = (lbIdx + 1) % lbList.length; renderLightbox(); }
            if (e.key === 'ArrowLeft' && lbList.length > 1) { lbIdx = (lbIdx - 1 + lbList.length) % lbList.length; renderLightbox(); }
        } else if (viewer && !viewer.hidden) {
            if (e.key === 'ArrowRight') nextStory();
            if (e.key === 'ArrowLeft') prevStory();
        }
    });

    // === 9. ЧАТ + ВЛОЖЕНИЯ + ИНДИКАТОР "ПЕЧАТАЕТ..." + ГАЛОЧКИ ПРОЧТЕНИЯ + LIVE SSE ===
    const chatBox = document.getElementById('chatMessages');
    const chatForm = document.getElementById('chatForm');
    const chatInput = document.getElementById('chatInput');
    const chatFileInput = document.getElementById('chatFileInput');
    const chatAttachPreview = document.getElementById('chatAttachPreview');
    const chatAttachName = document.getElementById('chatAttachName');
    const typingEl = document.getElementById('typingIndicator');
    const onlineTextEl = document.getElementById('onlineStatusText');

    function appendMessage(msg, meId) {
        if (!chatBox || chatBox.querySelector(`[data-msg-id="${msg.id}"]`)) return;
        const isMine = Number(msg.sender_id) === Number(meId);
        const isGroup = chatBox.dataset.mode === 'group';
        const senderHtml = (isGroup && !isMine && msg.full_name) ? `<div class="msg-sender-name">${escapeHtml(msg.full_name)}</div>` : '';
        let attachHtml = '';
        if (msg.attachment_url) {
            if (msg.attachment_type === 'image') {
                attachHtml = `<div class="msg-img-wrap"><img src="${msg.attachment_url}" alt="" class="js-lightbox-single" data-src="${msg.attachment_url}"></div>`;
            } else if (msg.attachment_type === 'voice') {
                attachHtml = `<audio controls preload="metadata" class="voice-player" src="${msg.attachment_url}"></audio>`;
            } else {
                attachHtml = `<a href="${msg.attachment_url}" download="${escapeHtml(msg.attachment_name || 'file')}" class="msg-file-link">📎 ${escapeHtml(msg.attachment_name || 'Файл')}</a>`;
            }
        }
        const textHtml = msg.content ? `<div>${escapeHtml(msg.content)}</div>` : '';
        const tickHtml = (!isGroup && isMine) ? `<span class="read-ticks js-read-tick" data-msg-id="${msg.id}">${Number(msg.is_read) ? '✓✓' : '✓'}</span>` : '';
        const row = document.createElement('div');
        row.className = `msg-row ${isMine ? 'mine' : 'theirs'}`;
        row.dataset.msgId = msg.id;
        row.innerHTML = `<div class="msg-bubble">${senderHtml}${attachHtml}${textHtml}<span class="msg-time">${escapeHtml(msg.time_str)}${tickHtml}</span></div>`;
        chatBox.appendChild(row);
        chatBox.dataset.lastId = msg.id;
        chatBox.scrollTop = chatBox.scrollHeight;
    }

    function updateReadTicks(readIds) {
        if (!Array.isArray(readIds)) return;
        readIds.forEach((id) => {
            const el = document.querySelector(`.js-read-tick[data-msg-id="${id}"]`);
            if (el) el.textContent = '✓✓';
        });
    }

    function updateTyping(isTyping) {
        if (!typingEl || !onlineTextEl) return;
        typingEl.hidden = !isTyping;
        onlineTextEl.hidden = isTyping;
    }

    if (chatBox) {
        chatBox.scrollTop = chatBox.scrollHeight;
        const partnerId = chatBox.dataset.partnerId;
        const meId = chatBox.dataset.meId;

        chatFileInput?.addEventListener('change', () => {
            const f = chatFileInput.files?.[0];
            if (f && chatAttachPreview && chatAttachName) {
                chatAttachName.textContent = `📎 ${f.name}`;
                chatAttachPreview.hidden = false;
            }
        });
        document.getElementById('chatAttachClear')?.addEventListener('click', () => {
            if (chatFileInput) chatFileInput.value = '';
            if (chatAttachPreview) chatAttachPreview.hidden = true;
        });

        let lastTypingPing = 0;
        chatInput?.addEventListener('input', () => {
            const now = Date.now();
            if (now - lastTypingPing > 2200) {
                lastTypingPing = now;
                apiPost('typing.php', { partner_id: partnerId }).catch(() => {});
            }
        });

        const isGroupMode = chatBox.dataset.mode === 'group';
        const groupChatId = chatBox.dataset.chatId || '0';

        async function sendChatPayload(content, fileObj) {
            const fd = new FormData();
            if (isGroupMode) {
                fd.append('action', 'send');
                fd.append('chat_id', groupChatId);
            } else {
                fd.append('partner_id', partnerId);
                const repInp = document.getElementById('chatReplyInput');
                if (repInp && repInp.value) { fd.append('reply_to_id', repInp.value); repInp.value = ''; const rb = document.getElementById('chatReplyBar'); if (rb) rb.hidden = true; }
            }
            fd.append('content', content || '');
            if (fileObj) fd.append('attachment', fileObj, fileObj.name || 'voice.webm');
            const endpoint = isGroupMode ? 'group_chat.php' : 'messages.php';
            const data = await apiForm(endpoint, fd);
            if (data.ok && data.message) appendMessage(data.message, meId);
            else PulseUI.toast(data.error || 'Не удалось отправить сообщение', 'error');
        }

        chatForm?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const content = chatInput?.value.trim() || '';
            const fileObj = chatFileInput?.files?.[0] || null;
            if (!content && !fileObj) return;
            if (chatInput) chatInput.value = '';
            if (chatFileInput) chatFileInput.value = '';
            if (chatAttachPreview) chatAttachPreview.hidden = true;
            await sendChatPayload(content, fileObj);
        });

        // Запись голосовых сообщений через MediaRecorder API
        const voiceBtn = document.getElementById('voiceRecordBtn');
        let mediaRecorder = null;
        let audioChunks = [];
        voiceBtn?.addEventListener('click', async () => {
            if (mediaRecorder && mediaRecorder.state === 'recording') {
                mediaRecorder.stop();
                voiceBtn.classList.remove('recording');
                voiceBtn.textContent = '🎙️';
                return;
            }
            if (!navigator.mediaDevices || !window.MediaRecorder) {
                PulseUI.toast('Ваш браузер не поддерживает запись голосовых сообщений', 'error');
                return;
            }
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                const mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : 'audio/ogg';
                mediaRecorder = new MediaRecorder(stream, { mimeType: mime });
                audioChunks = [];
                mediaRecorder.ondataavailable = (ev) => { if (ev.data.size > 0) audioChunks.push(ev.data); };
                mediaRecorder.onstop = async () => {
                    stream.getTracks().forEach((t) => t.stop());
                    const ext = mime.includes('ogg') ? 'ogg' : 'webm';
                    const blob = new Blob(audioChunks, { type: mime });
                    const file = new File([blob], `voice_${Date.now()}.${ext}`, { type: mime });
                    await sendChatPayload('', file);
                };
                mediaRecorder.start();
                voiceBtn.classList.add('recording');
                voiceBtn.textContent = '⏹️';
                PulseUI.toast('Идёт запись голосового... Нажмите ⏹️ для отправки', 'info');
            } catch (_) {
                PulseUI.toast('Нет доступа к микрофону', 'error');
            }
        });
    }

    // Live Server-Sent Events (SSE) для счётчиков, чата, "печатает..." и галочек прочтения
    function updateBadges(badges) {
        const msgBadge = document.getElementById('navMsgBadge');
        const notifBadge = document.getElementById('navNotifBadge');
        const mobMsgDot = document.getElementById('mobMsgDot');
        const mobNotifDot = document.getElementById('mobNotifDot');
        if (msgBadge) { msgBadge.textContent = badges.messages; msgBadge.hidden = badges.messages <= 0; }
        if (notifBadge) { notifBadge.textContent = badges.notifications; notifBadge.hidden = badges.notifications <= 0; }
        if (mobMsgDot) mobMsgDot.hidden = badges.messages <= 0;
        if (mobNotifDot) mobNotifDot.hidden = badges.notifications <= 0;
    }

    if (ME_ID > 0) {
        const rtCfg = REALTIME_CFG || { driver: 'sse' };
        let es = null;
        let ws = null;
        let wsCmdId = 1, signalCursor = null;

        const connectSSE = () => {
            if (!('EventSource' in window)) return;
            if (es) es.close();
            const params = new URLSearchParams();
            if (chatBox) {
                if (chatBox.dataset.mode === 'group') params.set('gc', chatBox.dataset.chatId || '0');
                else params.set('with', chatBox.dataset.partnerId || '0');
                params.set('after', chatBox.dataset.lastId || '0');
            }
            if (signalCursor !== null) params.set('rtc_after', signalCursor);
            es = new EventSource(`${base}/api/sse.php?${params.toString()}`);
            es.addEventListener('badges', (ev) => { try { updateBadges(JSON.parse(ev.data)); } catch (_) {} });
            es.addEventListener('messages', (ev) => {
                try {
                    const d = JSON.parse(ev.data);
                    if (chatBox && Array.isArray(d.messages)) d.messages.forEach((m) => appendMessage(m, chatBox.dataset.meId));
                } catch (_) {}
            });
            es.addEventListener('typing', (ev) => { try { updateTyping(Boolean(JSON.parse(ev.data).typing)); } catch (_) {} });
            es.addEventListener('read_receipts', (ev) => { try { updateReadTicks(JSON.parse(ev.data).read_ids); } catch (_) {} });
            es.addEventListener('cursor', ev => { signalCursor = JSON.parse(ev.data).id; });
            es.addEventListener('webrtc', ev => {
                const signal = JSON.parse(ev.data);
                signalCursor = signal.id;
                window.handleWebRtcSignal?.(signal);
            });
            es.onerror = () => {
                es.close();
                if (!document.hidden) setTimeout(connectSSE, 2500);
            };
        };

        const connectCentrifugo = () => {
            if (!('WebSocket' in window) || !rtCfg.ws_url || !rtCfg.token) return connectSSE();
            if (ws) { try { ws.close(); } catch (_) {} }
            let connected = false;
            try {
                ws = new WebSocket(rtCfg.ws_url);
            } catch (_) {
                return connectSSE();
            }
            const sendCmd = (obj) => {
                if (ws && ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify(Object.assign({ id: wsCmdId++ }, obj)));
            };
            ws.onopen = () => {
                sendCmd({ connect: { token: rtCfg.token } });
            };
            ws.onmessage = (ev) => {
                String(ev.data || '').split('\n').filter(Boolean).forEach((line) => {
                    let msg;
                    try { msg = JSON.parse(line); } catch (_) { return; }
                    if (msg.connect) {
                        connected = true;
                        sendCmd({ subscribe: { channel: `user#${ME_ID}` } });
                        if (chatBox && chatBox.dataset.mode === 'group' && Number(chatBox.dataset.chatId) > 0) {
                            sendCmd({ subscribe: { channel: `gchat#${chatBox.dataset.chatId}` } });
                        }
                    }
                    const pub = msg.push?.pub?.data;
                    if (!pub || !pub.event) return;
                    if (pub.event === 'badges' && pub.payload) updateBadges(pub.payload);
                    if ((pub.event === 'direct_message' || pub.event === 'group_message') && pub.payload && chatBox) {
                        appendMessage(pub.payload, chatBox.dataset.meId);
                    }
                    if (pub.event === 'typing' && pub.payload) updateTyping(Boolean(pub.payload.typing));
                    if (pub.event === 'read_receipts' && pub.payload) updateReadTicks(pub.payload.read_ids);
                    if (pub.event === 'webrtc' && pub.payload) window.handleWebRtcSignal?.(pub.payload);
                });
            };
            ws.onerror = () => {
                if (!connected) connectSSE();
            };
            ws.onclose = () => {
                if (!document.hidden) setTimeout(connected ? connectCentrifugo : connectSSE, 3000);
            };
        };

        const startRealtime = () => {
            if (rtCfg.driver === 'centrifugo' && rtCfg.ws_url && rtCfg.token) connectCentrifugo();
            else connectSSE();
        };

        startRealtime();
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                if (es) es.close();
                if (ws) { try { ws.close(); } catch (_) {} }
            } else {
                startRealtime();
            }
        });
    }

    // === 10. PWA SERVICE WORKER И КНОПКА УСТАНОВКИ ===
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register(`${base}/sw.js`).catch(() => {});
    }
    let deferredPrompt = null;
    const installBtn = document.getElementById('pwaInstallBtn');
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPrompt = e;
        if (installBtn) installBtn.hidden = false;
    });
    installBtn?.addEventListener('click', async () => {
        if (!deferredPrompt) return;
        deferredPrompt.prompt();
        await deferredPrompt.userChoice;
        deferredPrompt = null;
        installBtn.hidden = true;
    });


    // === 11. ВИДЕО В ПОСТЕ, МОДАЛКИ СООБЩЕСТВ/БЕСЕД, WEB PUSH И УДАЛЕНИЕ АККАУНТА ===
    const videoInput = document.getElementById('postVideoInput');
    const videoBadge = document.getElementById('videoFileBadge');
    const videoName = document.getElementById('videoFileName');
    videoInput?.addEventListener('change', () => {
        const f = videoInput.files?.[0];
        if (f && videoBadge && videoName) {
            videoName.textContent = `🎬 ${f.name} (${(f.size / 1048576).toFixed(1)} МБ)`;
            videoBadge.hidden = false;
        }
    });
    document.getElementById('videoFileClear')?.addEventListener('click', () => {
        if (videoInput) videoInput.value = '';
        if (videoBadge) videoBadge.hidden = true;
    });

    const createGroupModal = document.getElementById('createGroupModal');
    document.getElementById('openCreateGroupBtn')?.addEventListener('click', () => { if (createGroupModal) createGroupModal.hidden = false; });
    document.getElementById('closeCreateGroupBtn')?.addEventListener('click', () => { if (createGroupModal) createGroupModal.hidden = true; });
    createGroupModal?.addEventListener('click', (e) => { if (e.target === createGroupModal) createGroupModal.hidden = true; });

    const newGcModal = document.getElementById('newGroupChatModal');
    document.getElementById('openNewGroupChatBtn')?.addEventListener('click', () => { if (newGcModal) newGcModal.hidden = false; });
    document.getElementById('closeNewGroupChatBtn')?.addEventListener('click', () => { if (newGcModal) newGcModal.hidden = true; });
    newGcModal?.addEventListener('click', (e) => { if (e.target === newGcModal) newGcModal.hidden = true; });

    document.getElementById('newGroupChatForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        fd.append('action', 'create');
        const data = await apiForm('group_chat.php', fd);
        if (data.ok && data.redirect) window.location.href = data.redirect;
        else PulseUI.toast(data.error || 'Не удалось создать беседу', 'error');
    });

    // Удаление собственного аккаунта (с проверкой пароля)
    document.getElementById('deleteMyAccountBtn')?.addEventListener('click', async () => {
        const pwd = await PulseUI.prompt(
            'Удаление аккаунта',
            'Это действие необратимо удалит ваш профиль, посты и сообщения. Введите текущий пароль для подтверждения:',
            '',
            'Удалить навсегда'
        );
        if (!pwd) return;
        const data = await apiPost('account.php', { action: 'delete', password: pwd });
        if (data.ok && data.redirect) {
            PulseUI.toast('Аккаунт удалён', 'info');
            setTimeout(() => (window.location.href = data.redirect), 700);
        } else {
            PulseUI.toast(data.error || 'Ошибка удаления', 'error');
        }
    });

    // Web Push подписка (VAPID)
    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = window.atob(base64);
        return Uint8Array.from([...raw].map((ch) => ch.charCodeAt(0)));
    }

    document.getElementById('toggleWebPushBtn')?.addEventListener('click', async () => {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            PulseUI.toast('Браузер не поддерживает Web Push', 'error');
            return;
        }
        const vapidKey = VAPID_KEY || '';
        if (!vapidKey) {
            PulseUI.toast('VAPID-ключи не настроены администратором сервера', 'info');
            return;
        }
        try {
            const perm = await Notification.requestPermission();
            if (perm !== 'granted') {
                PulseUI.toast('Разрешение на уведомления отклонено', 'error');
                return;
            }
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(vapidKey),
            });
            const json = sub.toJSON();
            const res = await apiPost('push_subscribe.php', {
                action: 'subscribe',
                endpoint: json.endpoint || '',
                p256dh: json.keys?.p256dh || '',
                auth: json.keys?.auth || '',
            });
            PulseUI.toast(res.ok ? 'Push-уведомления включены!' : (res.error || 'Ошибка'), res.ok ? 'success' : 'error');
        } catch (_) {
            PulseUI.toast('Не удалось оформить Push-подписку', 'error');
        }
    });



    // === 12. MARKDOWN, СПОЙЛЕРЫ, ОТЛОЖЕННЫЕ ПОСТЫ И ЗАКРЕПЛЕНИЕ ===
    const postStatusSel = document.getElementById('postStatusSelect');
    const scheduleBox = document.getElementById('scheduleBox');
    postStatusSel?.addEventListener('change', () => {
        if (scheduleBox) scheduleBox.hidden = postStatusSel.value !== 'scheduled';
    });

    document.addEventListener('click', async (e) => {
        // Раскрытие спойлера ||text||
        const sp = e.target.closest('.js-spoiler');
        if (sp) { sp.classList.toggle('revealed'); return; }

        // Кнопки Markdown-панели
        const mdBtn = e.target.closest('.js-md-wrap');
        if (mdBtn) {
            const ta = document.getElementById('composerTextarea');
            if (!ta) return;
            const w = mdBtn.dataset.wrap || '**';
            const s = ta.selectionStart, end = ta.selectionEnd;
            const sel = ta.value.slice(s, end) || 'текст';
            ta.value = ta.value.slice(0, s) + w + sel + w + ta.value.slice(end);
            ta.focus();
            ta.setSelectionRange(s + w.length, s + w.length + sel.length);
            return;
        }

        // Закрепить / открепить пост
        const pinBtn = e.target.closest('.js-pin-post');
        if (pinBtn) {
            const data = await apiPost('pin_post.php', { post_id: pinBtn.dataset.postId });
            if (data.ok) {
                PulseUI.toast(data.pinned ? 'Пост закреплён!' : 'Пост откреплён', 'success');
                setTimeout(() => window.location.reload(), 450);
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Ответ на сообщение в чате
        const mReply = e.target.closest('.js-msg-reply');
        if (mReply) {
            const inp = document.getElementById('chatReplyInput');
            const bar = document.getElementById('chatReplyBar');
            const snip = document.getElementById('chatReplySnippet');
            if (inp) inp.value = mReply.dataset.msgId;
            if (snip) snip.textContent = mReply.dataset.snippet || 'Сообщение';
            if (bar) bar.hidden = false;
            document.getElementById('chatInput')?.focus();
            return;
        }

        // Редактирование сообщения
        const mEdit = e.target.closest('.js-msg-edit');
        if (mEdit) {
            const updated = await PulseUI.prompt('Редактировать сообщение', 'Измените текст:', mEdit.dataset.raw || '', 'Сохранить');
            if (updated === null || !updated.trim()) return;
            const data = await apiPost('messages.php', { action: 'edit', message_id: mEdit.dataset.msgId, content: updated.trim() });
            if (data.ok) {
                const row = mEdit.closest('.msg-row');
                const txt = row?.querySelector('.js-msg-text');
                if (txt) txt.innerHTML = data.html;
                mEdit.dataset.raw = data.content;
                PulseUI.toast('Сообщение изменено', 'success');
            } else {
                PulseUI.toast(data.error || 'Ошибка', 'error');
            }
            return;
        }

        // Удаление сообщения
        const mDel = e.target.closest('.js-msg-delete');
        if (mDel) {
            const ok = await PulseUI.confirm('Удалить сообщение', 'Удалить это сообщение для всех?', true);
            if (!ok) return;
            const data = await apiPost('messages.php', { action: 'delete', message_id: mDel.dataset.msgId });
            if (data.ok) {
                const bubble = mDel.closest('.msg-bubble');
                if (bubble) bubble.innerHTML = '<div class="muted small"><em>Сообщение удалено</em></div>';
                PulseUI.toast('Сообщение удалено', 'info');
            }
            return;
        }

        // Реакция на сообщение
        const mRx = e.target.closest('.js-msg-react');
        if (mRx) {
            const data = await apiPost('messages.php', { action: 'react', message_id: mRx.dataset.msgId, emoji: mRx.dataset.emoji });
            if (data.ok) {
                const rxBox = mRx.closest('.msg-bubble')?.querySelector('.js-msg-rx');
                if (rxBox) {
                    const entries = Object.entries(data.reactions || {});
                    rxBox.hidden = entries.length === 0;
                    rxBox.innerHTML = entries.map(([em, cnt]) => `<span>${em} ${cnt}</span>`).join('');
                }
            }
            return;
        }

        // Удаление Passkey в настройках
        const delPk = e.target.closest('.js-delete-passkey');
        if (delPk) {
            const ok = await PulseUI.confirm('Удалить Passkey', 'Удалить этот ключ входа?', true);
            if (!ok) return;
            const data = await apiPost('webauthn.php', { action: 'delete', id: delPk.dataset.id });
            if (data.ok) { delPk.closest('.js-passkey-row')?.remove(); PulseUI.toast('Passkey удалён', 'info'); }
            return;
        }

        // Инициация WebRTC звонка
        const callBtn = e.target.closest('.js-start-call');
        if (callBtn) {
            startWebRtcCall(Number(callBtn.dataset.partnerId), callBtn.dataset.partnerName, callBtn.dataset.video === '1');
        }
    });

    document.getElementById('chatReplyClear')?.addEventListener('click', () => {
        const inp = document.getElementById('chatReplyInput');
        const bar = document.getElementById('chatReplyBar');
        if (inp) inp.value = '';
        if (bar) bar.hidden = true;
    });

    // === 13. PASSKEYS / WEBAUTHN ===
    function b64uToBuf(b64u) {
        const pad = '='.repeat((4 - (b64u.length % 4)) % 4);
        const raw = atob((b64u + pad).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from([...raw].map((c) => c.charCodeAt(0))).buffer;
    }
    function bufToB64u(buf) {
        const bytes = new Uint8Array(buf);
        let str = '';
        bytes.forEach((b) => (str += String.fromCharCode(b)));
        return btoa(str).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    document.getElementById('registerPasskeyBtn')?.addEventListener('click', async () => {
        if (!window.PublicKeyCredential) return PulseUI.toast('Браузер не поддерживает Passkeys (WebAuthn)', 'error');
        const label = await PulseUI.prompt('Новый Passkey', 'Название устройства (например, MacBook Touch ID):', 'Мой Passkey', 'Продолжить');
        if (!label) return;
        try {
            const optData = await apiPost('webauthn.php', {action:'register_options'});
            if (!optData.ok) return PulseUI.toast(optData.error || 'Ошибка', 'error');
            const pub = optData.options;
            pub.challenge = b64uToBuf(pub.challenge);
            pub.user.id = b64uToBuf(pub.user.id);
            const cred = await navigator.credentials.create({ publicKey: pub });
            const ver = await apiPost('webauthn.php', {
                action: 'register_verify',
                credential_id: cred.id,
                public_key: bufToB64u(cred.response.attestationObject),
                client_data: bufToB64u(cred.response.clientDataJSON),
                label,
            });
            PulseUI.toast(ver.ok ? ver.message : (ver.error || 'Ошибка'), ver.ok ? 'success' : 'error');
            if (ver.ok) setTimeout(() => window.location.reload(), 600);
        } catch (_) {
            PulseUI.toast('Регистрация Passkey отменена или недоступна (требуется HTTPS или localhost)', 'error');
        }
    });

    document.getElementById('passkeyLoginBtn')?.addEventListener('click', async () => {
        if (!window.PublicKeyCredential) return PulseUI.toast('Браузер не поддерживает Passkeys', 'error');
        try {
            const optData = await apiPost('webauthn.php', {action:'login_options'});
            if (!optData.ok) return PulseUI.toast(optData.error || 'Ошибка', 'error');
            const pub = optData.options;
            pub.challenge = b64uToBuf(pub.challenge);
            const assertion = await navigator.credentials.get({ publicKey: pub });
            const ver = await apiPost('webauthn.php', {
                action: 'login_verify',
                credential_id: assertion.id,
                signature: bufToB64u(assertion.response.signature),
                auth_data: bufToB64u(assertion.response.authenticatorData),
                handle: bufToB64u(assertion.response.userHandle),
                client_data: bufToB64u(assertion.response.clientDataJSON),
            });
            if (ver.ok && ver.redirect) window.location.href = ver.redirect;
            else PulseUI.toast(ver.error || 'Passkey не распознан', 'error');
        } catch (_) {
            PulseUI.toast('Вход через Passkey отменён', 'info');
        }
    });

    // === 14. WEBRTC АУДИО / ВИДЕОЗВОНКИ ===
    const callModal = document.getElementById('webrtcCallModal');
    const callTitle = document.getElementById('callModalTitle');
    const callStatus = document.getElementById('callStatusBadge');
    const localVideo = document.getElementById('localVideo');
    const remoteVideo = document.getElementById('remoteVideo');
    const acceptCallBtn = document.getElementById('acceptCallBtn');
    const muteCallBtn = document.getElementById('toggleMuteCallBtn');
    const hangupCallBtn = document.getElementById('hangupCallBtn');

    let rtcPc = null;
    let localStream = null;
    let activeCall = null;

    function cleanupCall(sendHangup = false) {
        if (sendHangup && activeCall) {
            apiPost('webrtc.php', { receiver_id: activeCall.partnerId, call_id: activeCall.callId, type: 'hangup', payload: '{}' }).catch(() => {});
        }
        if (rtcPc) { try { rtcPc.close(); } catch (_) {} rtcPc = null; }
        if (localStream) { localStream.getTracks().forEach((t) => t.stop()); localStream = null; }
        if (localVideo) localVideo.srcObject = null;
        if (remoteVideo) remoteVideo.srcObject = null;
        if (callModal) callModal.hidden = true;
        if (acceptCallBtn) acceptCallBtn.hidden = true;
        activeCall = null;
    }

    async function createPeer(partnerId, callId, withVideo) {
        const stream = await navigator.mediaDevices.getUserMedia({audio:true,video:withVideo});
        if (activeCall?.callId !== callId) {
            stream.getTracks().forEach(track=>track.stop());
            throw new Error('Call ended');
        }
        localStream = stream;
        if (localVideo) localVideo.srcObject = localStream;
        rtcPc = new RTCPeerConnection({ iceServers: [{ urls: 'stun:stun.l.google.com:19302' }] });
        localStream.getTracks().forEach((t) => rtcPc.addTrack(t, localStream));
        rtcPc.ontrack = (ev) => {
            if (remoteVideo) remoteVideo.srcObject = ev.streams[0];
            if (callStatus) callStatus.textContent = 'на связи';
        };
        rtcPc.onicecandidate = (ev) => {
            if (ev.candidate && activeCall?.callId === callId) {
                const send = () => apiPost('webrtc.php', {receiver_id: partnerId, call_id: callId, type:'candidate', payload:JSON.stringify(ev.candidate)});
                if (activeCall.sent) send();
                else (activeCall.outgoing ??= []).push(send);
            }
        };
    }

    async function startWebRtcCall(partnerId, partnerName, withVideo) {
        if (!window.RTCPeerConnection || !navigator.mediaDevices) {
            return PulseUI.toast('WebRTC недоступен в этом браузере (требуется HTTPS)', 'error');
        }
        if (activeCall) return;
        const callId = crypto.randomUUID();
        activeCall = { partnerId, callId, withVideo };
        if (callModal) callModal.hidden = false;
        if (callTitle) callTitle.textContent = (withVideo ? '📹 Видеозвонок: ' : '📞 Звонок: ') + partnerName;
        if (callStatus) callStatus.textContent = 'вызов...';
        try {
            await createPeer(partnerId, callId, withVideo);
            const offer = await rtcPc.createOffer();
            await rtcPc.setLocalDescription(offer);
            const sent = await apiPost('webrtc.php', { receiver_id: partnerId, call_id: callId, type: 'offer', payload: JSON.stringify({ sdp: offer, video: withVideo }) });
            if (!sent.ok) throw new Error(sent.error);
            activeCall.sent = true;
            for (const send of activeCall.outgoing || []) send();
            activeCall.outgoing = [];
        } catch (_) {
            PulseUI.toast('Не удалось получить доступ к камере/микрофону', 'error');
            cleanupCall(false);
        }
    }

    async function flushIce(peer, call) {
        for (const raw of call.pendingIce || []) {
            try { await peer.addIceCandidate(JSON.parse(raw)); } catch (_) {}
        }
        call.pendingIce = [];
    }
    window.addEventListener('pagehide', () => cleanupCall(true));
    window.handleWebRtcSignal = async (sig) => {
        if (!sig || !sig.type || !callModal) return;
        if (sig.type === 'offer' && activeCall) return;
        if (sig.type !== 'offer' && (activeCall?.partnerId !== Number(sig.sender_id) || activeCall?.callId !== sig.call_id)) return;
        if (sig.type === 'hangup') {
            PulseUI.toast('Звонок завершён', 'info');
            cleanupCall(false);
            return;
        }
        if (sig.type === 'offer') {
            let data;
            try { data = JSON.parse(sig.payload); } catch (_) { return; }
            activeCall = { partnerId: Number(sig.sender_id), callId: sig.call_id, withVideo: Boolean(data.video), pendingOffer: data.sdp };
            if (callModal) callModal.hidden = false;
            if (callTitle) callTitle.textContent = `📞 Входящий звонок от ${sig.sender_name || 'пользователя'}`;
            if (callStatus) callStatus.textContent = 'входящий вызов';
            if (acceptCallBtn) acceptCallBtn.hidden = false;
            return;
        }
        if (sig.type === 'answer' && rtcPc) {
            try {
                const sdp = JSON.parse(sig.payload);
                await rtcPc.setRemoteDescription(new RTCSessionDescription(sdp));
            await flushIce(rtcPc, activeCall);
                if (callStatus) callStatus.textContent = 'на связи';
            } catch (_) {}
            return;
        }
        if (sig.type === 'candidate') {
            if (!rtcPc?.remoteDescription) {
                const pending = activeCall.pendingIce ??= [];
                if (pending.length < 100) pending.push(sig.payload);
                return;
            }
            try { await rtcPc.addIceCandidate(new RTCIceCandidate(JSON.parse(sig.payload))); } catch (_) {}
        }
    };

    acceptCallBtn?.addEventListener('click', async () => {
        if (!activeCall || !activeCall.pendingOffer) return;
        acceptCallBtn.hidden = true;
        try {
            await createPeer(activeCall.partnerId, activeCall.callId, activeCall.withVideo);
            await rtcPc.setRemoteDescription(new RTCSessionDescription(activeCall.pendingOffer));
            await flushIce(rtcPc, activeCall);
            const answer = await rtcPc.createAnswer();
            await rtcPc.setLocalDescription(answer);
            const sent = await apiPost('webrtc.php', { receiver_id: activeCall.partnerId, call_id: activeCall.callId, type: 'answer', payload: JSON.stringify(answer) });
            if (!sent.ok) throw new Error(sent.error);
            activeCall.sent = true;
            for (const send of activeCall.outgoing || []) send();
            activeCall.outgoing = [];
            if (callStatus) callStatus.textContent = 'на связи';
        } catch (_) {
            PulseUI.toast('Не удалось принять звонок', 'error');
            cleanupCall(true);
        }
    });

    muteCallBtn?.addEventListener('click', () => {
        if (!localStream) return;
        const audioTrack = localStream.getAudioTracks()[0];
        if (!audioTrack) return;
        audioTrack.enabled = !audioTrack.enabled;
        muteCallBtn.textContent = audioTrack.enabled ? '🎙️ Микрофон' : '🔇 Выкл';
    });

    hangupCallBtn?.addEventListener('click', () => cleanupCall(true));

})();
