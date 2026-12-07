<?php

namespace Yogi\ParallelQuery\Contracts;

use Yogi\ParallelQuery\CompiledQuery;

/**
 * The engine boundary.
 *
 * Everything above this interface (the DB::parallel() API, query compilation,
 * result mapping) is engine-agnostic. Everything below it is a concrete engine:
 * SequentialExecutor, AmphpExecutor, and — later — a Rust (ext-php-rs + SQLx)
 * executor. Swapping engines must never require touching the API layer.
 */
interface ParallelExecutor
{
    /**
     * Run a batch of already-compiled SELECT queries and return their raw rows.
     *
     * The returned array MUST be keyed by the same integer indexes as the input
     * (0..n-1) so the caller can map results back to the original queries in the
     * exact same order.
     *
     * Each query's result is a list of rows, and each row is an associative
     * array of column => value.
     *
     * @param  array<int, CompiledQuery>  $compiled
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function run(array $compiled): array;
}
