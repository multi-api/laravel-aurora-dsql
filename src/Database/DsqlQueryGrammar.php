<?php

namespace Multiapi\LaravelAuroraDsql\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use LogicException;

/**
 * Postgres query grammar for Aurora DSQL.
 *
 * No savepoints: Aurora DSQL rejects SAVEPOINT ("unsupported transaction statement", SQLSTATE 0A000). Laravel then
 * runs a nested DB::transaction() inside the outer transaction instead of a savepoint, so an exception caught inside
 * the nested closure does not undo that closure's writes; one that reaches the outer transaction rolls back all.
 *
 * No ctid: an update or delete with limit() or join() (updateOrInsert() runs limit(1)->update()) is compiled by
 * PostgresGrammar as `where ctid in (select ctid ...)`, and DSQL cannot read system columns ("cannot retrieve a
 * system column in this context", SQLSTATE 0A000). This grammar matches the rows by the table's primary key instead,
 * read once per table from pg_constraint: `where ("id") in (select "alias"."id" ...)`. A table without a primary key
 * throws a LogicException.
 */
class DsqlQueryGrammar extends PostgresGrammar
{
    /** @var array<string, list<string>> primary key columns, by wrapped table name */
    private array $primaryKeys = [];

    public function supportsSavepoints()
    {
        return false;
    }

    protected function compileUpdateWithJoinsOrLimit(Builder $query, array $values)
    {
        $table = $this->wrapTable($query->from);

        $columns = $this->compileUpdateColumns($query, $values);

        return "update {$table} set {$columns} where {$this->compileRowKeyIn($query)}";
    }

    protected function compileDeleteWithJoinsOrLimit(Builder $query)
    {
        $table = $this->wrapTable($query->from);

        return "delete from {$table} where {$this->compileRowKeyIn($query)}";
    }

    /** `("k1", "k2") in (select "alias"."k1", "alias"."k2" from ...)`: the rows the query selects, by primary key. */
    private function compileRowKeyIn(Builder $query): string
    {
        [$table, $alias] = $this->tableAndAlias($query->from);

        $keys = $this->primaryKeyOf($table);

        // wrapTable() for the qualifier: wrap('schema.table.id') would prefix the schema instead of the table.
        $qualifier = $this->wrapTable($alias ?? $table);

        $selectSql = $this->compileSelect($query->select(
            array_map(fn (string $key) => new Expression($qualifier.'.'.$this->wrap($key)), $keys)
        ));

        return '('.$this->columnize($keys).") in ({$selectSql})";
    }

    /** @return array{string, ?string} the table as written, and its alias if it has one */
    private function tableAndAlias(string $from): array
    {
        $parts = preg_split('/\s+as\s+/i', $from);

        return [$parts[0], $parts[1] ?? null];
    }

    /** @return list<string> */
    private function primaryKeyOf(string $table): array
    {
        $wrapped = $this->wrapTable($table);

        return $this->primaryKeys[$wrapped] ??= $this->readPrimaryKey($table, $wrapped);
    }

    /** @return list<string> */
    private function readPrimaryKey(string $table, string $wrapped): array
    {
        $rows = $this->connection->select(
            'select a.attname from pg_constraint c '
            .'join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any(c.conkey) '
            ."where c.conrelid = ?::regclass and c.contype = 'p' order by array_position(c.conkey, a.attnum)",
            [$wrapped],
        );

        if ($rows === []) {
            throw new LogicException(
                "Table [{$table}] has no primary key. Aurora DSQL cannot read ctid, which PostgreSQL uses for an update "
                .'or delete with limit() or join() (and for updateOrInsert()); this driver uses the primary key '
                .'instead. Add a primary key, or select the rows with whereIn() / whereExists() and no limit or join.'
            );
        }

        return array_map(fn (object $row) => $row->attname, $rows);
    }
}
