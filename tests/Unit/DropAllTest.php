<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Unit;

use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * migrate:fresh and db:wipe drop every table with one statement per table: DSQL rejects a big `drop table a, b, ...
 * cascade` with SQLSTATE 54000 ("transaction row limit exceeded"). The live-cluster version is
 * Integration\DropAllTablesTest.
 */
class DropAllTest extends TestCase
{
    private function connection(array $tables = [], array $views = [], array $types = [], array $config = []): RecordingDsqlConnection
    {
        $row = fn (string $name) => (object) ['name' => $name, 'schema' => 'shop', 'size' => null, 'comment' => null];

        return new RecordingDsqlConnection(
            config: $config,
            rows: [
                'from pg_class c, pg_namespace n' => array_map(fn ($t) => $row($t), $tables),
                'from pg_views' => array_map(fn ($v) => (object) ['name' => $v, 'schema' => 'shop', 'definition' => ''], $views),
                'from pg_type t' => array_map(fn ($t) => (object) ['name' => $t[0], 'schema' => 'shop', 'type' => $t[1], 'category' => 'x', 'implicit' => $t[2] ?? false], $types),
            ],
        );
    }

    /** @return list<string> the drop statements run */
    private function drops(RecordingDsqlConnection $db): array
    {
        return array_values(array_filter($db->ran, fn (string $sql) => str_starts_with($sql, 'drop ')));
    }

    #[Test]
    public function every_table_is_dropped_in_its_own_statement(): void
    {
        $db = $this->connection(tables: ['users', 'orders', 'migrations'], config: ['search_path' => 'shop']);

        $db->getSchemaBuilder()->dropAllTables();

        $this->assertSame([
            'drop table "shop"."users" cascade',
            'drop table "shop"."orders" cascade',
            'drop table "shop"."migrations" cascade',
        ], $this->drops($db));
    }

    #[Test]
    public function only_the_configured_schema_is_listed(): void
    {
        $db = $this->connection(tables: ['users'], config: ['search_path' => 'shop, audit']);

        $db->getSchemaBuilder()->dropAllTables();

        $listing = collect($db->ran)->first(fn ($sql) => str_contains($sql, 'from pg_class c, pg_namespace n'));
        $this->assertStringContainsString("'shop', 'audit'", $listing);
        $this->assertStringNotContainsString("'public'", $listing);
    }

    #[Test]
    public function tables_in_dont_drop_are_kept(): void
    {
        $db = $this->connection(tables: ['users', 'keep_me'], config: ['search_path' => 'shop', 'dont_drop' => ['keep_me']]);

        $db->getSchemaBuilder()->dropAllTables();

        $this->assertSame(['drop table "shop"."users" cascade'], $this->drops($db));
    }

    #[Test]
    public function no_tables_means_no_statement(): void
    {
        $db = $this->connection(config: ['search_path' => 'shop']);

        $db->getSchemaBuilder()->dropAllTables();

        $this->assertSame([], $this->drops($db));
    }

    #[Test]
    public function views_are_dropped_one_by_one_tolerating_cascaded_ones(): void
    {
        $db = $this->connection(views: ['v1', 'v2'], config: ['search_path' => 'shop']);

        $db->getSchemaBuilder()->dropAllViews();

        $this->assertSame([
            'drop view if exists "shop"."v1" cascade',
            'drop view if exists "shop"."v2" cascade',
        ], $this->drops($db));
    }

    #[Test]
    public function user_types_and_domains_are_dropped_one_by_one_and_implicit_ones_skipped(): void
    {
        $db = $this->connection(types: [['mood', 'e'], ['email', 'd'], ['users', 'c', true]], config: ['search_path' => 'shop']);

        $db->getSchemaBuilder()->dropAllTypes();

        $this->assertSame([
            'drop type if exists "shop"."mood" cascade',
            'drop domain if exists "shop"."email" cascade',
        ], $this->drops($db));
    }
}
