<?php

namespace Yogi\ParallelQuery\Executors;

use Illuminate\Database\ConnectionResolverInterface;
use Throwable;
use Yogi\ParallelQuery\Contracts\ParallelExecutor;
use Yogi\ParallelQuery\Exceptions\ParallelQueryException;

/**
 * Baseline engine: run each query one after another through Laravel's own PDO
 * connection. No concurrency, no extra dependencies.
 *
 * This is both the benchmark baseline (expected time ~= N x per-query time) and
 * the safe fallback when the async engine is disabled or unavailable.
 */
final class SequentialExecutor implements ParallelExecutor
{
    public function __construct(
        private readonly ConnectionResolverInterface $resolver,
        private readonly ?string $connection = null,
    ) {
    }

    public function run(array $compiled): array
    {
        $connection = $this->resolver->connection($this->connection);
        $results = [];

        foreach ($compiled as $index => $query) {
            try {
                $rows = $connection->select($query->sql, $query->bindings);
            } catch (Throwable $e) {
                throw ParallelQueryException::queryFailed($index, $e);
            }

            // Normalize PDO's stdClass rows into associative arrays so the output
            // shape matches the amphp engine exactly.
            $results[$index] = array_map(
                static fn (object $row): array => (array) $row,
                $rows
            );
        }

        return $results;
    }
}
