<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database;
use App\Database\MigrationRunner;
use App\Settings;
use Illuminate\Database\Capsule\Manager as Db;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Base class for MySQL-backed integration tests (spec 035).
 *
 * These tests write real rows, so they must never touch the database an operator or
 * developer actually uses. Two guards enforce that, and the safe outcome is the default:
 *
 *  - MYSQL_DATABASE_TEST unset  -> every test is SKIPPED. Running `vendor/bin/phpunit`
 *    with no extra configuration therefore behaves exactly as it did before this suite.
 *  - MYSQL_DATABASE_TEST equal to MYSQL_DATABASE -> the test FAILS loudly. A
 *    misconfiguration that would destroy real data must not be silently tolerated.
 */
abstract class IntegrationTestCase extends TestCase
{
    /** Schema is built once per process, not per test — see spec 035's runtime note. */
    private static bool $schemaReady = false;

    /** Tables cleared between tests. Order matters: children before parents (FKs). */
    private const VOLATILE_TABLES = [
        'order_payments', // spec 092
        'order_item_components',
        'order_items',
        'orders',
        'order_number_counters',
        'jobs',
        'events',
        'audit_log',
        'users',
        'login_attempts', // spec 053 — otherwise one test's failed logins block the next
    ];

    /** The live database name, captured before setUp() redirects the app at the test one. */
    private ?string $previousDatabase = null;

    protected function setUp(): void
    {
        $testDatabase = self::envValue('MYSQL_DATABASE_TEST');
        $liveDatabase = self::envValue('MYSQL_DATABASE') ?? 'restaurant';

        if ($testDatabase === null || $testDatabase === '') {
            $this->markTestSkipped(
                'Integration tests need a dedicated database. Set MYSQL_DATABASE_TEST '
                . '(e.g. restaurant_test) to a database that is NOT MYSQL_DATABASE.'
            );
        }

        if ($testDatabase === $liveDatabase) {
            $this->fail(sprintf(
                'MYSQL_DATABASE_TEST ("%s") is the same database as MYSQL_DATABASE. '
                . 'Refusing to run: these tests delete rows, and that would destroy real data.',
                $testDatabase
            ));
        }

        // Point the whole application — Settings, Database::boot(), the Slim app — at the
        // test database for the duration of this test, and put it back afterwards so the
        // Smoke suite keeps reading what it expects.
        $this->previousDatabase = $_ENV['MYSQL_DATABASE'] ?? null;
        $_ENV['MYSQL_DATABASE'] = $testDatabase;

        if (!self::$schemaReady) {
            $this->buildSchema();
            self::$schemaReady = true;
        }

        Database::boot(new Settings());
        $this->clearVolatileTables();
    }

    protected function tearDown(): void
    {
        if ($this->previousDatabase !== null) {
            $_ENV['MYSQL_DATABASE'] = $this->previousDatabase;
        } else {
            unset($_ENV['MYSQL_DATABASE']);
        }
    }

