<?php
declare(strict_types=1);

function delete_post_completely(PDO $pdo, int $postId): void
{
    $vStmt = $pdo->prepare('SELECT video_path, video_poster, repost_of_id FROM posts WHERE id = ?');
    $vStmt->execute([$postId]);
    $row = $vStmt->fetch();
    if ($row) {
        delete_uploaded_file($row['video_path'] ?? null);
        delete_uploaded_file($row['video_poster'] ?? null);
    }

    $stmt = $pdo->prepare('SELECT file_path FROM post_media WHERE post_id = ?');
    $stmt->execute([$postId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $fp) {
        delete_uploaded_file($fp);
    }
    $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);

    if (!empty($row['repost_of_id'])) {
        recalc_post_stats($pdo, (int)$row['repost_of_id']);
    }
}

/**
 * Пересчитывает денормализованные счётчики и индексный hot_score для поста.
 */
function recalc_post_stats(PDO $pdo, int $postId): void
{
    if ($postId <= 0) {
        return;
    }
    $pdo->prepare("
        UPDATE posts p
        LEFT JOIN (SELECT repost_of_id, COUNT(*) AS n FROM posts
                   WHERE repost_of_id = ? AND status = 'published' GROUP BY repost_of_id) r
          ON r.repost_of_id = p.id
        SET p.likes_count = (SELECT COUNT(*) FROM likes WHERE post_id = p.id),
            p.comments_count = (SELECT COUNT(*) FROM comments WHERE post_id = p.id),
            p.reposts_count = COALESCE(r.n,0)
        WHERE p.id = ?
    ")->execute([$postId,$postId]);
    $pdo->prepare("UPDATE posts SET hot_score = (likes_count + 2*comments_count + 3*reposts_count + 0.5)
        / POW(GREATEST(0,TIMESTAMPDIFF(HOUR,created_at,NOW())) + 2,1.5) WHERE id = ?")->execute([$postId]);
}

function require_visible_post(PDO $pdo, int $viewer, int $post): void
{
    $q = $pdo->prepare("SELECT 1 FROM posts p JOIN users u ON p.user_id=u.id
        WHERE p.id=? AND p.status='published' AND u.is_banned=0
        AND (u.id=? OR (u.is_shadowbanned=0 AND (u.is_private=0 OR EXISTS
            (SELECT 1 FROM follows WHERE follower_id=? AND following_id=u.id AND status='accepted'))))
        AND NOT EXISTS (SELECT 1 FROM blocks WHERE (blocker_id=? AND blocked_id=u.id)
            OR (blocked_id=? AND blocker_id=u.id))");
    $q->execute([$post,$viewer,$viewer,$viewer,$viewer]);
    if (!$q->fetchColumn()) json_response(['ok'=>false,'error'=>'Запись недоступна'],404);
}

function sync_post_hashtags(PDO $pdo, int $postId, string $content): void
{
    $pdo->prepare('DELETE FROM post_hashtags WHERE post_id = ?')->execute([$postId]);
    if (!preg_match_all('/#([\p{L}\p{N}_]{2,40})/u', $content, $matches)) {
        return;
    }
    $tags = array_unique(array_map(static fn($t) => mb_strtolower($t, 'UTF-8'), $matches[1]));
    $insTag = $pdo->prepare('INSERT IGNORE INTO hashtags (tag) VALUES (?)');
    $selTag = $pdo->prepare('SELECT id FROM hashtags WHERE tag = ?');
    $linkTag = $pdo->prepare('INSERT IGNORE INTO post_hashtags (post_id, hashtag_id) VALUES (?, ?)');

    foreach ($tags as $tag) {
        $insTag->execute([$tag]);
        $selTag->execute([$tag]);
        if ($tagId = (int)$selTag->fetchColumn()) {
            $linkTag->execute([$postId, $tagId]);
        }
    }
    cache_forget('trending_tags_8');
}

function notify_mentions(PDO $pdo, int $actorId, string $content, int $postId): void
{
    if (!preg_match_all('/@([a-zA-Z0-9_]{3,32})/', $content, $matches)) {
        return;
    }
    $names = array_slice(array_unique(array_map('strtolower', $matches[1])), 0, 10);
    if (!$names) {
        return;
    }
    $in = implode(',', array_fill(0, count($names), '?'));
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username IN ({$in}) AND is_banned = 0");
    $stmt->execute($names);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        $uid = (int)$uid;
        if ($uid !== $actorId && !is_blocked_between($pdo, $actorId, $uid)) {
            create_notification($pdo, $uid, $actorId, 'mention', $postId);
        }
    }
}

function render_comment_html(array $cm, int $postId, ?array $viewer, bool $isReply = false): string
{
    $cmId = (int)$cm['id'];
    $avatarSize = $isReply ? 'avatar-xs' : 'avatar-sm';
    $itemClass = $isReply ? 'comment-item reply-item' : 'comment-item';
    $profileHref = e(profile_url($cm['username']));
    $canDelete = $viewer && (((int)$cm['user_id'] === (int)$viewer['id']) || is_admin($viewer));
    $liked = !empty($cm['is_liked']);
    $likesCount = (int)($cm['likes_count'] ?? 0);

    $delBtn = $canDelete
        ? '<button type="button" class="comment-del js-delete-comment" data-comment-id="' . $cmId . '" data-post-id="' . $postId . '" title="Удалить">×</button>'
        : '';
    $replyBtn = (!$isReply && $viewer)
        ? '<button type="button" class="comment-act js-reply-comment" data-post-id="' . $postId . '" data-parent-id="' . $cmId . '" data-author="@' . e($cm['username']) . '">Ответить</button>'
        : '';

    $timeLabel = !empty($cm['created_at']) ? e(time_ago($cm['created_at'])) : 'только что';
    $likeBtnHtml = $viewer
        ? '<button type="button" class="comment-act js-comment-like' . ($liked ? ' liked' : '') . '" data-comment-id="' . $cmId . '"><span>' . ($liked ? '❤️' : '🤍') . '</span><span class="js-cl-cnt">' . $likesCount . '</span></button>'
        : '<span class="comment-act">🤍 ' . $likesCount . '</span>';

    return '<div class="' . $itemClass . '" data-comment-id="' . $cmId . '">'
         . '<a href="' . $profileHref . '">' . render_avatar($cm, $avatarSize) . '</a>'
         . '<div class="comment-bubble">'
         . '<div class="comment-head">'
         . '<a href="' . $profileHref . '" class="comment-author">' . e($cm['full_name']) . render_verified_badge($cm) . '</a>'
         . '<span class="comment-time">' . $timeLabel . '</span>'
         . $delBtn
         . '</div>'
         . '<div class="comment-text">' . format_post_text($cm['content']) . '</div>'
         . '<div class="comment-foot">' . $likeBtnHtml . $replyBtn . '</div></div></div>';
}

/**
 * Выборка постов для авторизованных пользователей И гостей ($viewerId = 0).
 * Использует индексный hot_score без коррелированных подзапросов!
 */
function fetch_posts(
    PDO $pdo,
    int $viewerId,
    string $whereSql = '1=1',
    array $params = [],
    int $limit = 15,
    int $beforeId = 0,
    bool $allComments = false,
    bool $popularOrder = false,
    int $offset = 0,
    bool $pinnedFirst = false,
    bool $includeOwnNonPublished = false
): array {
    $cursorSql = (!$popularOrder && !$pinnedFirst && $beforeId > 0) ? ' AND p.id < :before_id' : '';

    if ($popularOrder) {
        $orderSql = 'ORDER BY p.hot_score DESC, p.id DESC LIMIT :lim OFFSET :off';
    } elseif ($pinnedFirst) {
        $orderSql = 'ORDER BY p.is_pinned DESC, p.id DESC LIMIT :lim OFFSET :off';
    } else {
        $orderSql = 'ORDER BY p.id DESC LIMIT :lim';
    }

    if ($viewerId > 0) {
        $accessSql = "
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                WHERE (b.blocker_id = :blk1 AND b.blocked_id = p.user_id)
                   OR (b.blocker_id = p.user_id AND b.blocked_id = :blk2)
            )
            AND (
                u.is_private = 0
                OR p.user_id = :priv_me
                OR EXISTS (
                    SELECT 1 FROM follows fp
                    WHERE fp.follower_id = :priv_f AND fp.following_id = p.user_id AND fp.status = 'accepted'
                )
            )
            AND (u.is_shadowbanned = 0 OR p.user_id = :sb_me)
        ";
    } else {
        // Гостевой read-only режим: только открытые и не теневые аккаунты
        $accessSql = 'AND u.is_private = 0 AND u.is_shadowbanned = 0';
    }

    $statusSql = $includeOwnNonPublished
        ? "AND (p.status = 'published' OR p.user_id = :st_me)"
        : "AND p.status = 'published'";

    $sql = "
        SELECT
            p.id, p.user_id, p.group_id, p.content, p.video_path, p.video_poster, p.repost_of_id,
            p.is_pinned, p.status, p.published_at, p.likes_count, p.comments_count, p.reposts_count, p.hot_score,
            p.created_at, p.updated_at,
            u.username, u.full_name, u.avatar, u.cover_color, u.role, u.is_verified,
            g.slug AS group_slug, g.name AS group_name, g.type AS group_type
        FROM posts p
        JOIN users u ON u.id = p.user_id
        LEFT JOIN `groups` g ON g.id = p.group_id
        WHERE u.is_banned = 0 {$statusSql} {$accessSql} AND ({$whereSql}) {$cursorSql}
        {$orderSql}
    ";
    $stmt = $pdo->prepare($sql);
    if ($viewerId > 0) {
        $stmt->bindValue(':blk1', $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(':blk2', $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(':priv_me', $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(':priv_f', $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(':sb_me', $viewerId, PDO::PARAM_INT);
    }
    if ($includeOwnNonPublished) {
        $stmt->bindValue(':st_me', $viewerId, PDO::PARAM_INT);
    }
    if (!$popularOrder && !$pinnedFirst && $beforeId > 0) {
        $stmt->bindValue(':before_id', $beforeId, PDO::PARAM_INT);
    }
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    if ($popularOrder || $pinnedFirst) {
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
    }
    $stmt->execute();

    return hydrate_posts_relations($pdo, $stmt->fetchAll(), $viewerId, $allComments);
}

function hydrate_posts_relations(PDO $pdo, array $posts, int $viewerId, bool $allComments = false): array
{
    if (!$posts) {
        return [];
    }

    $postIds = array_map(static fn($p) => (int)$p['id'], $posts);
    $inSql = implode(',', $postIds);

    $reactionsByPost = [];
    foreach ($pdo->query("SELECT post_id, reaction, COUNT(*) AS cnt FROM likes WHERE post_id IN ({$inSql}) GROUP BY post_id, reaction") as $r) {
        $reactionsByPost[(int)$r['post_id']][$r['reaction']] = (int)$r['cnt'];
    }

    $myReactions = [];
    $myBookmarks = [];
    if ($viewerId > 0) {
        $myRxStmt = $pdo->prepare("SELECT post_id, reaction FROM likes WHERE user_id = ? AND post_id IN ({$inSql})");
        $myRxStmt->execute([$viewerId]);
        $myReactions = $myRxStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $myBmStmt = $pdo->prepare("SELECT post_id FROM bookmarks WHERE user_id = ? AND post_id IN ({$inSql})");
        $myBmStmt->execute([$viewerId]);
        $myBookmarks = array_flip(array_map('intval', $myBmStmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    $mediaMap = [];
    foreach ($pdo->query("SELECT post_id, file_path FROM post_media WHERE post_id IN ({$inSql}) ORDER BY sort_order ASC, id ASC") as $row) {
        $mediaMap[(int)$row['post_id']][] = $row['file_path'];
    }

    $pollMap = [];
    $polls = $pdo->query("SELECT id, post_id, question, ends_at FROM polls WHERE post_id IN ({$inSql})")->fetchAll();
    if ($polls) {
        $pollIn = implode(',', array_map(static fn($pl) => (int)$pl['id'], $polls));
        $optionsByPoll = [];
        $optRows = $pdo->query("
            SELECT o.id, o.poll_id, o.option_text, COUNT(pv.user_id) AS votes
            FROM poll_options o
            LEFT JOIN poll_votes pv ON pv.option_id = o.id
            WHERE o.poll_id IN ({$pollIn})
            GROUP BY o.id, o.poll_id, o.option_text, o.sort_order
            ORDER BY o.sort_order ASC, o.id ASC
        ")->fetchAll();
        foreach ($optRows as $o) {
            $optionsByPoll[(int)$o['poll_id']][] = [
                'id'          => (int)$o['id'],
                'option_text' => $o['option_text'],
                'votes'       => (int)$o['votes'],
            ];
        }
        $userVotes = [];
        if ($viewerId > 0) {
            $uvStmt = $pdo->prepare("SELECT poll_id, option_id FROM poll_votes WHERE poll_id IN ({$pollIn}) AND user_id = ?");
            $uvStmt->execute([$viewerId]);
            $userVotes = $uvStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        foreach ($polls as $pl) {
            $pid = (int)$pl['id'];
            $opts = $optionsByPoll[$pid] ?? [];
            $pollMap[(int)$pl['post_id']] = [
                'id'          => $pid,
                'question'    => $pl['question'],
                'ends_at'     => $pl['ends_at'],
                'is_closed'   => !empty($pl['ends_at']) && strtotime($pl['ends_at']) <= time(),
                'options'     => $opts,
                'total_votes' => array_sum(array_column($opts, 'votes')),
                'user_vote'   => isset($userVotes[$pid]) ? (int)$userVotes[$pid] : null,
            ];
        }
    }

    $repostIds = array_values(array_unique(array_filter(array_map(static fn($p) => (int)($p['repost_of_id'] ?? 0), $posts))));
    $repostMap = [];
    if ($repostIds) {
        $rpIn = implode(',', $repostIds);
        $rpMedia = [];
        foreach ($pdo->query("SELECT post_id, file_path FROM post_media WHERE post_id IN ({$rpIn}) ORDER BY sort_order ASC, id ASC") as $rm) {
            $rpMedia[(int)$rm['post_id']] ??= $rm['file_path'];
        }
        $rpRows = $pdo->query("
            SELECT p.id, p.content, p.created_at,
                   u.username, u.full_name, u.avatar, u.cover_color, u.is_verified
            FROM posts p JOIN users u ON u.id = p.user_id
            WHERE p.id IN ({$rpIn}) AND u.is_banned = 0 AND u.is_private=0 AND u.is_shadowbanned=0
              AND NOT EXISTS (SELECT 1 FROM blocks WHERE (blocker_id={$viewerId} AND blocked_id=u.id)
                  OR (blocked_id={$viewerId} AND blocker_id=u.id)) AND p.status = 'published'
        ")->fetchAll();
        foreach ($rpRows as $rp) {
            $rp['first_media'] = $rpMedia[(int)$rp['id']] ?? null;
            $repostMap[(int)$rp['id']] = $rp;
        }
    }

    require_once __DIR__ . '/opengraph.php';
    $urlHashesByPost = [];
    foreach ($posts as $p) {
        if ($u = og_extract_first_url((string)$p['content'])) {
            $urlHashesByPost[(int)$p['id']] = hash('sha256', $u);
        }
    }
    $previewMap = [];
    if ($urlHashesByPost) {
        $hashes = array_values(array_unique($urlHashesByPost));
        $ph = implode(',', array_fill(0, count($hashes), '?'));
        $lpStmt = $pdo->prepare("SELECT url_hash, url, title, description, image, site_name FROM link_previews WHERE url_hash IN ({$ph}) AND title != ''");
        $lpStmt->execute($hashes);
        foreach ($lpStmt->fetchAll() as $lp) {
            $previewMap[$lp['url_hash']] = $lp;
        }
    }

    $rawComments = $pdo->query("
        SELECT c.id, c.post_id, c.parent_id, c.content, c.created_at, c.user_id,
               u.username, u.full_name, u.avatar, u.cover_color, u.is_verified
        FROM comments c JOIN users u ON u.id = c.user_id
        WHERE c.post_id IN ({$inSql}) AND u.is_banned = 0
        ORDER BY c.id ASC
    ")->fetchAll();

    $commentsByPost = [];
    if ($rawComments) {
        $cmIn = implode(',', array_map(static fn($c) => (int)$c['id'], $rawComments));
        $clCounts = $pdo->query("SELECT comment_id, COUNT(*) FROM comment_likes WHERE comment_id IN ({$cmIn}) GROUP BY comment_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $myCl = [];
        if ($viewerId > 0) {
            $myClStmt = $pdo->prepare("SELECT comment_id FROM comment_likes WHERE user_id = ? AND comment_id IN ({$cmIn})");
            $myClStmt->execute([$viewerId]);
            $myCl = array_flip(array_map('intval', $myClStmt->fetchAll(PDO::FETCH_COLUMN)));
        }

        foreach ($rawComments as $c) {
            $cid = (int)$c['id'];
            $c['likes_count'] = (int)($clCounts[$cid] ?? 0);
            $c['is_liked'] = isset($myCl[$cid]);
            $commentsByPost[(int)$c['post_id']][] = $c;
        }
    }

    foreach ($posts as &$post) {
        $pid = (int)$post['id'];
        $post['reactions'] = $reactionsByPost[$pid] ?? [];
        $post['user_reaction'] = $myReactions[$pid] ?? null;
        $post['is_liked'] = $post['user_reaction'] !== null;
        $post['is_bookmarked'] = isset($myBookmarks[$pid]);
        $post['media'] = $mediaMap[$pid] ?? [];
        $post['poll'] = $pollMap[$pid] ?? null;
        $post['repost_origin'] = !empty($post['repost_of_id']) ? ($repostMap[(int)$post['repost_of_id']] ?? null) : null;
        $post['link_preview'] = isset($urlHashesByPost[$pid]) ? ($previewMap[$urlHashesByPost[$pid]] ?? null) : null;

        $roots = [];
        $replies = [];
        foreach ($commentsByPost[$pid] ?? [] as $cm) {
            if (!empty($cm['parent_id'])) {
                $replies[(int)$cm['parent_id']][] = $cm;
            } else {
                $roots[] = $cm;
            }
        }
        if (!$allComments && count($roots) > 3) {
            $roots = array_slice($roots, -3);
        }
        foreach ($roots as &$rt) {
            $rt['replies'] = $replies[(int)$rt['id']] ?? [];
        }
        unset($rt);
        $post['comments'] = $roots;
    }
    unset($post);

    return $posts;
}

function fetch_active_stories_grouped(PDO $pdo, int $viewerId): array
{
    if ($viewerId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare("
        SELECT
            s.id, s.user_id, s.image_path, s.video_path, s.caption, s.bg_style, s.created_at,
            u.username, u.full_name, u.avatar, u.cover_color,
            COUNT(sv.user_id) AS views_count,
            MAX(CASE WHEN sv.user_id = :v1 THEN 1 ELSE 0 END) AS is_viewed
        FROM stories s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN story_views sv ON sv.story_id = s.id
        WHERE s.expires_at > NOW()
          AND u.is_banned = 0
          AND (u.is_shadowbanned = 0 OR s.user_id = :sb)
          AND NOT EXISTS (
              SELECT 1 FROM blocks b
              WHERE (b.blocker_id = :b1 AND b.blocked_id = s.user_id)
                 OR (b.blocker_id = s.user_id AND b.blocked_id = :b2)
          )
          AND (u.is_private = 0 OR s.user_id = :pm OR EXISTS (SELECT 1 FROM follows f WHERE f.follower_id = :pf AND f.following_id = s.user_id AND f.status = 'accepted'))
        GROUP BY s.id, s.user_id, s.image_path, s.video_path, s.caption, s.bg_style, s.created_at, u.username, u.full_name, u.avatar, u.cover_color
        ORDER BY (s.user_id = :v2) DESC, s.id ASC
    ");
    $stmt->execute([
        ':v1' => $viewerId, ':v2' => $viewerId, ':sb' => $viewerId,
        ':b1' => $viewerId, ':b2' => $viewerId,
        ':pm' => $viewerId, ':pf' => $viewerId,
    ]);

    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        $uid = (int)$row['user_id'];
        if (!isset($grouped[$uid])) {
            $grouped[$uid] = [
                'user_id'     => $uid,
                'username'    => $row['username'],
                'profile_url' => profile_url($row['username']),
                'full_name'   => $row['full_name'],
                'avatar'      => $row['avatar'] ? media_url($row['avatar']) : null,
                'cover_color' => $row['cover_color'],
                'initials'    => user_initials($row['full_name']),
                'has_unseen'  => false,
                'items'       => [],
            ];
        }
        $isViewed = !empty($row['is_viewed']);
        if (!$isViewed && $uid !== $viewerId) {
            $grouped[$uid]['has_unseen'] = true;
        }
        $grouped[$uid]['items'][] = [
            'id'          => (int)$row['id'],
            'user_id'     => $uid,
            'image_url'   => $row['image_path'] ? media_url($row['image_path']) : null,
            'video_url'   => $row['video_path'] ? media_url($row['video_path']) : null,
            'caption'     => $row['caption'],
            'bg_style'    => $row['bg_style'],
            'time_ago'    => time_ago($row['created_at']),
            'views_count' => (int)$row['views_count'],
            'is_viewed'   => $isViewed,
        ];
    }

    return array_values($grouped);
}

function get_trending_tags(PDO $pdo, int $limit = 8): array
{
    return cache_remember('trending_tags_' . $limit, 45, static function () use ($pdo, $limit): array {
        $stmt = $pdo->prepare("
            SELECT h.tag, COUNT(ph.post_id) AS cnt
            FROM post_hashtags ph
            JOIN hashtags h ON h.id = ph.hashtag_id
            JOIN posts p ON p.id = ph.post_id
            JOIN users u ON u.id = p.user_id
            WHERE u.is_banned = 0 AND u.is_private = 0 AND u.is_shadowbanned = 0 AND p.status = 'published'
            GROUP BY h.id, h.tag
            ORDER BY cnt DESC, h.id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    });
}

function get_suggested_users(PDO $pdo, int $viewerId, int $limit = 5): array
{
    return cache_remember("suggested_u{$viewerId}_{$limit}", 30, static function () use ($pdo, $viewerId, $limit): array {
        $stmt = $pdo->prepare("
            SELECT u.id, u.username, u.full_name, u.avatar, u.cover_color, u.bio, u.is_verified, u.is_private
            FROM users u
            WHERE u.id != ?
              AND u.is_banned = 0 AND u.is_shadowbanned = 0
              AND NOT EXISTS (SELECT 1 FROM follows f WHERE f.follower_id = ? AND f.following_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?))
            ORDER BY u.is_verified DESC, u.id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(2, $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(3, $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(4, $viewerId, PDO::PARAM_INT);
        $stmt->bindValue(5, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    });
}
