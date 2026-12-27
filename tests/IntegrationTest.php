<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class IntegrationTest extends TestCase
{
    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('PULSE_TEST_DB_HOST');
        if (!$host) {
            return;
        }
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, getenv('PULSE_TEST_DB_PORT') ?: '3306', getenv('PULSE_TEST_DB_NAME') ?: 'pulse_test');
        self::$pdo = new PDO($dsn, getenv('PULSE_TEST_DB_USER') ?: 'root', getenv('PULSE_TEST_DB_PASS') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $sql = (string)file_get_contents(__DIR__ . '/../database.sql');
        $clean = (string)preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $clean))) as $st) {
            if ($st !== '') {
                self::$pdo->exec($st);
            }
        }
    }

    public function testSchemaPrivacyHotScoreAndFilters(): void
    {
        if (!self::$pdo) {
            $this->markTestSkipped('Set PULSE_TEST_DB_HOST to run MySQL integration tests.');
        }
        $pdo = self::$pdo;

        // Проверяем наличие всех 39 таблиц
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertGreaterThanOrEqual(39, count($tables));

        // Создаём 2 пользователей: открытый и закрытый
        $pdo->exec("DELETE FROM users WHERE username IN ('it_alice', 'it_bob')");
        $pdo->prepare("INSERT INTO users (username, email, password_hash, full_name, is_private) VALUES ('it_alice', 'alice@test.local', 'h', 'Alice', 0), ('it_bob', 'bob@test.local', 'h', 'Bob', 1)")->execute();
        $aliceId = (int)$pdo->query("SELECT id FROM users WHERE username = 'it_alice'")->fetchColumn();
        $bobId = (int)$pdo->query("SELECT id FROM users WHERE username = 'it_bob'")->fetchColumn();

        // Пост от Алисы + лайк от Боба -> проверяем денормализацию hot_score
        $pdo->prepare("INSERT INTO posts (user_id, content, status) VALUES (?, 'Hello #pulse **world**', 'published')")->execute([$aliceId]);
        $postId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO likes (user_id, post_id, reaction) VALUES (?, ?, 'fire')")->execute([$bobId, $postId]);

        require_once __DIR__ . '/../includes/feed.php';
        recalc_post_stats($pdo, $postId);

        $row = $pdo->query("SELECT likes_count, hot_score FROM posts WHERE id = {$postId}")->fetch();
        $this->assertSame(1, (int)$row['likes_count']);
        $this->assertGreaterThan(0.0, (float)$row['hot_score']);

        // Проверяем гостевую выборку: пост открытой Алисы виден, а закрытого Боба скрыт
        $pdo->prepare("INSERT INTO posts (user_id, content, status) VALUES (?, 'Secret Bob post', 'published')")->execute([$bobId]);
        $guestPosts = fetch_posts($pdo, 0, '1=1', [], 20);
        $ids = array_column($guestPosts, 'id');
        $this->assertContains($postId, array_map('intval', $ids));
        foreach ($guestPosts as $gp) {
            $this->assertNotSame($bobId, (int)$gp['user_id']);
        }
    }
}
