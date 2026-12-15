<?php

namespace Tests\Feature\Database;

use PDO;
use Tests\TestCase;

/**
 * Connection options that keep the API fast when the database is far away.
 * Tests run on SQLite, so this reads the `pgsql` settings from config/database.php; it connects to nothing.
 */
class PostgresConnectionOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is not installed.');
        }
    }

    public function test_each_query_takes_one_round_trip(): void
    {
        // pdo_pgsql's "disable prepares" attribute has the same value in every PHP version.
        $this->assertTrue($this->optionsWith(null)[1000] ?? null);
    }

    public function test_connections_are_reused_only_when_turned_on(): void
    {
        $this->assertFalse($this->optionsWith(null)[PDO::ATTR_PERSISTENT]);
        $this->assertFalse($this->optionsWith('false')[PDO::ATTR_PERSISTENT]);
        $this->assertTrue($this->optionsWith('true')[PDO::ATTR_PERSISTENT]);
    }

    /** The pgsql options with DB_PERSISTENT set to $persistent (null: not set), whatever the local .env says. */
    private function optionsWith(?string $persistent): array
    {
        $key = 'DB_PERSISTENT';
        $before = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        $this->setVariable($key, $persistent, $persistent, $persistent ?? false);
        // Loading the file again repeats a PHP 8.5 notice about its MySQL settings.
        set_error_handler(fn () => true, E_DEPRECATED);

        try {
            return (require config_path('database.php'))['connections']['pgsql']['options'] ?? [];
        } finally {
            restore_error_handler();
            $this->setVariable($key, ...$before);
        }
    }

    private function setVariable(string $key, ?string $server, ?string $env, string|false $process): void
    {
        unset($_SERVER[$key], $_ENV[$key]);
        if ($server !== null) {
            $_SERVER[$key] = $server;
        }
        if ($env !== null) {
            $_ENV[$key] = $env;
        }
        putenv($process === false ? $key : "{$key}={$process}");
    }
}
