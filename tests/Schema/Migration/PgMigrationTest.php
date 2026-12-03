<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Tests\Schema\Migration;

use Flytachi\Winter\Cdo\Config\Common\DbConfigInterface;
use Flytachi\Winter\Ppa\Mapping\Structure\Extension;
use Flytachi\Winter\Ppa\Schema\SchemaInspector;
use Flytachi\Winter\Ppa\Schema\SchemaMigrator;
use Flytachi\Winter\Ppa\Schema\SchemaSnapshot;
use Flytachi\Winter\Ppa\Tests\Schema\Fixtures as F;
use Flytachi\Winter\Ppa\Tests\Schema\Fixtures\PgTestConfig;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/MigrationScenarios.php';

/** The scenarios on PostgreSQL — PPA_PG=host:port:database:user:password. */
#[Group('integration')]
final class PgMigrationTest extends MigrationScenarios
{
    protected function config(): DbConfigInterface
    {
        if (getenv('PPA_PG') === false) {
            self::markTestSkipped('PostgreSQL: set PPA_PG=host:port:database:user:password.');
        }
        return new PgTestConfig();
    }

    protected function reset(): void
    {
        $this->db->exec('DROP EXTENSION IF EXISTS pg_trgm CASCADE');
        $this->db->exec('DROP SCHEMA IF EXISTS shop CASCADE');
        $this->db->exec('DROP SCHEMA IF EXISTS public CASCADE');
        $this->db->exec('CREATE SCHEMA public');
    }

    // As an application's repositories: the tables in the config's schema.
    protected function tableSchema(): ?string
    {
        return 'public';
    }

    // ── PostgreSQL's own ────────────────────────────────────────────────────

    public function test_a_schema_and_an_extension_come_with_their_versions(): void
    {
        $trgm = [new Extension('pg_trgm')];
        // V001: a table in its own schema. V002: text search on it — pg_trgm and a GIN index.
        $this->record(['articles' => F\ArticleSearchBare::class], [], 'articles');
        $this->migrator()->migrate();
        $this->db->exec("INSERT INTO shop.articles (title) VALUES ('winter'), ('summer')");
        $this->record(['articles' => F\ArticleSearch::class], $trgm, 'search');

        $done = $this->migrator()->migrate();

        self::assertSame([['version' => 'V002', 'action' => 'applied']], array_map(
            fn(array $d) => ['version' => $d['version'], 'action' => $d['action']],
            $done,
        ));
        self::assertSame([], $this->differences());
        self::assertSame(['pg_trgm'], $this->col("SELECT extname FROM pg_extension WHERE extname = 'pg_trgm'"));
        self::assertSame(['winter'], $this->col("SELECT title FROM shop.articles WHERE title % 'wintr'"));

        // Fresh: the schema and the extension first, from the same history.
        $this->reset();
        $this->migrator()->migrate();
        self::assertSame([], $this->differences());
        self::assertSame(['shop'], $this->col("SELECT schema_name FROM information_schema.schemata WHERE schema_name = 'shop'"));
        self::assertSame(['pg_trgm'], $this->col("SELECT extname FROM pg_extension WHERE extname = 'pg_trgm'"));
    }

    public function test_an_extension_already_there_is_not_created_again(): void
    {
        $this->record(['articles' => F\ArticleSearchBare::class], [], 'articles');
        $this->migrator()->migrate();
        $this->db->exec('CREATE EXTENSION pg_trgm');     // a DBA was faster
        $this->record(['articles' => F\ArticleSearch::class], [new Extension('pg_trgm')], 'search');

        self::assertSame('applied', $this->migrator()->migrate()[0]['action']);
        self::assertSame([], $this->differences());
    }

    /**
     * The config's own schema (`$schema = 'subscription'`): the history is in it, and so are
     * the tables. A fresh database has no such schema — the history needs it before the
     * versions make it — or has it already, made for the service by a DBA. Both migrate.
     */
    public function test_a_fresh_database_in_the_configs_schema_with_the_schema_or_without(): void
    {
        $diff = SchemaSnapshot::diff($this->history, F\SchemaFixtures::tables('pgsql', ['customers' => F\CustomerV1::class], 'subscription'), 'pgsql');
        self::assertSame([], $diff->errors);
        SchemaSnapshot::write($this->history, $diff, 'pgsql');
        $migrator = fn() => new SchemaMigrator($this->db, 'pgsql', $this->history, self::OWNER, 'subscription', label: 'MainDbConfig');
        $tables = "SELECT table_name FROM information_schema.tables WHERE table_schema = 'subscription' ORDER BY 1";

        try {
            foreach (['without the schema' => false, 'with it made before' => true] as $case => $made) {
                $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
                if ($made) {
                    $this->db->exec('CREATE SCHEMA subscription');
                }
                self::assertSame('created', $migrator()->migrate()[0]['action'], $case);
                self::assertSame(['customers', 'winter_ppa_schema_history'], $this->col($tables), $case);
                self::assertSame([], $migrator()->migrate(), "{$case}: up to date after");
            }
        } finally {
            $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
        }
    }

