<?php

namespace Multiapi\LaravelAuroraDsql\Tests\Unit;

use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Multiapi\LaravelAuroraDsql\Database\DsqlConnection;
use Orchestra\Testbench\TestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

class ConnectionAgeTest extends TestCase
{
    private float $now = 1_000_000.0;

    /** @var list<PDO> The PDOs the reconnector handed out, in order. */
    private array $reconnects = [];

    protected function setUp(): void
    {
        parent::setUp();

        DsqlConnection::clockUsing(fn () => $this->now);
    }

    protected function tearDown(): void
    {
        DsqlConnection::clockUsing(null);

        parent::tearDown();
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('create table t (a integer)');

        return $pdo;
    }

    /** A DsqlConnection over SQLite whose reconnector (DatabaseManager's role) hands it a fresh PDO. */
    private function connection(array $config = [], bool $reconnector = true): DsqlConnection
    {
        $connection = new DsqlConnection($this->pdo(), ':memory:', '', ['name' => 'dsql'] + $config);

        if ($reconnector) {
            $connection->setReconnector(function (DsqlConnection $c) {
                $c->setPdo($this->reconnects[] = $this->pdo());
            });
        }

        return $connection;
    }

    private function minutes(float $minutes): void
    {
        $this->now += $minutes * 60;
    }

    #[Test]
    public function a_connection_younger_than_the_limit_is_kept(): void
    {
        $connection = $this->connection();
        $pdo = $connection->getPdo();

        $this->minutes(54);
        $connection->select('select 1');

        $this->assertSame([], $this->reconnects);
        $this->assertSame($pdo, $connection->getPdo());
        $this->assertSame(54 * 60.0, $connection->connectionAge());
    }

    #[Test]
    public function it_reconnects_before_the_next_statement_after_55_minutes(): void
    {
        $connection = $this->connection();

        $this->minutes(55);
        $connection->insert('insert into t (a) values (1)');

        $this->assertCount(1, $this->reconnects);
        $this->assertSame($this->reconnects[0], $connection->getPdo());
        $this->assertSame(0.0, $connection->connectionAge());
        // The statement ran on the new connection.
        $this->assertSame(1, (int) $this->reconnects[0]->query('select count(*) from t')->fetchColumn());

        // The age starts over: the next 54 minutes need no reconnect.
        $this->minutes(54);
        $connection->select('select 1');
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function an_open_transaction_is_never_cut(): void
    {
        $connection = $this->connection();
        $pdo = $connection->getPdo();

        $connection->transaction(function (DsqlConnection $c) {
            $c->insert('insert into t (a) values (1)');
            $this->minutes(56);
            $c->insert('insert into t (a) values (2)');
        });

        $this->assertSame([], $this->reconnects);
        $this->assertSame(2, (int) $pdo->query('select count(*) from t')->fetchColumn());

        // The first statement after the commit gets the new connection.
        $connection->select('select 1');
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function a_transaction_starts_on_a_fresh_connection_when_the_old_one_is_too_old(): void
    {
        $connection = $this->connection();

        $this->minutes(58);
        $connection->transaction(fn (DsqlConnection $c) => $c->insert('insert into t (a) values (1)'));

        $this->assertCount(1, $this->reconnects);
        $this->assertSame(1, (int) $this->reconnects[0]->query('select count(*) from t')->fetchColumn());
    }

    #[Test]
    public function the_limit_is_configurable(): void
    {
        $connection = $this->connection(['max_connection_age' => '600']);

        $this->minutes(9);
        $connection->select('select 1');
        $this->assertSame([], $this->reconnects);

        $this->minutes(1);
        $connection->select('select 1');
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function zero_or_false_turns_it_off(): void
    {
        foreach ([0, '0', false] as $off) {
            $connection = $this->connection(['max_connection_age' => $off]);
            $this->minutes(120);
            $connection->select('select 1');
        }

        $this->assertSame([], $this->reconnects);
    }

    #[Test]
    public function without_a_reconnector_nothing_happens(): void
    {
        $connection = $this->connection([], reconnector: false);

        $this->minutes(70);

        $this->assertSame([], $connection->select('select 1 where 0'));
    }

    #[Test]
    public function pretending_does_not_reconnect(): void
    {
        $connection = $this->connection();

        $this->minutes(70);
        $connection->pretend(fn (DsqlConnection $c) => $c->select('select 1'));

        $this->assertSame([], $this->reconnects);
    }

    #[Test]
    public function a_disconnected_connection_has_no_age(): void
    {
        $connection = $this->connection();
        $connection->disconnect();

        $this->assertNull($connection->connectionAge());

        // Laravel reconnects the missing PDO itself; the age starts there.
        $connection->select('select 1');
        $this->assertCount(1, $this->reconnects);
        $this->assertSame(0.0, $connection->connectionAge());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidAges(): array
    {
        return ['negative' => [-1], 'text' => ['an hour'], 'float' => [12.5], 'true' => [true]];
    }

    #[Test]
    #[DataProvider('invalidAges')]
    public function an_invalid_setting_fails_when_the_connection_is_made(mixed $age): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The 'max_connection_age' of a dsql connection is a number of seconds");

        $this->connection(['max_connection_age' => $age]);
    }

    /** @return array<string, array{string, string}> */
    public static function lostConnectionErrors(): array
    {
        return [
            'socket closed' => ['HY000', "SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly\n\tThis probably means the server terminated abnormally"],
            'TLS closed' => ['HY000', 'SQLSTATE[HY000]: General error: 7 SSL connection has been closed unexpectedly'],
            'EOF' => ['HY000', 'SQLSTATE[HY000]: General error: 7 SSL SYSCALL error: EOF detected'],
            'no connection' => ['HY000', 'SQLSTATE[HY000]: General error: 7 no connection to the server'],
            'server-ended session' => ['HY000', "SQLSTATE[HY000]: General error: 7 FATAL:  terminating connection due to administrator command\nSSL SYSCALL error: EOF detected"],
            'class 08' => ['08006', 'SQLSTATE[08006]: Connection failure: 7 connection to server lost'],
            'admin shutdown' => ['57P01', 'SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection'],
        ];
    }

    #[Test]
    #[DataProvider('lostConnectionErrors')]
    public function a_lost_connection_outside_a_transaction_reconnects_and_retries(string $state, string $message): void
    {
        $connection = $this->connection(['max_connection_age' => 0]);
        $dead = new class extends PDO {
            public static string $state;
            public static string $message;

            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $e = new PDOException(self::$message);
                (new ReflectionProperty(PDOException::class, 'code'))->setValue($e, self::$state);
                $e->errorInfo = [self::$state, 7, self::$message];

                throw $e;
            }
        };
        $dead::$state = $state;
        $dead::$message = $message;
        $connection->setPdo($dead);

        $this->assertSame([], $connection->select('select a from t'));
        $this->assertCount(1, $this->reconnects);
    }

    #[Test]
    public function other_errors_are_not_lost_connections(): void
    {
        $connection = $this->connection(['max_connection_age' => 0]);

        try {
            $connection->select('select * from missing_table');
            $this->fail('expected a QueryException');
        } catch (QueryException) {
        }

        $this->assertSame([], $this->reconnects);
    }
}
