<?php

namespace Yogi\ParallelQuery\Executors;

use Amp\Postgres\PostgresConfig;
use Amp\Postgres\PostgresConnectionPool;
use Throwable;
use Yogi\ParallelQuery\Contracts\ParallelExecutor;
use Yogi\ParallelQuery\Exceptions\ParallelQueryException;
use Yogi\ParallelQuery\PlaceholderConverter;

use function Amp\async;
use function Amp\Future\await;

/**
 * Concurrent engine built on amphp/postgres.
 *
 * It opens its own PostgreSQL connection pool (amphp cannot ride on Laravel's
 * PDO handle — it speaks the wire protocol over its own non-blocking sockets),
 * dispatches every query with {@see async()}, and gathers them with
 * {@see await()}. Because every query is started before any is awaited, the
 * total wall-clock time is roughly the slowest single query, not their sum.
 *
 * The pool is always closed in `finally`, even when a query throws.
 */
final class AmphpExecutor implements ParallelExecutor
{
    /**
     * @param  array<string, mixed>  $connectionConfig  Laravel's pgsql connection config.
     */
    public function __construct(
        private readonly array $connectionConfig,
        private readonly int $maxConnections = 10,
        private readonly float $timeout = 15.0,
    ) {
    }

    public function run(array $compiled): array
    {
        $pool = new PostgresConnectionPool($this->buildConfig(), $this->maxConnections);

        try {
            $futures = [];

            foreach ($compiled as $index => $query) {
                $sql = PlaceholderConverter::convert($query->sql);
                $bindings = $query->bindings;

                // Each coroutine tags its own failure with the query index, so
                // the single await() below surfaces a precise error.
                $futures[$index] = async(function () use ($pool, $sql, $bindings, $index): array {
                    try {
                        $result = $bindings === []
                            ? $pool->query($sql)
                            : $pool->execute($sql, $bindings);

                        $rows = [];
                        foreach ($result as $row) {
                            /** @var array<string, mixed> $row */
                            $rows[] = $row;
                        }

                        return $rows;
                    } catch (ParallelQueryException $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        throw ParallelQueryException::queryFailed($index, $e);
                    }
                });
            }

            // await() resolves all futures concurrently and preserves their keys;
            // if any failed it rethrows that coroutine's exception (already a
            // ParallelQueryException carrying the failing index).
            $results = await($futures);
            ksort($results);

            return $results;
        } finally {
            $pool->close();
        }
    }

    private function buildConfig(): PostgresConfig
    {
        $config = $this->connectionConfig;

        return new PostgresConfig(
            host: (string) ($config['host'] ?? '127.0.0.1'),
            port: (int) ($config['port'] ?? PostgresConfig::DEFAULT_PORT),
            user: isset($config['username']) ? (string) $config['username'] : null,
            password: isset($config['password']) ? (string) $config['password'] : null,
            database: isset($config['database']) ? (string) $config['database'] : null,
        );
    }
}
