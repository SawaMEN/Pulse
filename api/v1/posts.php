<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $id = (int)($_GET['id'] ?? 0);
    $me = !empty($_SERVER['HTTP_AUTHORIZATION']) ? require_bearer_auth($pdo) : null;
    $posts = fetch_posts($pdo, $me ? (int)$me['id'] : 0, 'p.id = :id', [':id' => $id], 1, 0, true);
    if (!$posts) {
        json_response(['ok' => false, 'error' => 'Not found'], 404);
    }
    json_response(['ok' => true, 'post' => $posts[0]]);
}

if ($method === 'POST') {
    $me = require_bearer_auth($pdo);
    if (is_user_muted($me)) {
        json_response(['ok' => false, 'error' => 'Account is muted'], 403);
    }
    $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $content = trim((string)($input['content'] ?? ''));
    if ($content === '' || mb_strlen($content, 'UTF-8') > 3000) {
        json_response(['ok' => false, 'error' => 'Content must be 1..3000 chars'], 422);
    }
    if ($bad = contains_banned_words($pdo, $content)) {
        json_response(['ok' => false, 'error' => 'Blocked word: ' . $bad], 422);
    }
    $pdo->prepare("INSERT INTO posts (user_id, content, status, hot_score) VALUES (?, ?, 'published', 0.25)")
        ->execute([$me['id'], $content]);
    $pid = (int)$pdo->lastInsertId();
    sync_post_hashtags($pdo, $pid, $content);
    notify_mentions($pdo, (int)$me['id'], $content, $pid);
    json_response(['ok' => true, 'id' => $pid], 201);
}

if ($method === 'DELETE') {
    $me = require_bearer_auth($pdo);
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT user_id FROM posts WHERE id = ?');
    $st->execute([$id]);
    $owner = $st->fetchColumn();
    if (!$owner || ((int)$owner !== (int)$me['id'] && !is_admin($me))) {
        json_response(['ok' => false, 'error' => 'Forbidden'], 403);
    }
    delete_post_completely($pdo, $id);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'error' => 'Method Not Allowed'], 405);
