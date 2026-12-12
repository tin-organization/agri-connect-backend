<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use RuntimeException;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * Safety (BE-1.7.1): `.env` points at the shared Supabase database of the real app, and
     * RefreshDatabase wipes whatever database it runs on. Refuse to continue unless the default
     * connection is an in-memory SQLite database. This runs before any test trait touches the DB.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        $default = $app['config']->get('database.default');
        $connection = $app['config']->get("database.connections.{$default}", []);

        if (($connection['driver'] ?? null) !== 'sqlite'
            || ($connection['database'] ?? null) !== ':memory:'
            || ! empty($connection['url'])) {
            throw new RuntimeException(
                "Tests stopped: the database is not in-memory SQLite (connection '{$default}'). "
                .'Run tests with phpunit.xml (php artisan test), and run `php artisan config:clear` if the config is cached.'
            );
        }

        return $app;
    }
}
