<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$me = current_user($pdo);
$viewerId = $me ? (int)$me['id'] : 0;
$postId = (int)($_GET['id'] ?? 0);

$posts = fetch_posts($pdo, $viewerId, 'p.id = :pid', [':pid' => $postId], 1, 0, true, false, 0, false, $viewerId > 0);
$post = $posts[0] ?? null;

$seoMeta = [];
if ($post) {
    $plain = trim(strip_tags(format_post_text((string)$post['content'])));
    $ogImg = !empty($post['media'][0]) ? absolute_url(ltrim(media_url($post['media'][0]), '/')) : null;
    $seoMeta = [
        'type'        => 'article',
        'title'       => $post['full_name'] . ' (@' . $post['username'] . ') — ' . ($config['site_name'] ?? 'Пульс'),
        'description' => $plain !== '' ? mb_strimwidth($plain, 0, 180, '…') : ('Публикация от @' . $post['username']),
        'image'       => $ogImg,
        'url'         => absolute_url(ltrim(post_url($postId), '/')),
        'json_ld'     => [
            '@context'      => 'https://schema.org',
            '@type'         => 'SocialMediaPosting',
            'headline'      => mb_strimwidth($plain ?: 'Публикация', 0, 110, '…'),
            'articleBody'   => $plain,
            'datePublished' => date('c', strtotime($post['created_at'])),
            'author'        => [
                '@type' => 'Person',
                'name'  => $post['full_name'],
                'url'   => absolute_url(ltrim(profile_url($post['username']), '/')),
            ],
            'interactionStatistic' => [
                ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/LikeAction', 'userInteractionCount' => (int)$post['likes_count']],
                ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/CommentAction', 'userInteractionCount' => (int)$post['comments_count']],
            ],
        ],
    ];
}

$pageTitle = $post ? ('Пост от ' . $post['full_name']) : 'Публикация';
require __DIR__ . '/includes/header.php';

if (!$post) {
    http_response_code(404);
    echo '<div class="card empty-state"><h2>' . e(t('post.not_found')) . '</h2><p><a href="' . e(base_url('index.php')) . '">' . e(t('post.back')) . '</a></p></div>';
} else {
    $showAllComments = true;
    echo '<div style="margin-bottom:12px;"><a href="' . e(base_url('index.php')) . '" class="btn btn-ghost btn-sm">' . e(t('post.back')) . '</a></div>';
    require __DIR__ . '/includes/post_card.php';
}

require __DIR__ . '/includes/footer.php';
