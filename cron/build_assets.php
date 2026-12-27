<?php
declare(strict_types=1);

// Минификация assets/css/style.css -> style.min.css и assets/js/app.js -> app.min.js
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root = dirname(__DIR__);

$css = file_get_contents($root . '/assets/css/style.css');
if ($css !== false) {
    $minCss = preg_replace('~/\*.*?\*/~s', '', $css);
    $minCss = preg_replace('/\s+/', ' ', (string)$minCss);
    $minCss = preg_replace('/\s*([{};:,>])\s*/', '$1', (string)$minCss);
    $minCss = str_replace(';}', '}', trim((string)$minCss));
    file_put_contents($root . '/assets/css/style.min.css', $minCss);
    echo "Built style.min.css (" . strlen($minCss) . " B)\n";
}

$js = file_get_contents($root . '/assets/js/app.js');
if ($js !== false) {
    // Безопасная очистка однострочных комментариев и лишних отступов
    $lines = [];
    foreach (explode("\n", $js) as $line) {
        $t = trim($line);
        if ($t === '' || str_starts_with($t, '//')) {
            continue;
        }
        $lines[] = $t;
    }
    $minJs = implode("\n", $lines);
    file_put_contents($root . '/assets/js/app.min.js', $minJs);
    echo "Built app.min.js (" . strlen($minJs) . " B)\n";
}