    /**
     * `#[ForeignKey('customers', 'id')]` with the tables in the config's schema: the key is to
     * `subscription.customers`, where the repository put it — not to a `customers` the server
     * would look for in `public`. A fresh database and an upgrade.
     */
    public function test_a_key_without_a_schema_finds_its_table_in_the_configs_schema(): void
    {
        $migrator = fn() => new SchemaMigrator($this->db, 'pgsql', $this->history, self::OWNER, 'subscription', label: 'MainDbConfig');
        $record = function (array $map): void {
            $diff = SchemaSnapshot::diff($this->history, F\SchemaFixtures::tables('pgsql', $map, 'subscription'), 'pgsql');
            self::assertSame([], $diff->errors);
            SchemaSnapshot::write($this->history, $diff, 'pgsql');
        };
        try {
            $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
            // Upgrade: the key comes with V002.
            $record(['customers' => F\CustomerV1::class, 'orders' => F\OrderV1::class]);
            $migrator()->migrate();
            $record(['customers' => F\CustomerV1::class, 'orders' => F\OrderV3::class]);
            self::assertSame('applied', $migrator()->migrate()[0]['action']);

            // Fresh: the same history at once.
            $this->db->exec('DROP SCHEMA subscription CASCADE');
            self::assertSame('created', $migrator()->migrate()[0]['action']);
            self::assertSame(['subscription.customers'], $this->col(
                "SELECT confrelid::regclass::text FROM pg_constraint WHERE conname = 'fk_orders_customer_id'",
            ));
            $this->assertRefused('INSERT INTO subscription.orders (customer_id) VALUES (42)', 'foreign key');
        } finally {
            $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
        }
    }

    /**
     * A reinit of a history with a schema of its own and an extension: they are in its changes,
     * a fresh database gets them from it, and an upgraded one takes it as a checkpoint.
     */
    public function test_a_reinit_keeps_the_schema_and_the_extension_of_its_history(): void
    {
        $this->record(['articles' => F\ArticleSearchBare::class], [], 'articles');
        $this->migrator()->migrate();
        $this->record(['articles' => F\ArticleSearch::class], [new Extension('pg_trgm')], 'search');
        $this->migrator()->migrate();
        $upgraded = new SchemaInspector($this->db, 'pgsql')->table('shop.articles');

        $plan = SchemaSnapshot::reinit($this->history, 'pgsql');
        SchemaSnapshot::writeReinit($this->history, $plan, 'pgsql');
        self::assertSame(['createSchema', 'createExtension', 'createTable'], array_slice(array_column($plan['changes'], 'op'), 0, 3));
        self::assertSame(['checkpoint'], array_column($this->migrator()->migrate(), 'action'));

        $this->reset();
        self::assertSame(['created'], array_column($this->migrator()->migrate(), 'action'));
        self::assertEquals($upgraded, new SchemaInspector($this->db, 'pgsql')->table('shop.articles'));
        self::assertSame(['pg_trgm'], $this->col("SELECT extname FROM pg_extension WHERE extname = 'pg_trgm'"));
        self::assertSame([], $this->differences());
    }

    /** The config's own schema: the history and the tables in it, a reinit and its checkpoint. */
    public function test_a_reinit_in_the_configs_schema(): void
    {
        $migrator = fn() => new SchemaMigrator($this->db, 'pgsql', $this->history, self::OWNER, 'subscription', label: 'MainDbConfig');
        $record = function (array $map): void {
            $diff = SchemaSnapshot::diff($this->history, F\SchemaFixtures::tables('pgsql', $map, 'subscription'), 'pgsql');
            self::assertSame([], $diff->errors);
            SchemaSnapshot::write($this->history, $diff, 'pgsql');
        };
        try {
            $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
            $record(['customers' => F\CustomerV1::class, 'orders' => F\OrderV1::class]);
            $migrator()->migrate();
            $record(['customers' => F\CustomerV1::class, 'orders' => F\OrderV3::class]);
            $migrator()->migrate();

            SchemaSnapshot::writeReinit($this->history, SchemaSnapshot::reinit($this->history, 'pgsql'), 'pgsql');
            self::assertSame(['checkpoint'], array_column($migrator()->migrate(), 'action'));

            $this->db->exec('DROP SCHEMA subscription CASCADE');
            self::assertSame(['created'], array_column($migrator()->migrate(), 'action'));
            self::assertSame(['subscription.customers'], $this->col(
                "SELECT confrelid::regclass::text FROM pg_constraint WHERE conname = 'fk_orders_customer_id'",
            ));
        } finally {
            $this->db->exec('DROP SCHEMA IF EXISTS subscription CASCADE');
        }
    }

    /** A version of the entities in the schema `shop`, with the config's extensions. */
    private function record(array $map, array $extensions, string $name): void
    {
        $diff = SchemaSnapshot::diff(
            $this->history,
            F\SchemaFixtures::tables('pgsql', $map, 'shop'),
            'pgsql',
            extensions: $extensions,
        );
        self::assertSame([], $diff->errors, "snapshot {$name}");
        SchemaSnapshot::write($this->history, $diff, 'pgsql', $name);
    }
}
