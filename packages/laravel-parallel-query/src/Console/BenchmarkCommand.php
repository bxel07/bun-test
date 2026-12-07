<?php

namespace Yogi\ParallelQuery\Console;

use Illuminate\Console\Command;
use Yogi\ParallelQuery\CompiledQuery;
use Yogi\ParallelQuery\Contracts\ParallelExecutor;
use Yogi\ParallelQuery\Executors\AmphpExecutor;
use Yogi\ParallelQuery\Executors\SequentialExecutor;

/**
 * Benchmark the sequential vs amphp engines with N identical `pg_sleep` queries.
 *
 * Each query sleeps for `--delay` seconds, so the engines diverge sharply:
 *   - sequential runs them back-to-back  -> total ≈ N x delay
 *   - amphp runs them concurrently        -> total ≈ delay
 */
class BenchmarkCommand extends Command
{
    protected $signature = 'parallel:bench {--queries=5 : Number of queries to run} {--delay=0.2 : Seconds each query sleeps}';

    protected $description = 'Benchmark DB::parallel() engines with N pg_sleep() queries.';

    public function handle(): int
    {
        $queries = max(1, (int) $this->option('queries'));
        $delay = max(0.0, (float) $this->option('delay'));

        // N identical queries, each: sleep for `delay`, then return its index.
        // Casts keep the bound values valid for both PDO and amphp.
        $compiled = [];
        for ($n = 1; $n <= $queries; $n++) {
            $compiled[] = CompiledQuery::make(
                'select pg_sleep(?::float8) as slept, ?::int as n',
                [$delay, $n]
            );
        }

        $this->info(sprintf(
            'Running %d queries, each sleeping %.3fs, on PostgreSQL via both engines...',
            $queries,
            $delay
        ));
        $this->newLine();

        $rows = [];

        $rows[] = $this->benchmark(
            'sequential',
            $this->laravel->make(SequentialExecutor::class),
            $compiled,
            $queries,
            $delay,
            sprintf('~%.2f (N × delay)', $queries * $delay)
        );

        $rows[] = $this->benchmark(
            'amphp',
            $this->laravel->make(AmphpExecutor::class),
            $compiled,
            $queries,
            $delay,
            sprintf('~%.2f (≈ delay)', $delay)
        );

        $this->table(
            ['Engine', 'Queries', 'Delay (s)', 'Total (s)', 'Rows', 'Expected (s)'],
            $rows
        );

        $sequentialTotal = (float) $rows[0][3];
        $amphpTotal = (float) $rows[1][3];
        if ($amphpTotal > 0.0) {
            $this->newLine();
            $this->line(sprintf('  Speed-up (sequential / amphp): <info>%.1f×</info>', $sequentialTotal / $amphpTotal));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, CompiledQuery>  $compiled
     * @return array{0: string, 1: int, 2: string, 3: string, 4: int, 5: string}
     */
    private function benchmark(
        string $label,
        ParallelExecutor $executor,
        array $compiled,
        int $queries,
        float $delay,
        string $expected
    ): array {
        $start = hrtime(true);
        $results = $executor->run($compiled);
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;

        return [
            $label,
            $queries,
            number_format($delay, 3),
            number_format($elapsed, 3),
            count($results),
            $expected,
        ];
    }
}
