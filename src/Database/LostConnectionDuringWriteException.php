<?php

namespace Multiapi\LaravelAuroraDsql\Database;

use Illuminate\Database\QueryException;

/**
 * The connection was lost while a write ran outside a transaction (autocommit). The server may have applied it
 * before the connection dropped, and only the reply was lost, so the driver reconnected without running it again:
 * a second run could apply it twice, or fail on the row the first one wrote (23505). Whoever handles this must find
 * out whether the write happened (read the row back) before repeating it.
 *
 * It keeps the original error: getPrevious() is the driver's PDOException, and getCode() its SQLSTATE.
 */
class LostConnectionDuringWriteException extends QueryException
{
    public static function from(QueryException $e): self
    {
        $exception = new self($e->connectionName, $e->getSql(), $e->getBindings(), $e->getPrevious() ?? $e);

        if (property_exists($e, 'readWriteType')) { // Laravel 13 and later 12.x releases
            $exception->readWriteType = $e->readWriteType;
        }

        $exception->message = 'Lost the connection during a write outside a transaction: it may or may not have been '
            .'applied, so it was not run again (the next statement uses a new connection). '
            .$e->getMessage();

        return $exception;
    }
}
