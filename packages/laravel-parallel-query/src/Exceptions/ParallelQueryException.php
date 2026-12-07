<?php

namespace Yogi\ParallelQuery\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown for every error the parallel layer itself raises:
 * calling inside a transaction, a non-SELECT query, or a single query failing
 * during execution (in which case {@see $queryIndex} names the offending query).
 */
class ParallelQueryException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $queryIndex = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function insideTransaction(int $level): self
    {
        return new self(
            "DB::parallel() cannot run inside a database transaction "
            . "(transactionLevel() = {$level}). Parallel queries use independent "
            . "connections and would not see the transaction's state."
        );
    }

    public static function notASelect(int $index, string $sql): self
    {
        $preview = trim(substr($sql, 0, 60));

        return new self(
            "DB::parallel() only accepts SELECT queries. Query #{$index} is not a "
            . "SELECT: \"{$preview}...\".",
            $index
        );
    }

    public static function queryFailed(int $index, Throwable $previous): self
    {
        return new self(
            "DB::parallel() query #{$index} failed: {$previous->getMessage()}",
            $index,
            $previous
        );
    }
}
