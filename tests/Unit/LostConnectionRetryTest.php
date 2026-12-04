<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Unit;

use Illuminate\Database\QueryException;
use Multiapi\LaravelAuroraDsql\Database\DsqlConnection;
use Multiapi\LaravelAuroraDsql\Database\LostConnectionDuringWriteException;
use Orchestra\Testbench\TestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * A lost connection outside a transaction: Laravel reconnects and runs the statement again. For a write the driver
 * reconnects but does not run it again, because the server may have applied it before the connection dropped.
 */
class LostConnectionRetryTest extends TestCase
{
    private string $file;

    /** @var list<LosingPdo> The PDOs the reconnector handed out, in order. */
    private array $reconnects = [];

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A file, so the PDO of a reconnect sees what the lost one wrote.
        $this->file = tempnam(sys_get_temp_dir(), 'dsql-lost-');
        LosingPdo::$prepared = [];
        LosingPdo::$losses = [];
        LosingPdo::$conflicts = 0;
        DsqlConnection::sleepUsing(function (int $ms) {
            $this->sleeps[] = $ms;
        });
    }

    protected function tearDown(): void
    {
        DsqlConnection::sleepUsing(null);
        @unlink($this->file);

        parent::tearDown();
    }

    private function pdo(): LosingPdo
    {
        $pdo = new LosingPdo('sqlite:'.$this->file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function connection(array $config = []): DsqlConnection
    {
        $connection = new DsqlConnection($this->pdo(), ':memory:', '', ['name' => 'dsql'] + $config);
        $connection->setReconnector(function (DsqlConnection $c) {
            $c->setPdo($this->reconnects[] = $this->pdo());
        });
        $connection->statement('create table t (a integer)');

        return $connection;
    }

    private function rows(DsqlConnection $connection): int
    {
        return (int) $connection->selectOne('select count(*) as c from t')->c;
    }

    #[Test]
    public function an_autocommit_insert_that_loses_the_connection_is_not_run_again(): void
    {
        $connection = $this->connection();
        $lost = $connection->getPdo();
        LosingPdo::$losses = ['insert' => 1];

        try {
            $connection->insert('insert into t (a) values (1)');
            $this->fail('Expected LostConnectionDuringWriteException');
        } catch (LostConnectionDuringWriteException $e) {
            $this->assertInstanceOf(QueryException::class, $e);
            $this->assertSame('08006', $e->getCode());
            $this->assertStringContainsString('may or may not have been applied', $e->getMessage());
            $this->assertStringContainsString('server closed the connection unexpectedly', $e->getMessage());
            $this->assertSame('insert into t (a) values (1)', $e->getSql());
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
        }

        // Applied once (the server committed it before the connection dropped), never run again.
        $this->assertSame(['insert' => 1], array_count_values(array_filter(LosingPdo::$prepared, fn ($k) => $k === 'insert')));
        $this->assertSame([], $this->sleeps);

        // Reconnected: the next statement runs on a new connection.
        $this->assertCount(1, $this->reconnects);
        $this->assertNotSame($lost, $connection->getPdo());
        $this->assertSame(1, $this->rows($connection));
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function update_and_delete_are_not_run_again_either(): void
    {
        $connection = $this->connection();
        $connection->insert('insert into t (a) values (1)');

        foreach (['update' => 'update t set a = a + 1', 'delete' => 'delete from t where a = 2'] as $kind => $sql) {
            LosingPdo::$losses = [$kind => 1];

            try {
                $connection->{$kind}($sql);
                $this->fail("Expected LostConnectionDuringWriteException for {$kind}");
            } catch (LostConnectionDuringWriteException) {
            }
        }

        // The update ran once (a = 2), then the delete ran once: no row is left, and nothing was applied twice.
        $this->assertSame(0, $this->rows($connection));
        $this->assertCount(2, $this->reconnects);
    }

    #[Test]
    public function a_select_that_loses_the_connection_is_reconnected_and_run_again(): void
    {
        $connection = $this->connection();
        $connection->insert('insert into t (a) values (1)');
        LosingPdo::$prepared = [];
        LosingPdo::$losses = ['select' => 1];

        $this->assertSame(1, $this->rows($connection));

        $this->assertSame(['select', 'select'], LosingPdo::$prepared);
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function inside_a_transaction_nothing_changes(): void
    {
        $connection = $this->connection();
        LosingPdo::$losses = ['insert' => 1];
        $calls = 0;

        try {
            $connection->transaction(function () use ($connection, &$calls) {
                $calls++;
                $connection->insert('insert into t (a) values (1)');
            });
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            // Laravel's own behaviour: the plain error, no reconnect, no retry of the closure.
            $this->assertNotInstanceOf(LostConnectionDuringWriteException::class, $e);
            $this->assertSame('08006', $e->getCode());
        }

        $this->assertSame(1, $calls);
        $this->assertSame([], $this->reconnects);
        $this->assertSame([], $this->sleeps);
        $this->assertSame(0, $connection->transactionLevel());
    }

    #[Test]
    public function retry_writes_on_lost_connection_restores_laravels_retry(): void
    {
        $connection = $this->connection(['retry_writes_on_lost_connection' => true]);
        LosingPdo::$losses = ['insert' => 1];

        $connection->insert('insert into t (a) values (1)');

        // Run again on the new connection: the row the lost connection had committed is now there twice.
        $this->assertSame(2, $this->rows($connection));
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function a_lost_connection_is_not_retried_as_an_occ_conflict_and_occ_still_is(): void
    {
        $connection = $this->connection(['occ_max_retries' => 3]);
        LosingPdo::$losses = ['insert' => 1];

        try {
            $connection->insert('insert into t (a) values (1)');
        } catch (LostConnectionDuringWriteException) {
        }

        $this->assertSame([], $this->sleeps);

        // The OCC retry of autocommit writes is untouched: a 40001 is still retried on the same connection.
        LosingPdo::$prepared = [];
        LosingPdo::$conflicts = 1;
        $connection->insert('insert into t (a) values (2)');

        $this->assertSame(['insert', 'insert'], LosingPdo::$prepared);
        $this->assertCount(1, $this->sleeps);
        $this->assertCount(1, $this->reconnects);
        $this->assertSame(2, $this->rows($connection));
    }

    #[Test]
    public function a_write_whose_reconnect_fails_still_reports_the_uncertain_write(): void
    {
        $connection = new DsqlConnection($this->pdo(), ':memory:', '', ['name' => 'dsql']);
        $connection->statement('create table t (a integer)');
        $attempts = 0;
        $connection->setReconnector(function (DsqlConnection $c) use (&$attempts) {
            if (++$attempts === 1) {
                throw new PDOException('could not connect to server');
            }
            $c->setPdo($this->pdo());
        });
        LosingPdo::$losses = ['insert' => 1];

        try {
            $connection->insert('insert into t (a) values (1)');
            $this->fail('Expected LostConnectionDuringWriteException');
        } catch (LostConnectionDuringWriteException) {
        }

        // Left disconnected, so the next statement connects again (Laravel's reconnectIfMissingConnection).
        $this->assertNull($connection->getRawPdo());
        $this->assertSame(1, $this->rows($connection));
        $this->assertSame(2, $attempts);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function statements(): iterable
    {
        yield 'insert' => ['insert into "users" ("id") values (?)', true];
        yield 'update' => ['UPDATE users SET name = ?', true];
        yield 'delete' => ["\n  delete from users", true];
        yield 'merge' => ['merge into t using s on t.id = s.id when matched then delete', true];
        yield 'upsert' => ['insert into t (id) values (?) on conflict ("id") do update set "a" = "excluded"."a"', true];
        yield 'with insert' => ['with x as (select 1) insert into t select * from x', true];
        yield 'with data-modifying cte' => ["with moved as (\n  delete from a returning *\n) select * from moved", true];
        yield 'block comment' => ['/* app:job */ insert into t values (1)', true];
        yield 'line comment' => ["-- tag\ninsert into t values (1)", true];
        yield 'select' => ['select * from users', false];
        yield 'select for update' => ['select * from users where id = ? for update', false];
        yield 'with select' => ['with x as (select 1) select * from x', false];
        yield 'with select for update' => ['with x as (select * from t for no key update) select * from x', false];
        yield 'column named updated_at' => ['select updated_at, inserted from t', false];
        yield 'set' => ['set search_path to "app"', false];
    }

    #[Test]
    #[DataProvider('statements')]
    public function it_tells_writes_from_reads(string $sql, bool $write): void
    {
        $this->assertSame($write, DsqlConnection::isWriteStatement($sql));
    }
}

/**
 * PDO over a shared SQLite file. The next $losses[kind] statements of that kind (insert/update/delete/select) lose the
 * connection after the server ran them, as when DSQL commits an autocommit write and the reply never arrives. The next
 * $conflicts inserts fail with an OCC conflict before running.
 */
class LosingPdo extends PDO
{
    /** @var list<string> */
    public static array $prepared = [];

    /** @var array<string, int> */
    public static array $losses = [];

    public static int $conflicts = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (! preg_match('/^\s*(insert|update|delete|select)\b/i', $query, $m)) {
            return parent::prepare($query, $options);
        }

        $kind = strtolower($m[1]);
        self::$prepared[] = $kind;

        if ($kind === 'insert' && self::$conflicts > 0) {
            self::$conflicts--;

            throw self::error('OC000: change conflicts with another transaction', '40001');
        }

        if ((self::$losses[$kind] ?? 0) > 0) {
            self::$losses[$kind]--;

            if ($kind !== 'select') {
                $this->exec($query);
            }

            throw self::error("SQLSTATE[08006] [7] server closed the connection unexpectedly\n\tThis probably means the server terminated abnormally", '08006');
        }

        return parent::prepare($query, $options);
    }

    private static function error(string $message, string $state): PDOException
    {
        $e = new PDOException($message);
        (new ReflectionProperty(PDOException::class, 'code'))->setValue($e, $state);
        $e->errorInfo = [$state, 7, $message];

        return $e;
    }
}
