<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';

$me = !empty($_SERVER['HTTP_AUTHORIZATION']) ? require_bearer_auth($pdo) : null;
$u = trim((string)($_GET['u'] ?? ($me['username'] ?? '')));
if ($u === '') {
    json_response(['ok' => false, 'error' => 'Username required'], 422);
}

$stmt = $pdo->prepare('SELECT id, username, full_name, bio, avatar, cover_color, is_verified, is_private, created_at FROM users WHERE username = ? AND is_banned = 0 LIMIT 1');
$stmt->execute([$u]);
$profile = $stmt->fetch();
if (!$profile) {
    json_response(['ok' => false, 'error' => 'User not found'], 404);
}

$canView = can_view_profile_content($pdo, $profile, $me);
json_response([
    'ok'       => true,
    'profile'  => $profile,
    'can_view' => $canView,
    'posts'    => $canView ? fetch_posts($pdo, $me ? (int)$me['id'] : 0, 'p.user_id = :uid', [':uid' => (int)$profile['id']], 20, 0, false, false, 0, true) : [],
]);
