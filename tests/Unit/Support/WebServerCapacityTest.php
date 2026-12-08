<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PDO;
use Tests\TestCase;

/**
 * What keeps the web service up and quick on a small instance.
 *
 * The API runs on 512 MB. FrankenPHP's default is two PHP threads per CPU the
 * host reports, not per CPU the instance is given, and each request may use up
 * to the PHP memory limit; a burst of requests could take more memory than the
 * instance has, and the platform answers 502 while it restarts. The thread
 * count is set, not left to the host.
 *
 * The database is not next door: opening a connection costs over a second on
 * every request. A connection kept per PHP thread is opened once.
 */
class WebServerCapacityTest extends TestCase
{
    /**
     * These tests read files and configuration only. The unit suite runs
     * before any test has migrated the database, so there are no tables to
     * seed reference data into.
     */
    protected function seedReferenceData(): void {}

    public function test_the_web_server_sets_its_own_thread_count(): void
    {
        $caddyfile = (string) file_get_contents(base_path('docker/Caddyfile'));

        $this->assertMatchesRegularExpression('/frankenphp\s*\{[^}]*num_threads\s+\{\$PHP_THREADS:\d+\}/s', $caddyfile);
    }

    public function test_database_connections_are_kept_when_asked(): void
    {
        $this->assertTrue($this->pgsqlOptions('true')[PDO::ATTR_PERSISTENT] ?? false);
    }

    public function test_they_are_opened_per_request_otherwise(): void
    {
        $this->assertFalse($this->pgsqlOptions(null)[PDO::ATTR_PERSISTENT] ?? false);
    }

    public function test_the_image_keeps_them_by_default(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertMatchesRegularExpression('/^ENV\s.*DB_PERSISTENT=true/m', $dockerfile);
    }

    /** @return array<int, mixed> */
    private function pgsqlOptions(?string $value): array
    {
        $previous = getenv('DB_PERSISTENT');
        $value === null ? putenv('DB_PERSISTENT') : putenv("DB_PERSISTENT={$value}");
        unset($_ENV['DB_PERSISTENT'], $_SERVER['DB_PERSISTENT']);

        try {
            $config = require base_path('config/database.php');

            return $config['connections']['pgsql']['options'] ?? [];
        } finally {
            $previous === false ? putenv('DB_PERSISTENT') : putenv("DB_PERSISTENT={$previous}");
        }
    }
}
