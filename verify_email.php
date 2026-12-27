<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$token = trim((string)($_GET['token'] ?? ''));
if ($token === '') {
    flash_set('error', 'Некорректная ссылка подтверждения.');
    redirect('index.php');
}

$stmt = $pdo->prepare('SELECT id FROM users WHERE email_verify_token = ? LIMIT 1');
$stmt->execute([$token]);
$uid = $stmt->fetchColumn();

if ($uid) {
    $pdo->prepare('UPDATE users SET email_verified = 1, email_verify_token = NULL WHERE id = ?')->execute([$uid]);
    flash_set('success', 'Ваш Email успешно подтверждён!');
} else {
    flash_set('error', 'Ссылка подтверждения недействительна или уже использована.');
}

redirect(current_user($pdo) ? 'index.php' : 'login.php');
