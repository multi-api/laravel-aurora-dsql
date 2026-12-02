<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Multiapi\LaravelAuroraDsql\DsqlServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * An update or delete with limit() or join(), and updateOrInsert(), on a live cluster: PostgreSQL's grammar matches the
 * rows by ctid, which DSQL rejects ("cannot retrieve a system column in this context"); this driver uses the primary
 * key. DSQL_SCHEMA (default public) is the schema the test tables are created in; it must exist.
 */
class UpdateDeleteWithLimitTest extends TestCase
{
    protected function setUp(): void
    {
        if (! getenv('DSQL_HOST')) {
            $this->markTestSkipped('DSQL_HOST is not set.');
        }

        parent::setUp();

        $schema = Schema::connection('dsql');
        $this->dropTables();

        $schema->create('it_upd_parents', function (Blueprint $table) {
            $table->bigInteger('id')->primary();
            $table->string('code');
        });
        $schema->create('it_upd_children', function (Blueprint $table) {
            $table->bigInteger('id')->primary();
            $table->bigInteger('parent_id');
            $table->string('state')->default('new');
        });
        $schema->create('it_upd_pairs', function (Blueprint $table) {
            $table->integer('a');
            $table->integer('b');
            $table->string('state')->default('new');
            $table->primary(['b', 'a']);
        });
        DB::connection('dsql')->statement('create table it_upd_nopk (a integer)');

        $db = DB::connection('dsql');
        $db->table('it_upd_parents')->insert([['id' => 1, 'code' => 'x'], ['id' => 2, 'code' => 'y']]);
        $db->table('it_upd_children')->insert([
            ['id' => 1, 'parent_id' => 1], ['id' => 2, 'parent_id' => 1], ['id' => 3, 'parent_id' => 2],
        ]);
        $db->table('it_upd_pairs')->insert([['a' => 1, 'b' => 1], ['a' => 2, 'b' => 1], ['a' => 1, 'b' => 2]]);
    }

    protected function tearDown(): void
    {
        if ($this->app) {
            $this->dropTables();
        }

        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach (['it_upd_parents', 'it_upd_children', 'it_upd_pairs', 'it_upd_nopk'] as $table) {
            Schema::connection('dsql')->dropIfExists($table);
        }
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
            'search_path' => getenv('DSQL_SCHEMA') ?: 'public',
        ]);
    }

    /** @return array<int, string> */
    private function states(string $table = 'it_upd_children'): array
    {
        return DB::connection('dsql')->table($table)->orderBy('id')->pluck('state', 'id')->all();
    }

    #[Test]
    public function update_with_limit_and_order_updates_only_the_first_row(): void
    {
        $count = DB::connection('dsql')->table('it_upd_children')
            ->where('parent_id', 1)->orderByDesc('id')->limit(1)->update(['state' => 'done']);

        $this->assertSame(1, $count);
        $this->assertSame([1 => 'new', 2 => 'done', 3 => 'new'], $this->states());
    }

    #[Test]
    public function update_with_join_and_alias(): void
    {
        $count = DB::connection('dsql')->table('it_upd_children as c')
            ->join('it_upd_parents as p', 'p.id', '=', 'c.parent_id')
            ->where('p.code', 'x')
            ->update(['c.state' => 'done']);

        $this->assertSame(2, $count);
        $this->assertSame([1 => 'done', 2 => 'done', 3 => 'new'], $this->states());
    }

    #[Test]
    public function delete_with_limit_and_order_deletes_only_the_first_row(): void
    {
        $count = DB::connection('dsql')->table('it_upd_children')->orderBy('id')->limit(2)->delete();

        $this->assertSame(2, $count);
        $this->assertSame([3], DB::connection('dsql')->table('it_upd_children')->pluck('id')->all());
    }

    #[Test]
    public function delete_with_join(): void
    {
        $count = DB::connection('dsql')->table('it_upd_children')
            ->join('it_upd_parents', 'it_upd_parents.id', '=', 'it_upd_children.parent_id')
            ->where('it_upd_parents.code', 'y')
            ->delete();

        $this->assertSame(1, $count);
        $this->assertSame([1, 2], DB::connection('dsql')->table('it_upd_children')->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function update_or_insert_updates_an_existing_row_and_inserts_a_new_one(): void
    {
        $db = DB::connection('dsql');

        $db->table('it_upd_parents')->updateOrInsert(['id' => 1], ['code' => 'changed']);
        $db->table('it_upd_parents')->updateOrInsert(['id' => 3], ['code' => 'new']);

        $this->assertSame(
            [1 => 'changed', 2 => 'y', 3 => 'new'],
            $db->table('it_upd_parents')->orderBy('id')->pluck('code', 'id')->all(),
        );
    }

    #[Test]
    public function a_composite_primary_key_matches_whole_rows(): void
    {
        $db = DB::connection('dsql');

        $count = $db->table('it_upd_pairs')->orderByDesc('a')->limit(1)->update(['state' => 'done']);

        $this->assertSame(1, $count);
        $this->assertSame(
            ['1-1' => 'new', '1-2' => 'new', '2-1' => 'done'],
            $db->table('it_upd_pairs')->orderBy('a')->orderBy('b')->get()
                ->mapWithKeys(fn (object $row) => ["{$row->a}-{$row->b}" => $row->state])->all(),
        );
    }

    #[Test]
    public function a_table_without_primary_key_fails_with_a_clear_error(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Table [it_upd_nopk] has no primary key');

        DB::connection('dsql')->table('it_upd_nopk')->limit(1)->delete();
    }
}
