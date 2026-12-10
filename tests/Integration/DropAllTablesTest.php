<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Multiapi\LaravelAuroraDsql\DsqlServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * migrate:fresh and db:wipe on a live cluster. PostgreSQL drops every table with one `drop table a, b, ... cascade`;
 * DSQL rejects that for a few dozen tables (SQLSTATE 54000, "transaction row limit exceeded"), so the driver drops
 * them one by one. The test creates its own schema, which it drops at the end, and checks that a table of another
 * schema is left alone.
 */
class DropAllTablesTest extends TestCase
{
    private const TABLES = 60;

    /** Dropping a table deletes catalog rows per column, so wide tables reach DSQL's row limit sooner. */
    private const COLUMNS = 40;

    private string $schemaName;

    protected function setUp(): void
    {
        if (! getenv('DSQL_HOST')) {
            $this->markTestSkipped('DSQL_HOST is not set.');
        }

        $this->schemaName = 'it_dropall_'.bin2hex(random_bytes(4));

        parent::setUp();

        $db = DB::connection('dsql');
        $db->statement("create schema {$this->schemaName}");
        $db->statement('create table public.it_dropall_bystander (id bigint primary key)');
    }

    protected function tearDown(): void
    {
        if ($this->app) {
            $db = DB::connection('dsql');
            $db->statement('drop table if exists public.it_dropall_bystander');

            // Drop what is left one by one; the schema itself goes last.
            foreach ($db->select('select tablename from pg_tables where schemaname = ?', [$this->schemaName]) as $row) {
                $db->statement("drop table if exists {$this->schemaName}.\"{$row->tablename}\" cascade");
            }
            foreach ($db->select('select viewname from pg_views where schemaname = ?', [$this->schemaName]) as $row) {
                $db->statement("drop view if exists {$this->schemaName}.\"{$row->viewname}\" cascade");
            }
            $db->statement("drop schema if exists {$this->schemaName}");
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        return [DsqlServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.connections.dsql', [
            'driver' => 'dsql',
            'host' => getenv('DSQL_HOST'),
            'port' => getenv('DSQL_PORT') ?: 5432,
            'region' => getenv('AWS_REGION') ?: 'us-east-1',
            'username' => 'admin',
            'database' => 'postgres',
            'profile' => getenv('DSQL_PROFILE') ?: null,
            'sslrootcert' => getenv('DSQL_SSLROOTCERT') ?: null,
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => $this->schemaName,
        ]);
    }

    /** @return list<string> */
    private function tablesIn(string $schema): array
    {
        return array_column(
            DB::connection('dsql')->select('select tablename from pg_tables where schemaname = ?', [$schema]),
            'tablename',
        );
    }

    private function createTables(): void
    {
        $schema = Schema::connection('dsql');

        for ($i = 1; $i <= self::TABLES; $i++) {
            $schema->create("t{$i}", function (Blueprint $table) {
                $table->bigInteger('id')->primary();
                for ($c = 1; $c <= self::COLUMNS; $c++) {
                    $table->string("c{$c}")->nullable();
                }
            });
        }
    }

    #[Test]
    public function drop_all_tables_drops_many_tables_of_the_configured_schema_only(): void
    {
        $this->createTables();
        $this->assertCount(self::TABLES, $this->tablesIn($this->schemaName));

        Schema::connection('dsql')->dropAllTables();

        $this->assertSame([], $this->tablesIn($this->schemaName));
        $this->assertSame(['it_dropall_bystander'], $this->tablesIn('public'));
    }

    #[Test]
    public function drop_all_views_drops_every_view_of_the_configured_schema(): void
    {
        $this->createTables();
        $db = DB::connection('dsql');
        $db->statement("create view {$this->schemaName}.v1 as select id from {$this->schemaName}.t1");
        $db->statement("create view {$this->schemaName}.v2 as select id from {$this->schemaName}.v1");

        Schema::connection('dsql')->dropAllViews();

        $this->assertSame([], $db->select('select viewname from pg_views where schemaname = ?', [$this->schemaName]));
        $this->assertCount(self::TABLES, $this->tablesIn($this->schemaName));
    }

    #[Test]
    public function db_wipe_empties_the_schema(): void
    {
        $this->createTables();

        $this->artisan('db:wipe', ['--database' => 'dsql', '--drop-views' => true])->assertSuccessful();

        $this->assertSame([], $this->tablesIn($this->schemaName));
        $this->assertSame(['it_dropall_bystander'], $this->tablesIn('public'));
    }
}
