<?php

namespace Yogi\ParallelQuery;

use DateTimeInterface;

/**
 * An immutable, engine-ready representation of one query.
 *
 * `sql` is Laravel's compiled SQL and still uses `?` placeholders — the exact
 * form PDO wants. Engines that need PostgreSQL's native `$1, $2` placeholders
 * (amphp, and later Rust/SQLx) convert it themselves via {@see PlaceholderConverter}.
 *
 * `bindings` are normalized once, here, so every engine receives the same scalar
 * values regardless of what the Query Builder handed us.
 */
final class CompiledQuery
{
    /**
     * @param  list<scalar|null>  $bindings
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings,
    ) {
    }

    /**
     * Build from raw SQL + raw bindings, normalizing the bindings.
     *
     * @param  array<array-key, mixed>  $bindings
     */
    public static function make(string $sql, array $bindings): self
    {
        return new self($sql, self::normalizeBindings($bindings));
    }

    /**
     * Normalize a list of bindings.
     *
     * Rules (as specified):
     *   - DateTimeInterface  -> 'Y-m-d H:i:s' string
     *   - bool               -> left as bool
     *   - null               -> left as null
     *   - everything else    -> left as-is
     *
     * Keys are dropped so the result is a positional list matching `?` order.
     *
     * @param  array<array-key, mixed>  $bindings
     * @return list<scalar|null>
     */
    public static function normalizeBindings(array $bindings): array
    {
        return array_values(array_map(
            static fn (mixed $binding): mixed => self::normalizeBinding($binding),
            $bindings
        ));
    }

    public static function normalizeBinding(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        // bool stays bool, null stays null, scalars pass through unchanged.
        return $value;
    }
}
