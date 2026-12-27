<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    json_response(['ok' => false, 'error' => 'Неверный запрос'], 403);
}

$lang = ($_POST['lang'] ?? 'ru') === 'en' ? 'en' : 'ru';
$_SESSION['lang'] = $lang;
if ($me = current_user($pdo)) {
    $pdo->prepare('UPDATE users SET lang = ? WHERE id = ?')->execute([$lang, (int)$me['id']]);
}
json_response(['ok' => true, 'lang' => $lang]);
