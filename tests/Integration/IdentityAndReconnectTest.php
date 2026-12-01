<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Multiapi\LaravelAuroraDsql\Database\DsqlConnection;
use Multiapi\LaravelAuroraDsql\DsqlServiceProvider;
use Orchestra\Testbench\TestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;

/**
 * Identity CACHE and reconnecting by connection age, against a live cluster or an emulator. Requires DSQL_HOST, as
 * SchemaBuilderTest does. The 60-minute cut itself is opt-in (DSQL_TEST_CONNECTION_LIMIT=1): it holds a connection
 * for 61 minutes.
 */
class IdentityAndReconnectTest extends TestCase
{
    private float $now;

    protected function setUp(): void
    {
        if (! getenv('DSQL_HOST')) {
            $this->markTestSkipped('DSQL_HOST is not set.');
        }

        parent::setUp();
    }

    protected function getPackageProviders($app)
    {
        return [DsqlServiceProvider::class];
    }

    /** @return array<string, mixed> */
    private static function config(array $overrides = []): array
    {
        return $overrides + [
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
            'search_path' => 'public',
        ];
    }

    protected function defineEnvironment($app)
    {
        // Two connections to the same cluster: each one is its own session, with its own sequence cache.
        $app['config']->set('database.connections.dsql', self::config());
        $app['config']->set('database.connections.dsql_other', self::config());
        $app['config']->set('database.connections.dsql_cache_1', self::config(['identity_cache' => 1]));
    }

    protected function tearDown(): void
    {
        DsqlConnection::clockUsing(null);

        if ($this->app) {
            Schema::connection('dsql')->dropIfExists('it_identity_1');
            Schema::connection('dsql')->dropIfExists('it_identity_default');
        }

        parent::tearDown();
    }

    /**
     * Inserts $rows rows alternating between the two connections and returns the ids in insertion order.
     *
     * @return list<int>
     */
    private function interleavedIds(string $table, int $rows = 6): array
    {
        $ids = [];

        for ($i = 0; $i < $rows; $i++) {
            $ids[] = (int) DB::connection($i % 2 ? 'dsql_other' : 'dsql')->table($table)->insertGetId(['n' => $i]);
        }

        return $ids;
    }

    #[Test]
    public function with_cache_1_ids_from_two_connections_are_consecutive(): void
    {
        // identity_cache on the connection that creates the table.
        Schema::connection('dsql_cache_1')->create('it_identity_1', function (Blueprint $t) {
            $t->id();
            $t->integer('n');
        });

        $ids = $this->interleavedIds('it_identity_1');

        $this->assertSame(range($ids[0], $ids[0] + 5), $ids);
    }

    #[Test]
    public function with_the_default_cache_each_connection_takes_its_own_block(): void
    {
        Schema::connection('dsql')->create('it_identity_default', function (Blueprint $t) {
            $t->id();
            $t->integer('n');
        });

        $ids = $this->interleavedIds('it_identity_default');

        $this->assertCount(6, array_unique($ids));
        $this->assertGreaterThanOrEqual(65536, abs($ids[1] - $ids[0]), 'ids: '.implode(', ', $ids));
    }

    #[Test]
    public function a_connection_older_than_max_connection_age_is_replaced_through_the_database_manager(): void
    {
        $this->now = microtime(true);
        DsqlConnection::clockUsing(fn () => $this->now);

        $connection = DB::connection('dsql');
        $first = $connection->getPdo();

        // Inside a transaction the old connection is kept, whatever its age.
        $connection->transaction(function ($c) use ($first) {
            $this->now += 56 * 60;
            $c->select('select 1');
            $this->assertSame($first, $c->getPdo());
        });

        $this->assertSame([['schema' => 'public']], array_map(
            fn ($r) => (array) $r,
            $connection->select('select current_schema() as schema')
        ));
        $this->assertNotSame($first, $connection->getPdo(), 'the PDO was not replaced');
        $this->assertLessThan(1, $connection->connectionAge());
    }

    /**
     * A session the server ends is a lost connection: Laravel reconnects and runs the statement again. Needs
     * pg_terminate_backend (an emulator such as Floci has it; Aurora DSQL may not, then the test is skipped).
     */
    #[Test]
    public function a_session_ended_by_the_server_is_retried_on_a_new_connection(): void
    {
        $connection = DB::connection('dsql');
        $pdo = $connection->getPdo();

        try {
            $pid = $connection->scalar('select pg_backend_pid()');
            DB::connection('dsql_other')->select('select pg_terminate_backend(?)', [$pid]);
        } catch (\Illuminate\Database\QueryException $e) {
            $this->markTestSkipped('This cluster cannot end another session: '.$e->getMessage());
        }

        $this->assertSame(1, (int) $connection->scalar('select 1'));
        $this->assertNotSame($pdo, $connection->getPdo());
    }

    /**
     * Holds a connection past DSQL's 60-minute limit and runs a query on it, with max_connection_age off so Laravel's
     * lost-connection retry is what saves it. Prints the raw error the closed connection gives.
     *
     *   DSQL_TEST_CONNECTION_LIMIT=1 DSQL_HOST=… vendor/bin/phpunit --filter connection_cut_at_60_minutes
     */
    #[Test]
    public function the_connection_cut_at_60_minutes_is_detected_as_a_lost_connection(): void
    {
        if (! getenv('DSQL_TEST_CONNECTION_LIMIT')) {
            $this->markTestSkipped('Takes 61 minutes: set DSQL_TEST_CONNECTION_LIMIT=1 to run it.');
        }

        $this->app['config']->set('database.connections.dsql_held', self::config(['max_connection_age' => 0]));
        $connection = DB::connection('dsql_held');
        $connection->select('select 1');
        $pdo = $connection->getPdo();

        sleep(61 * 60);

        try {
            $pdo->query('select 1');
            $this->fail('DSQL did not close the connection after 60 minutes.');
        } catch (PDOException $e) {
            fwrite(STDERR, "\nError on the closed connection: [".($e->errorInfo[0] ?? $e->getCode()).'] '.$e->getMessage()."\n");
        }

        $this->assertSame(1, (int) $connection->scalar('select 1'));
        $this->assertNotSame($pdo, $connection->getPdo());
    }
}
