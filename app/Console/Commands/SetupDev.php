<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * One command to get a working local copy (Windows, macOS or Linux):
 * .env, app key, database, migrations, demo data, API keys, storage folders,
 * and optionally the separate database the feature tests use.
 *
 *   composer install
 *   php artisan pos:setup --db-user=root --db-pass=secret --demo --test-db
 *
 * Safe to run again: it only creates what is missing, except --fresh, which
 * rebuilds the development database from scratch.
 */
class SetupDev extends Command
{
    protected $signature = 'pos:setup
        {--db-host=127.0.0.1 : MySQL host}
        {--db-port=3306 : MySQL port}
        {--db-name=pos : Database for the app}
        {--db-user= : MySQL user (asked if missing)}
        {--db-pass= : MySQL password}
        {--demo : Load the demo businesses (login admin / 123456)}
        {--test-db : Also create and seed pos_testing for vendor/bin/phpunit}
        {--fresh : Drop and rebuild the app database (destroys its data)}
        {--force : Run even though .env says APP_ENV=production}';

    protected $description = 'Set up a local development copy: .env, database, demo data, test database';

    /** @var array the DB_* settings, passed to every sub-command */
    private $db = [];

    public function handle()
    {
        // a copy of .env.example says production too, but has no key yet
        if ($this->readEnv('APP_ENV') === 'production' && $this->readEnv('APP_KEY') && ! $this->option('force')) {
            $this->error('This .env is a configured production install: pos:setup is for development copies (--force to run anyway).');

            return 1;
        }

        $this->step('Storage folders');
        foreach (['storage/app/public', 'storage/app/backups', 'storage/app/documents', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
            if (! is_dir(base_path($dir))) {
                mkdir(base_path($dir), 0775, true);
            }
        }

        $this->step('.env');
        $db = [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $this->option('db-host'),
            'DB_PORT' => $this->option('db-port'),
            'DB_DATABASE' => $this->option('db-name'),
            'DB_USERNAME' => $this->option('db-user') ?? env('DB_USERNAME') ?: $this->ask('MySQL user', 'root'),
            'DB_PASSWORD' => $this->option('db-pass') ?? (env('DB_USERNAME') ? env('DB_PASSWORD') : $this->secret('MySQL password (empty for none)')),
        ];
        $this->db = $db;
        $env = ['APP_ENV' => 'local', 'APP_DEBUG' => 'true', 'APP_URL' => 'http://127.0.0.1:8000'];
        // the demo login also gets the installation-admin pages (backup, modules)
        if ($this->option('demo') && ! $this->readEnv('ADMINISTRATOR_USERNAMES')) {
            $env['ADMINISTRATOR_USERNAMES'] = 'admin';
        }
        $this->writeEnv(array_merge($db, $env));

        $this->step('Database');
        $this->createDatabase($db, $db['DB_DATABASE']);

        if (! $this->readEnv('APP_KEY')) {
            $this->artisan(['key:generate', '--force']);
        }

        $this->artisan($this->option('fresh') ? ['migrate:fresh', '--force'] : ['migrate', '--force']);
        $this->seed($db['DB_DATABASE'], $this->option('demo'));

        $this->step('API (Passport) keys');
        if (! file_exists(storage_path('oauth-private.key'))) {
            $this->artisan(['passport:keys']);
        } elseif (DIRECTORY_SEPARATOR === '/') {
            // Passport 13 refuses a private key other users can read
            chmod(storage_path('oauth-private.key'), 0600);
        }

        if ($this->option('test-db')) {
            $this->step('Test database pos_testing');
            $this->createDatabase($db, 'pos_testing', true);
            $this->artisan(['migrate', '--force'], ['DB_DATABASE' => 'pos_testing']);
            $this->seed('pos_testing', true);
        }

        $this->newLine();
        $this->info('Done. Start it with:  php artisan serve');
        if ($this->option('demo')) {
            $this->line('Log in as admin / 123456.');
        }
        if ($this->option('test-db')) {
            $this->line('Run the tests with:  vendor/bin/phpunit');
        }

        return 0;
    }

    /** Seed only what is not there yet, so running the command again is harmless. */
    private function seed(string $database, bool $demo)
    {
        $env = ['DB_DATABASE' => $database];
        if (! $this->hasRows($database, 'currencies')) {
            $this->artisan(['db:seed', '--force'], $env);
        } else {
            $this->line("Base data already in `$database`.");
        }
        if ($demo && ! $this->hasRows($database, 'business')) {
            $this->artisan(['db:seed', '--class=DummyBusinessSeeder', '--force'], $env);
        } elseif ($demo) {
            $this->line("`$database` already has businesses: demo data not loaded.");
        }
    }

    private function hasRows(string $database, string $table): bool
    {
        return (bool) $this->pdo()->query("SELECT EXISTS(SELECT 1 FROM `$database`.`$table`)")->fetchColumn();
    }

    private function step($title)
    {
        $this->newLine();
        $this->line("<options=bold>» $title</>");
    }

    /** Run an artisan command in a new process, so it reads the .env just written. */
    private function artisan(array $args, array $env = [])
    {
        // pass the settings explicitly: this process loaded the old .env into its
        // environment, which the child would otherwise inherit and prefer
        $env = array_merge($this->db, ['APP_ENV' => 'local'], $env);
        $process = new Process(array_merge([PHP_BINARY, base_path('artisan')], $args, ['--no-interaction']), base_path(), $env, null, 1800);
        $process->run(function ($type, $out) {
            $this->getOutput()->write($out);
        });
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('php artisan '.implode(' ', $args).' failed.');
        }
    }

