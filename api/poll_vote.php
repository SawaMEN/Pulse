<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$me = require_api_post($pdo);
$pollId = (int)($_POST['poll_id'] ?? 0);
$optionId = (int)($_POST['option_id'] ?? 0);

$pStmt = $pdo->prepare('SELECT id, post_id, ends_at FROM polls WHERE id = ?');
$pStmt->execute([$pollId]);
$poll = $pStmt->fetch();
if (!$poll) {
    json_response(['ok' => false, 'error' => 'Опрос не найден'], 404);
}
require_visible_post($pdo, (int)$me['id'], (int)$poll['post_id']);
if (!empty($poll['ends_at']) && strtotime($poll['ends_at']) <= time()) {
    json_response(['ok' => false, 'error' => 'Голосование в этом опросе завершено'], 422);
}

$oChk = $pdo->prepare('SELECT 1 FROM poll_options WHERE id = ? AND poll_id = ?');
$oChk->execute([$optionId, $pollId]);
if (!$oChk->fetchColumn()) {
    json_response(['ok' => false, 'error' => 'Некорректный вариант'], 422);
}

$pdo->prepare(
    'INSERT INTO poll_votes (poll_id, user_id, option_id) VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE option_id = VALUES(option_id)'
)->execute([$pollId, (int)$me['id'], $optionId]);

$optStmt = $pdo->prepare('
    SELECT o.id, o.option_text, COUNT(pv.user_id) AS votes
    FROM poll_options o
    LEFT JOIN poll_votes pv ON pv.option_id = o.id
    WHERE o.poll_id = ?
    GROUP BY o.id, o.option_text, o.sort_order
    ORDER BY o.sort_order ASC, o.id ASC
');
$optStmt->execute([$pollId]);
$options = $optStmt->fetchAll();
$total = array_sum(array_column($options, 'votes'));

$out = array_map(static function (array $o) use ($total, $optionId): array {
    $v = (int)$o['votes'];
    return [
        'id'       => (int)$o['id'],
        'text'     => $o['option_text'],
        'votes'    => $v,
        'pct'      => $total > 0 ? (int)round(($v / $total) * 100) : 0,
        'selected' => ((int)$o['id'] === $optionId),
    ];
}, $options);

json_response(['ok' => true, 'total' => $total, 'options' => $out]);
