<?php

namespace Multiapi\LaravelAuroraDsql\Database;

use Illuminate\Database\Schema\PostgresBuilder;

/**
 * Drops tables, views and types one statement at a time. Laravel drops them all with a single
 * `drop table a, b, ... cascade`, which is one transaction; DSQL caps a transaction's modified rows (SQLSTATE 54000,
 * "transaction row limit exceeded") and dropping a table deletes a catalog row per column, index and constraint, so
 * migrate:fresh and db:wipe fail once the schema holds a few dozen tables. Each statement here is its own transaction.
 * The objects listed are those of the connection's configured schema(s), as in Laravel.
 */
class DsqlBuilder extends PostgresBuilder
{
    public function dropAllTables()
    {
        $excluded = $this->connection->getConfig('dont_drop') ?? ['spatial_ref_sys'];

        foreach ($this->getTables($this->getCurrentSchemaListing()) as $table) {
            if (empty(array_intersect([$table['name'], $table['schema_qualified_name']], $excluded))) {
                $this->connection->statement($this->grammar->compileDropAllTables([$table['schema_qualified_name']]));
            }
        }
    }

    public function dropAllViews()
    {
        // `cascade` drops the views that depend on a view, so a later one in the list may already be gone.
        foreach (array_column($this->getViews($this->getCurrentSchemaListing()), 'schema_qualified_name') as $view) {
            $this->connection->statement($this->ifExists($this->grammar->compileDropAllViews([$view])));
        }
    }

    public function dropAllTypes()
    {
        foreach ($this->getTypes($this->getCurrentSchemaListing()) as $type) {
            if ($type['implicit']) {
                continue;
            }

            $sql = $type['type'] === 'domain'
                ? $this->grammar->compileDropAllDomains([$type['schema_qualified_name']])
                : $this->grammar->compileDropAllTypes([$type['schema_qualified_name']]);

            $this->connection->statement($this->ifExists($sql));
        }
    }

    private function ifExists(string $sql): string
    {
        return preg_replace('/^drop (view|type|domain) /', '$0if exists ', $sql);
    }
}
