<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

$emit = static function (string $loc, ?string $lastmod = null, string $freq = 'daily'): void {
    echo '  <url><loc>' . htmlspecialchars($loc, ENT_XML1, 'UTF-8') . '</loc>';
    if ($lastmod) {
        echo '<lastmod>' . date('Y-m-d', strtotime($lastmod)) . '</lastmod>';
    }
    echo '<changefreq>' . $freq . '</changefreq></url>' . "\n";
};

$emit(absolute_url('index.php'), date('Y-m-d'), 'hourly');
$emit(absolute_url('explore.php'), date('Y-m-d'), 'hourly');
$emit(absolute_url('groups.php'), date('Y-m-d'), 'daily');

foreach ($pdo->query('SELECT username, last_seen FROM users WHERE is_banned = 0 AND is_private = 0 AND is_shadowbanned = 0 ORDER BY id DESC LIMIT 1000') as $u) {
    $emit(absolute_url(ltrim(profile_url($u['username']), '/')), $u['last_seen'], 'weekly');
}
foreach ($pdo->query('SELECT slug, created_at FROM `groups` ORDER BY id DESC LIMIT 500') as $g) {
    $emit(absolute_url(ltrim(group_url($g['slug']), '/')), $g['created_at'], 'daily');
}
foreach ($pdo->query("SELECT p.id, p.created_at FROM posts p JOIN users u ON u.id = p.user_id WHERE p.status = 'published' AND u.is_banned = 0 AND u.is_private = 0 AND u.is_shadowbanned = 0 ORDER BY p.id DESC LIMIT 1000") as $p) {
    $emit(absolute_url(ltrim(post_url((int)$p['id']), '/')), $p['created_at'], 'weekly');
}

echo "</urlset>\n";
