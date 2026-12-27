<?php
declare(strict_types=1);

$configPath = __DIR__ . '/config/config.php';
$currentConfig = file_exists($configPath) ? (require $configPath) : [];

if (!empty($currentConfig['installed']) || (getenv('PULSE_DB_HOST') !== false && getenv('PULSE_DB_HOST') !== '')) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><title>Установка завершена</title></head>'
       . '<body style="font-family:sans-serif;max-width:520px;margin:60px auto;padding:24px;">'
       . '<h2>Социальная сеть «Пульс» уже установлена</h2>'
       . '<p>В целях безопасности удалите файл <code>install.php</code> с сервера.</p>'
       . '<p><a href="index.php">Перейти на сайт →</a></p></body></html>';
    exit;
}

$error = '';
$success = false;
$form = [
    'db_host'     => $_POST['db_host'] ?? '127.0.0.1',
    'db_port'     => $_POST['db_port'] ?? '3306',
    'db_name'     => $_POST['db_name'] ?? 'pulse_social',
    'db_user'     => $_POST['db_user'] ?? 'root',
    'db_pass'     => $_POST['db_pass'] ?? '',
    'site_name'   => $_POST['site_name'] ?? 'Пульс',
    'pretty_urls' => !empty($_POST['pretty_urls']),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $dsnNoDb = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $form['db_host'], $form['db_port']);
        $pdo = new PDO($dsnNoDb, $form['db_user'], $form['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $safeDbName = preg_replace('/[^a-zA-Z0-9_]/', '', $form['db_name']);
        if ($safeDbName === '') {
            throw new RuntimeException('Некорректное имя базы данных.');
        }

        try {
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            // На shared-хостинге БД создаётся заранее
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $form['db_host'], $form['db_port'], $safeDbName);
        $pdo = new PDO($dsn, $form['db_user'], $form['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $sql = file_get_contents(__DIR__ . '/database.sql');
        if ($sql === false) {
            throw new RuntimeException('Файл database.sql не найден.');
        }
        $sqlClean = preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', (string)$sqlClean))) as $statement) {
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }

        $cfgArray = [
            'db_host'            => $form['db_host'],
            'db_port'            => $form['db_port'],
            'db_name'            => $safeDbName,
            'db_user'            => $form['db_user'],
            'db_pass'            => $form['db_pass'],
            'site_name'          => trim($form['site_name']) ?: 'Пульс',
            'site_url'           => '',
            'pretty_urls'        => $form['pretty_urls'],
            'app_key'            => bin2hex(random_bytes(24)),
            'metrics_token'      => '',
            'mail_driver'        => 'log',
            'smtp_host'          => '',
            'smtp_port'          => 587,
            'smtp_secure'        => 'tls',
            'smtp_user'          => '',
            'smtp_pass'          => '',
            'mail_from'          => 'noreply@pulse.local',
            'queue_driver'       => 'sync',
            'cache_driver'       => 'file',
            'redis_host'         => '127.0.0.1',
            'redis_port'         => 6379,
            'redis_pass'         => '',
            'storage_driver'     => 'local',
            'media_send_mode'    => 'php',
            's3_endpoint'        => '',
            's3_region'          => 'us-east-1',
            's3_bucket'          => '',
            's3_key'             => '',
            's3_secret'          => '',
            's3_public_url'      => '',
            'realtime_driver'    => 'sse',
            'centrifugo_api_url' => 'http://centrifugo:8000/api',
            'centrifugo_ws_url'  => '',
            'centrifugo_api_key' => '',
            'centrifugo_secret'  => '',
            'vapid_public_key'   => '',
            'vapid_private_key'  => '',
            'vapid_subject'      => 'mailto:admin@pulse.local',
            'oauth_google_id'    => '',
            'oauth_google_secret'=> '',
            'oauth_github_id'    => '',
            'oauth_github_secret'=> '',
            'oauth_vk_id'        => '',
            'oauth_vk_secret'    => '',
            'oauth_telegram_bot' => '',
            'oauth_telegram_token'=> '',
            'installed'          => true,
        ];
        $phpCode = "<?php\nreturn " . var_export($cfgArray, true) . ";\n";
        if (file_put_contents($configPath, $phpCode) === false) {
            throw new RuntimeException('Не удалось записать config/config.php. Выдайте права на запись (chmod 666) для config/config.php.');
        }

        $success = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Установка — Пульс</title>
    <link rel="stylesheet" href="assets/css/style.min.css">
</head>
<body>
<div class="auth-wrapper">
    <div class="card auth-card" style="max-width:480px;">
        <div class="auth-logo"><span class="brand-dot">●</span> Установка «Пульс»</div>
        <?php if ($success): ?>
            <h1>Установка завершена!</h1>
            <div class="alert alert-success">База данных подключена, все 39 таблиц созданы, настройки сохранены в <code>config/config.php</code>.</div>
            <div class="alert alert-error"><strong>Важно:</strong> удалите файл <code>install.php</code> с сервера перед публикацией сайта.</div>
            <a href="register.php" class="btn btn-primary btn-block">Создать первый аккаунт (админ) →</a>
        <?php else: ?>
            <h1>Подключение базы данных</h1>
            <p class="muted">Укажите данные вашей MySQL 8.0+ / MariaDB 10.4+ базы данных. Все 39 таблиц создадутся автоматически.</p>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="post" class="form-stack">
                <div class="field"><label>Название соцсети</label><input type="text" name="site_name" value="<?= htmlspecialchars($form['site_name'], ENT_QUOTES, 'UTF-8') ?>" required></div>
                <div class="field"><label>Хост MySQL</label><input type="text" name="db_host" value="<?= htmlspecialchars($form['db_host'], ENT_QUOTES, 'UTF-8') ?>" required></div>
                <div class="field"><label>Порт</label><input type="text" name="db_port" value="<?= htmlspecialchars($form['db_port'], ENT_QUOTES, 'UTF-8') ?>" required></div>
                <div class="field"><label>Имя базы данных</label><input type="text" name="db_name" value="<?= htmlspecialchars($form['db_name'], ENT_QUOTES, 'UTF-8') ?>" required></div>
                <div class="field"><label>Пользователь БД</label><input type="text" name="db_user" value="<?= htmlspecialchars($form['db_user'], ENT_QUOTES, 'UTF-8') ?>" required></div>
                <div class="field"><label>Пароль БД</label><input type="password" name="db_pass" value="<?= htmlspecialchars($form['db_pass'], ENT_QUOTES, 'UTF-8') ?>"></div>
                <label class="checkbox-row">
                    <input type="checkbox" name="pretty_urls" value="1" <?= $form['pretty_urls'] ? 'checked' : '' ?>>
                    <span>Включить красивые URL (<code>/@username</code>, <code>/post/123</code>, <code>/g/slug</code>) — требует Apache <code>mod_rewrite</code> или Nginx</span>
                </label>
                <button type="submit" class="btn btn-primary btn-block">Установить и создать таблицы</button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
