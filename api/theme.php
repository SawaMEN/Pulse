<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    json_response(['ok' => false, 'error' => 'Неверный запрос'], 403);
}

$theme = sanitize_theme((string)($_POST['theme'] ?? 'default'));
if ($me = current_user($pdo)) {
    $pdo->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, (int)$me['id']]);
}
json_response(['ok' => true, 'theme' => $theme]);