    /**
     * Build the test schema through the real chain: 001_schema.sql, then every migration
     * via MigrationRunner — the same path bin/migrate takes. Using the real chain means
     * these tests exercise the migrations rather than a hand-copied DDL that can drift.
     */
    private function buildSchema(): void
    {
        Database::boot(new Settings());

        // 001_schema.sql semeia categories (e os 2 itens de embalagem) com INSERTs SEM guarda de idempotência,
        // e buildSchema() roda uma vez por PROCESSO — ou seja, a cada invocação do phpunit.
        // Sem esta checagem a semente é reinserida a cada execução: o banco de teste chegou a
        // 510 categorias e 5368 itens (medido na spec 040), com o /api/menu devolvendo 1 MB.
        // Construir só quando o schema ainda não existe deixa a semente acontecer uma vez por
        // banco, não uma vez por execução.
        // Só o seed é pulado; as migrações abaixo continuam rodando sempre, porque o
        // MigrationRunner já é idempotente (rastreia o que aplicou) e uma migração nova
        // precisa alcançar um banco de teste que já existe.
        $alreadySeeded = Db::schema()->hasTable('categories');

        $sql = file_get_contents(dirname(__DIR__, 2) . '/common/sql/001_schema.sql');
        if ($sql === false) {
            $this->fail('Could not read common/sql/001_schema.sql');
        }

        // 001_schema.sql used to open with `CREATE DATABASE IF NOT EXISTS restaurant;` and
        // `USE restaurant;` (removed by spec 062). Executed verbatim they would switch this
        // connection onto the developer's real database and create tables there. The strip
        // stays as a guard in case such a header ever comes back.
        $sql = preg_replace('/^\s*CREATE\s+DATABASE\b.*?;/is', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*USE\s+[^;]+;/im', '', $sql) ?? $sql;

        if (!$alreadySeeded) {
            Db::connection()->unprepared($sql);
        }

        // MigrationRunner reports progress on stdout; keep the test output readable.
        ob_start();
        (new MigrationRunner())->run();
        ob_end_clean();
    }

    private function clearVolatileTables(): void
    {
        Db::connection()->statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::VOLATILE_TABLES as $table) {
            Db::connection()->table($table)->delete();
        }
        Db::connection()->statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Settings reads $_ENV only, but CI supplies configuration as real environment
     * variables — tests/bootstrap.php bridges those, and this mirrors that fallback.
     */
    protected static function envValue(string $key): ?string
    {
        $value = $_ENV[$key] ?? null;
        if ($value === null || $value === '') {
            $fromEnv = getenv($key);
            $value = $fromEnv === false ? null : $fromEnv;
        }

        return ($value === null || $value === '') ? null : (string) $value;
    }

    /** The database these tests are allowed to touch. */
    protected function testDatabase(): string
    {
        return (string) self::envValue('MYSQL_DATABASE_TEST');
    }

    /**
     * The live database name as it was before setUp() redirected the application.
     * Reading MYSQL_DATABASE during a test would return the test database, not this.
     */
    protected function liveDatabase(): ?string
    {
        return $this->previousDatabase;
    }

    /**
     * Send a request through the real Slim application.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     */
    protected function request(
        string $method,
        string $path,
        ?array $body = null,
        array $headers = []
    ): \Psr\Http\Message\ResponseInterface {
        $app = (new \App\App(new Settings()))->get();

        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json');
            $request->getBody()->write((string) json_encode($body));
            $request->getBody()->rewind();
        }

        return $app->handle($request);
    }

    /**
     * Create a user through the same hashing path bin/create-admin uses.
     * The password is generated per run — never a fixed or real credential.
     *
     * @return array{username: string, password: string}
     */
    protected function createUser(string $role = 'admin'): array
    {
        $username = $role . '_' . bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(8));

        \App\Models\User::create([
            'username' => $username,
            'password' => password_hash($password, PASSWORD_BCRYPT),
            'role'     => $role,
        ]);

        return ['username' => $username, 'password' => $password];
    }

    /** Log in through the real endpoint and return the JWT. */
    protected function tokenFor(string $role = 'admin'): string
    {
        $user = $this->createUser($role);

        $response = $this->request('POST', '/api/login', [
            'username' => $user['username'],
            'password' => $user['password'],
        ]);

        $body = $this->decode($response);
        $this->assertSame(200, $response->getStatusCode(), 'Fixture login failed');

        return (string) $body['token'];
    }

    /** @return array{Authorization: string} */
    protected function authHeader(string $role = 'admin'): array
    {
        return ['Authorization' => 'Bearer ' . $this->tokenFor($role)];
    }

    /**
     * An available, non-customizable, non-packaging menu item. A clean install (spec 061) has
     * no menu, so the first call creates one fixture item; reference rows (categories/menu_items)
     * survive between tests on purpose — only transactional tables are cleared.
     */
    protected function availableMenuItem(): \App\Models\MenuItem
    {
        $query = fn () => \App\Models\MenuItem::where('available', 1)
            ->where('is_customizable', 0)
            ->whereNull('packaging_option')
            ->orderBy('id')
            ->first();

        $item = $query();
        if (!$item) {
            $categoryId = Db::table('categories')->where('name', 'Pratos Principais')->value('id');
            if ($categoryId === null) {
                $this->fail('No "Pratos Principais" category in the test database — schema seed missing?');
            }
            Db::table('menu_items')->insert([
                'category_id' => $categoryId,
                'name'        => 'Prato (teste)',
                'description' => '',
                'price'       => 20.00,
            ]);
            $item = $query();
        }

        return $item ?? $this->fail('Could not create a fixture menu item.');
    }

    /** @return array<string, mixed> */
    protected function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
