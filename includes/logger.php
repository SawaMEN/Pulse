<?php
declare(strict_types=1);

function app_log(string $level, string $message, array $context = []): void
{
    $dir = __DIR__ . '/../storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $record = [
        'ts'      => gmdate('c'),
        'level'   => strtoupper($level),
        'message' => $message,
        'ip'      => PHP_SAPI === 'cli' ? 'cli' : (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        'uri'     => PHP_SAPI === 'cli' ? '' : (string)($_SERVER['REQUEST_URI'] ?? ''),
        'context' => $context,
    ];
    @file_put_contents(
        $dir . '/app.log',
        json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}
