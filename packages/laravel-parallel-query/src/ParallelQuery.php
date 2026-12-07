<?php

namespace Yogi\ParallelQuery;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Yogi\ParallelQuery\Contracts\ParallelExecutor;
use Yogi\ParallelQuery\Exceptions\ParallelQueryException;

/**
 * The engine-agnostic API layer behind DB::parallel().
 *
 * Responsibilities:
 *   1. Guard rails (no transactions, SELECT only).
 *   2. Compile each Eloquent/Query builder into a {@see CompiledQuery}.
 *   3. Hand the batch to whichever {@see ParallelExecutor} is configured.
 *   4. Map raw rows back onto the original queries, preserving input order:
 *        - an Eloquent builder  -> Collection of hydrated models
 *        - a Query builder       -> Collection of stdClass rows
 *        - a raw SQL string      -> Collection of stdClass rows
 *
 * The raw-string form exists mainly so the SELECT-only guard is meaningful and
 * testable: a builder always compiles to a SELECT, a hand-written string may not.
 */
final class ParallelQuery
{
    public function __construct(
        private readonly ParallelExecutor $executor,
        private readonly ConnectionResolverInterface $resolver,
        private readonly ?string $connection = null,
    ) {
    }

    /**
     * @param  array<array-key, EloquentBuilder|QueryBuilder|string>  $queries
     * @return array<array-key, Collection<int, mixed>>
     */
    public function run(array $queries): array
    {
        $this->guardNotInTransaction();

        if ($queries === []) {
            return [];
        }

        $keys = array_keys($queries);
        $queries = array_values($queries);

        /** @var array<int, CompiledQuery> $compiled */
        $compiled = [];
        /** @var array<int, callable(array<int, array<string, mixed>>): Collection<int, mixed>> $mappers */
        $mappers = [];

        foreach ($queries as $index => $query) {
            [$compiled[$index], $mappers[$index]] = $this->compile($index, $query);
        }

        $raw = $this->executor->run($compiled);

        // Re-attach the caller's original keys, in the original order.
        $output = [];
        foreach ($queries as $index => $query) {
            $output[$keys[$index]] = $mappers[$index]($raw[$index]);
        }

        return $output;
    }

    /**
     * @param  EloquentBuilder|QueryBuilder|string  $query
     * @return array{0: CompiledQuery, 1: callable(array<int, array<string, mixed>>): Collection<int, mixed>}
     */
    private function compile(int $index, mixed $query): array
    {
        if (is_string($query)) {
            $compiled = CompiledQuery::make($query, []);
            $this->guardIsSelect($index, $compiled->sql);

            return [$compiled, $this->stdClassMapper()];
        }

        if ($query instanceof EloquentBuilder) {
            $compiled = CompiledQuery::make($query->toSql(), $query->getBindings());
            $this->guardIsSelect($index, $compiled->sql);

            $model = $query->getModel();
            $mapper = static fn (array $rows): Collection => $model->hydrate($rows);

            return [$compiled, $mapper];
        }

        if ($query instanceof QueryBuilder) {
            $compiled = CompiledQuery::make($query->toSql(), $query->getBindings());
            $this->guardIsSelect($index, $compiled->sql);

            return [$compiled, $this->stdClassMapper()];
        }

        throw new InvalidArgumentException(sprintf(
            'DB::parallel() query #%d must be an Eloquent builder, Query builder or SQL string, %s given.',
            $index,
            get_debug_type($query)
        ));
    }

    /**
     * Mapper that turns raw associative rows into a Collection of stdClass,
     * matching what Query Builder's get() returns.
     *
     * @return callable(array<int, array<string, mixed>>): Collection<int, object>
     */
    private function stdClassMapper(): callable
    {
        return static fn (array $rows): Collection => (new Collection($rows))
            ->map(static fn (array $row): object => (object) $row);
    }

    private function guardIsSelect(int $index, string $sql): void
    {
        if (preg_match('/^\s*select\b/i', $sql) !== 1) {
            throw ParallelQueryException::notASelect($index, $sql);
        }
    }

    private function guardNotInTransaction(): void
    {
        $level = $this->resolver->connection($this->connection)->transactionLevel();

        if ($level > 0) {
            throw ParallelQueryException::insideTransaction($level);
        }
    }
}