    private function pdo(): \PDO
    {
        static $pdo;
        $db = $this->db;
        try {
            return $pdo = $pdo ?? new \PDO("mysql:host={$db['DB_HOST']};port={$db['DB_PORT']}", $db['DB_USERNAME'], $db['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            throw new \RuntimeException("Cannot connect to MySQL at {$db['DB_HOST']}:{$db['DB_PORT']} as {$db['DB_USERNAME']}: ".$e->getMessage());
        }
    }

    private function createDatabase(array $db, string $name, bool $recreate = false)
    {
        $pdo = $this->pdo();
        $exists = $pdo->query('SHOW DATABASES LIKE '.$pdo->quote($name))->fetchColumn() !== false;
        try {
            if ($exists && $recreate) {
                $pdo->exec("DROP DATABASE `$name`");
            }
            if (! $exists || $recreate) {
                $pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
        } catch (\PDOException $e) {
            throw new \RuntimeException("MySQL user {$db['DB_USERNAME']} cannot create or drop database `$name`. Create it yourself, or run as a user that can (e.g. --db-user=root). ".$e->getMessage());
        }
        $this->line("Database `$name` ready.");
    }

    private function readEnv($key)
    {
        $path = base_path('.env');
        if (! file_exists($path) || ! preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', file_get_contents($path), $m)) {
            return null;
        }

        return trim($m[1], " \"'\r");
    }

    /** Create .env from .env.example if needed, then set the given keys. */
    private function writeEnv(array $values)
    {
        $path = base_path('.env');
        if (! file_exists($path)) {
            copy(base_path('.env.example'), $path);
            $this->line('Created .env from .env.example.');
        }

        $content = file_get_contents($path);
        foreach ($values as $key => $value) {
            $value = (string) $value;
            if ($value !== '' && preg_match('/[\s#"\'=$]/', $value)) {
                $value = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
            }
            $line = $key.'='.$value;
            $content = preg_match('/^'.preg_quote($key, '/').'=.*$/m', $content)
                ? preg_replace('/^'.preg_quote($key, '/').'=.*$/m', str_replace('$', '\\$', $line), $content)
                : rtrim($content)."\n".$line."\n";
        }
        file_put_contents($path, $content);
        $this->line('Wrote '.implode(', ', array_keys($values)).'.');
    }
}
