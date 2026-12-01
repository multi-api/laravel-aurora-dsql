<?php

namespace Multiapi\LaravelAuroraDsql\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Fluent;
use InvalidArgumentException;
use RuntimeException;

/**
 * Schema grammar for Aurora DSQL.
 *
 * PostgreSQL differences it handles (verified against a live cluster):
 *  - Primary and foreign keys can only be declared inline in CREATE TABLE
 *    (no ALTER TABLE ADD PRIMARY KEY / ADD CONSTRAINT): they are emitted as
 *    table constraints in compileCreate() and the separate ALTERs are dropped.
 *  - Indexes are built with CREATE [UNIQUE] INDEX ASYNC, a background job.
 *    A unique index declared in Schema::create() is a UNIQUE table
 *    constraint inside CREATE TABLE instead: DSQL builds it with the (empty)
 *    table, valid at once, with no job.
 *  - A unique built either way is dropped by dropUnique() or dropIndex():
 *    DsqlConnection runs DROP INDEX or ALTER TABLE ... DROP CONSTRAINT,
 *    whichever the existing object needs.
 *  - There is no SERIAL; IDENTITY columns must be bigint and declare CACHE
 *    explicitly, either 1 or >= 65536 (see maybeIdentity()).
 *  - One DDL statement per transaction: no schema transactions.
 *  - pg_total_relation_size is not supported (table listing).
 */
class DsqlSchemaGrammar extends PostgresGrammar
{
    /**
     * DSQL allows a single DDL statement per transaction and cannot mix DDL
     * with DML, so the Migrator must not wrap migrations in a transaction.
     */
    protected $transactions = false;

    /** The smallest CACHE above 1 that DSQL accepts for a sequence or identity column. */
    public const MIN_IDENTITY_CACHE = 65536;

    /**
     * CREATE TABLE with the blueprint's primary keys, foreign keys and unique
     * indexes as inline table constraints.
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command)
    {
        $definitions = $this->getColumns($blueprint);

        $commands = $blueprint->getCommands();

        foreach ($commands as $c) {
            if ($c->name === 'primary') {
                $definitions[] = 'primary key ('.$this->columnize($c->columns).')';
            }
        }

        foreach ($commands as $c) {
            if ($c->name === 'foreign') {
                $definitions[] = $this->compileInlineForeign($blueprint, $c);
            }
        }

        foreach ($commands as $c) {
            if ($c->name === 'unique' && $this->inlinesUnique($blueprint, $c)) {
                $definitions[] = $this->compileInlineUnique($c);
            }
        }

        return $this->unaffectedByMissingIndexes(sprintf('create table %s (%s)',
            $this->wrapTable($blueprint),
            implode(', ', $definitions)
        ));
    }

    /** ALTER TABLE ... ADD COLUMN, as PostgresGrammar compiles it. */
    public function compileAdd(Blueprint $blueprint, Fluent $command)
    {
        return $this->unaffectedByMissingIndexes(parent::compileAdd($blueprint, $command));
    }

    /** The primary key is inlined by compileCreate(); DSQL cannot add it later. */
    public function compilePrimary(Blueprint $blueprint, Fluent $command)
    {
        if ($blueprint->creating()) {
            return null;
        }

        throw new RuntimeException(
            'Aurora DSQL does not support adding a PRIMARY KEY to an existing table; declare it in Schema::create().'
        );
    }

    /** Foreign keys are inlined by compileCreate(); DSQL cannot add them later. */
    public function compileForeign(Blueprint $blueprint, Fluent $command)
    {
        if ($blueprint->creating()) {
            return null;
        }

        throw new RuntimeException(
            'Aurora DSQL does not support adding a FOREIGN KEY to an existing table; declare it in Schema::create().'
        );
    }

    /**
     * "constraint x foreign key (...) references ..." derived from the ALTER
     * produced by PostgresGrammar (reuses on delete/update, deferrable, etc.).
     */
    protected function compileInlineForeign(Blueprint $blueprint, Fluent $command): string
    {
        $sql = parent::compileForeign($blueprint, $command);
        $prefix = 'alter table '.$this->wrapTable($blueprint).' add ';

        return substr($sql, strlen($prefix));
    }

    /** Plain/composite index -> CREATE INDEX ASYNC */
    public function compileIndex(Blueprint $blueprint, Fluent $command)
    {
        return $this->indexBuild($blueprint, $command, sprintf('create index async %s on %s%s (%s)',
            $this->wrap($command->index),
            $this->wrapTable($blueprint),
            $command->algorithm ? ' using '.$command->algorithm : '',
            $this->columnize($command->columns)
        ));
    }

    /**
     * Unique (incl. composite): inline in CREATE TABLE when the table is
     * created (compileCreate()), otherwise CREATE UNIQUE INDEX ASYNC.
     */
    public function compileUnique(Blueprint $blueprint, Fluent $command)
    {
        if ($this->inlinesUnique($blueprint, $command)) {
            return null;
        }

        return $this->indexBuild($blueprint, $command, sprintf('create unique index async %s on %s%s (%s)',
            $this->wrap($command->index),
            $this->wrapTable($blueprint),
            $command->algorithm ? ' using '.$command->algorithm : '',
            $this->columnize($command->columns)
        ));
    }

