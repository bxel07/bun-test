# `DB::parallel()` — parallel SELECT prototype (Laravel + PostgreSQL)

Run several **independent** `SELECT` queries concurrently within a single request
and get the results back **in the same order you asked for them**.

This is a prototype. The API layer is deliberately separated from the execution
engine so the current `amphp/postgres` engine can later be swapped for a Rust
engine (`ext-php-rs` + `SQLx`) without touching the calling code — see
[Where the Rust engine plugs in](#todo-where-the-rust-engine-plugs-in).

- **Laravel:** 13.x (`laravel/framework ^13.17`)
- **PHP:** `^8.3`
- **PostgreSQL:** 16 (connection `pgsql`)
- **Async engine:** `amphp/postgres ^2.2` (`amphp/amp` v3, `revolt/event-loop`)
- **Tests:** Pest 4

The feature lives in a local package at
[`packages/laravel-parallel-query`](packages/laravel-parallel-query), registered
through a `path` repository in the root [`composer.json`](composer.json) under the
namespace `Yogi\ParallelQuery`.

---

## Install / run locally

```bash
# 1. Dependencies
composer install

# 2. App key + env (DB defaults point at the Postgres container below)
cp .env.example .env
php artisan key:generate

# 3. Start PostgreSQL (Podman)
podman compose up -d
# (plain Docker works too: `docker compose up -d` — same compose.yml)

# 4. Migrate (creates the demo `posts` table used by the tests)
php artisan migrate

# 5. Tests
./vendor/bin/pest

# 6. Benchmark
php artisan parallel:bench
```

---

## Usage

`DB::parallel()` accepts an array of **Eloquent builders**, **Query builders**, or
raw **SQL strings**, and returns an array of `Illuminate\Support\Collection` keyed
and ordered exactly like the input.

```php
use Illuminate\Support\Facades\DB;
use App\Models\Post;

[$published, $popular, $recent] = array_values(DB::parallel([
    Post::query()->where('published', true),          // -> Collection<Post>   (hydrated models)
    DB::table('posts')->orderByDesc('views')->limit(5), // -> Collection<stdClass>
    'select * from posts order by created_at desc',    // -> Collection<stdClass>
]));
```

- An **Eloquent builder** result is hydrated back into a `Collection` of models
  (via `hydrate()`), with casts applied.
- A **Query builder** or **raw SQL string** result becomes a `Collection` of
  `stdClass` rows — the same shape `->get()` returns.

String keys are preserved:

```php
$results = DB::parallel([
    'users'  => DB::table('users')->where('active', true),
    'orders' => DB::table('orders')->whereDate('created_at', today()),
]);

$results['users'];   // Collection
$results['orders'];  // Collection
```

### Behaviour rules

| Rule | What happens |
|------|--------------|
| Called inside a transaction (`DB::transactionLevel() > 0`) | Throws `ParallelQueryException` — parallel queries use independent connections and would not see the transaction. |
| A query is not a `SELECT` | Throws `ParallelQueryException`, naming the offending index. |
| A single query fails | Throws `ParallelQueryException`, naming the index that failed (its `queryIndex`), with the driver error as `previous`. |
| Binding normalization | `DateTimeInterface → 'Y-m-d H:i:s'`; `bool` stays `bool`; `null` stays `null`. |
| Result order | Always matches input order (and keys). |
| amphp pool | Always closed in a `finally` block. |

---

## Configuration

Publish the config (already published in this repo as
[`config/parallel-query.php`](config/parallel-query.php)):

```bash
php artisan vendor:publish --tag=parallel-query-config
```

| Key | Env | Default | Meaning |
|-----|-----|---------|---------|
| `engine` | `PARALLEL_QUERY_ENGINE` | `sequential` | `sequential` (PDO, baseline/fallback) or `amphp` (concurrent). |
| `max_connections` | `PARALLEL_QUERY_MAX_CONNECTIONS` | `10` | Max simultaneous PostgreSQL connections the amphp pool opens. For true `≈ delay` timing, keep this `≥` the number of queries. |
| `timeout` | `PARALLEL_QUERY_TIMEOUT` | `15` | Soft per-query time budget (seconds) for the amphp engine. |

The engine targets the app's **default** connection (`pgsql` here).

---

## Architecture

```
DB::parallel([...])                      ← macro on DatabaseManager
        │
        ▼
ParallelQuery                            ← API layer (engine-agnostic)
   • guards: no transaction, SELECT only
   • compiles Builder → CompiledQuery (sql + normalized bindings)
   • maps raw rows back (hydrate / stdClass), preserving order
        │
        ▼
ParallelExecutor (interface)             ← the engine boundary
   run(array $compiled): array
        ├── SequentialExecutor  → Laravel PDO, one by one (baseline / fallback)
        ├── AmphpExecutor       → amphp/postgres, Amp\async + Amp\Future\await
        └── RustExecutor        → (future) ext-php-rs + SQLx   ◀── TODO
```

Everything above `ParallelExecutor` is engine-agnostic; everything below is a
concrete engine. `CompiledQuery` keeps Laravel's `?` placeholders; engines that
need PostgreSQL's native `$1, $2` placeholders convert them with
`PlaceholderConverter` (literal-aware: it skips `?` inside string literals and
handles escaped `''` quotes).

---

## Benchmark

`php artisan parallel:bench {--queries=5} {--delay=0.2}` runs N
`select pg_sleep(delay), n` queries with **both** engines and prints the totals.

Measured on the bundled Postgres 16 container (Podman):

```
$ php artisan parallel:bench
+------------+---------+-----------+-----------+------+-------------------+
| Engine     | Queries | Delay (s) | Total (s) | Rows | Expected (s)      |
+------------+---------+-----------+-----------+------+-------------------+
| sequential | 5       | 0.200     | 1.024     | 5    | ~1.00 (N × delay) |
| amphp      | 5       | 0.200     | 0.234     | 5    | ~0.20 (≈ delay)   |
+------------+---------+-----------+-----------+------+-------------------+
  Speed-up (sequential / amphp): 4.4×

$ php artisan parallel:bench --queries=8 --delay=0.25
+------------+---------+-----------+-----------+------+-------------------+
| Engine     | Queries | Delay (s) | Total (s) | Rows | Expected (s)      |
+------------+---------+-----------+-----------+------+-------------------+
| sequential | 8       | 0.250     | 2.027     | 8    | ~2.00 (N × delay) |
| amphp      | 8       | 0.250     | 0.304     | 8    | ~0.25 (≈ delay)   |
+------------+---------+-----------+-----------+------+-------------------+
  Speed-up (sequential / amphp): 6.7×
```

Sequential scales with `N × delay`; amphp stays flat at `≈ delay` as long as
`max_connections ≥ N`.

---

## Testing notes

- **Unit** ([`tests/Unit/PlaceholderConverterTest.php`](tests/Unit/PlaceholderConverterTest.php)):
  placeholder conversion — ordinary `?`, `?` inside strings, escaped `''`, no placeholders.
- **Feature** ([`tests/Feature/ParallelQueryTest.php`](tests/Feature/ParallelQueryTest.php),
  real Postgres): `sequential` and `amphp` return **identical** results for both
  Eloquent and Query Builder; order preserved; the `DB::parallel()` macro for both
  engines; and the transaction / non-SELECT exceptions.
- `RefreshDatabase` is **not** used in the feature tests on purpose: it keeps an
  open transaction (which `DB::parallel()` refuses) and would hide uncommitted
  rows from amphp's separate connection. The tests seed committed rows and clean
  up by hand.

---

## Limitations (prototype scope)

- **Read-only.** SELECT only. No writes, no transactions.
- **No eager loading.** `with()` relations are out of scope.
- **No per-query connection selection.** All queries run on the default (`pgsql`)
  connection.
- **Numeric typing.** PDO returns `float8`/`numeric` as strings while amphp returns
  native floats. Integer, boolean, text and timestamp columns match exactly across
  both engines (which is why the demo schema avoids floats). The future Rust engine
  will define one canonical type mapping.
- **JSON `?` operators.** PostgreSQL's `?`, `?|`, `?&` JSON operators are treated as
  bind placeholders by `PlaceholderConverter`. Laravel's grammar doesn't emit them as
  bare `?`, so this is fine in practice but worth knowing.

---

## TODO: where the Rust engine plugs in

The Rust engine (`ext-php-rs` + `SQLx`) will be a **drop-in** `ParallelExecutor`.
Nothing in the API layer (`ParallelQuery`, `CompiledQuery`, the `DB::parallel()`
macro, result mapping) should need to change.

1. **Add the executor:** `packages/laravel-parallel-query/src/Executors/RustExecutor.php`
   implementing `Yogi\ParallelQuery\Contracts\ParallelExecutor`. It receives the same
   `CompiledQuery[]` (SQL with `?` placeholders + normalized bindings) and must return
   rows keyed by input index, in input order — exactly like the existing engines.
   Inside it, hand the batch to the PHP extension and let SQLx run the queries on its
   own async runtime / connection pool.

2. **Register it** in `ParallelQueryServiceProvider::resolveEngine()`:

   ```php
   // ParallelQueryServiceProvider::resolveEngine()
   return match ($engine) {
       'amphp' => $app->make(AmphpExecutor::class),
       'rust'  => $app->make(RustExecutor::class), // ◀── add this
       default => $app->make(SequentialExecutor::class),
   };
   ```

3. **Switch to it** with no code change in the app:

   ```dotenv
   PARALLEL_QUERY_ENGINE=rust
   ```

The feature test suite already asserts that `sequential` and `amphp` produce
identical results; add `rust` to that parity matrix and it is validated the same way.