    /**
     * Tells the connection which index and table a CREATE INDEX ASYNC is for,
     * so a `migrate` run can queue it (DeferredIndexBuilds) without reading
     * the SQL back.
     */
    protected function indexBuild(Blueprint $blueprint, Fluent $command, string $sql): string
    {
        if ($this->connection instanceof DsqlConnection) {
            $this->connection->indexBuilds()->compiledIndex(
                $sql, $blueprint->getTable(), $this->connection->getTablePrefix(), (string) $command->index
            );
        }

        return $sql;
    }

    /**
     * Marks a statement that cannot notice a missing index (a new table, a
     * new column): a `migrate` run does not build queued indexes before it.
     */
    protected function unaffectedByMissingIndexes(string $sql): string
    {
        if ($this->connection instanceof DsqlConnection) {
            $this->connection->indexBuilds()->compiledUnaffected($sql);
        }

        return $sql;
    }

    /**
     * Whether a unique index goes inside CREATE TABLE: only while the table is
     * being created, and not with an index method (USING ...), which a
     * table constraint cannot take.
     */
    protected function inlinesUnique(Blueprint $blueprint, Fluent $command): bool
    {
        return $blueprint->creating() && ! $command->algorithm && ! $command->online;
    }

    /** "constraint x unique [nulls [not] distinct] (...)" */
    protected function compileInlineUnique(Fluent $command): string
    {
        $unique = 'unique';

        if (! is_null($command->nullsNotDistinct)) {
            $unique .= ' nulls '.($command->nullsNotDistinct ? 'not distinct' : 'distinct');
        }

        return sprintf('constraint %s %s (%s)', $this->wrap($command->index), $unique, $this->columnize($command->columns));
    }

    /**
     * A unique is either a constraint (inline in CREATE TABLE) or an index
     * (CREATE UNIQUE INDEX ASYNC); DsqlConnection resolves which one this
     * name is when the statement runs.
     */
    public function compileDropUnique(Blueprint $blueprint, Fluent $command)
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * DSQL does not support pg_total_relation_size (and pg_relation_size
     * returns 0), so tables are listed without a size. Used by
     * Schema::getTables(), db:show, db:wipe and migrate:fresh.
     */
    public function compileTables($schema)
    {
        return 'select c.relname as name, n.nspname as schema, null as size, '
            ."obj_description(c.oid, 'pg_class') as comment from pg_class c, pg_namespace n "
            ."where c.relkind in ('r', 'p') and n.oid = c.relnamespace and "
            .$this->compileSchemaWhereClause($schema, 'n.nspname')
            .' order by n.nspname, c.relname';
    }

    /*
     * Auto-increment: DSQL has no 'serial'. Every autoIncrement column becomes
     * a bigint IDENTITY ($table->id(), increments(), and Laravel's own
     * 'migrations' table). Its primary key is already inline:
     * PostgresGrammar::modifyIncrement() appends ' primary key' to the column.
     *
     * DSQL requires an explicit CACHE of 1 or >= 65536. The default, 65536,
     * hands each connection a block of 65536 values: unique, but not in
     * insertion order across connections (two connections give 1, 65537, 2,
     * ...). CACHE 1 makes nextval sequential, like a plain PostgreSQL
     * sequence. The connection's 'identity_cache' sets it for every identity
     * column; ->identityCache(n) on the column overrides it.
     */

    protected function typeInteger(Fluent $column)
    {
        return $this->maybeIdentity($column, 'integer');
    }

    protected function typeBigInteger(Fluent $column)
    {
        return $this->maybeIdentity($column, 'bigint');
    }

    protected function typeMediumInteger(Fluent $column)
    {
        return $this->maybeIdentity($column, 'integer');
    }

    protected function typeSmallInteger(Fluent $column)
    {
        return $this->maybeIdentity($column, 'smallint');
    }

    protected function typeTinyInteger(Fluent $column)
    {
        return $this->maybeIdentity($column, 'smallint');
    }

    protected function maybeIdentity(Fluent $column, string $plainType): string
    {
        if ($column->autoIncrement && ! $column->change) {
            $cache = $column->identityCache !== null
                ? self::identityCache($column->identityCache, "identityCache() on column \"{$column->name}\"")
                : $this->connection->identityCache();

            return "bigint generated by default as identity (cache {$cache})";
        }

        return $plainType;
    }

    /**
     * Validates an identity CACHE value: DSQL accepts 1 or >= 65536.
     *
     * @throws InvalidArgumentException
     */
    public static function identityCache(mixed $value, string $source): int
    {
        $cache = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;

        if ($cache !== 1 && ($cache === null || $cache < self::MIN_IDENTITY_CACHE)) {
            throw new InvalidArgumentException(sprintf(
                'Aurora DSQL accepts an identity CACHE of 1 or >= %d; %s is %s. Use 1 for sequential ids '
                .'or %d (the default) for fewer sequence round trips.',
                self::MIN_IDENTITY_CACHE, $source, var_export($value, true), self::MIN_IDENTITY_CACHE
            ));
        }

        return $cache;
    }
}
