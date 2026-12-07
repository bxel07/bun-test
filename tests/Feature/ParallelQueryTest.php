<?php

use App\Models\Post;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Yogi\ParallelQuery\Executors\AmphpExecutor;
use Yogi\ParallelQuery\Executors\SequentialExecutor;
use Yogi\ParallelQuery\Exceptions\ParallelQueryException;
use Yogi\ParallelQuery\ParallelQuery;

/*
|--------------------------------------------------------------------------
| These tests hit a REAL PostgreSQL (see docker-compose.yml / phpunit.xml).
|
| RefreshDatabase is deliberately NOT used: it would (a) keep an open
| transaction, which DB::parallel() refuses, and (b) hide uncommitted rows
| from amphp's separate connection. Instead we seed committed rows and clean
| up by hand.
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    // Idempotent: migrations already applied are skipped.
    Artisan::call('migrate', ['--force' => true]);

    DB::table('posts')->delete();

    DB::table('posts')->insert([
        ['title' => 'Alpha', 'views' => 10, 'published' => true,  'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
        ['title' => 'Bravo', 'views' => 30, 'published' => false, 'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['title' => 'Charlie', 'views' => 20, 'published' => true, 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
    ]);
});

/**
 * Build a ParallelQuery bound to a specific engine, bypassing config so a single
 * test run can exercise both engines side by side.
 *
 * @param  array<array-key, mixed>  $queries
 * @return array<array-key, \Illuminate\Support\Collection<int, mixed>>
 */
function runWith(string $engine, array $queries): array
{
    $resolver = app('db');
    $name = config('database.default');

    $executor = $engine === 'amphp'
        ? new AmphpExecutor((array) config("database.connections.{$name}"))
        : new SequentialExecutor($resolver, $name);

    return (new ParallelQuery($executor, $resolver, $name))->run($queries);
}

it('returns identical Query Builder results for sequential and amphp', function () {
    $queries = fn () => [
        DB::table('posts')->where('published', true)->orderBy('id'),
        DB::table('posts')->orderByDesc('views'),
        DB::table('posts')->where('views', '>', 15)->orderBy('id'),
    ];

    $sequential = runWith('sequential', $queries());
    $amphp = runWith('amphp', $queries());

    // Same number of result sets, same keys, same order.
    expect(array_keys($amphp))->toBe(array_keys($sequential));

    foreach ($sequential as $i => $collection) {
        expect($amphp[$i]->toArray())->toEqual($collection->toArray());
    }

    // Sanity: the mapping actually produced the expected content.
    expect($sequential[0])->toHaveCount(2)
        ->and($sequential[0]->first()->title)->toBe('Alpha')
        ->and($sequential[1]->first()->title)->toBe('Bravo'); // highest views
});

it('returns identical Eloquent results (hydrated models) for sequential and amphp', function () {
    $queries = fn () => [
        Post::query()->where('published', true)->orderBy('id'),
        Post::query()->orderByDesc('views'),
    ];

    $sequential = runWith('sequential', $queries());
    $amphp = runWith('amphp', $queries());

    foreach ($sequential as $i => $collection) {
        // Hydrated into Eloquent models.
        expect($collection->first())->toBeInstanceOf(Post::class);
        expect($amphp[$i]->first())->toBeInstanceOf(Post::class);

        // Identical attribute payloads across engines.
        expect($amphp[$i]->toArray())->toEqual($collection->toArray());
    }

    // Casts applied equally: views is int, published is bool.
    $first = $sequential[0]->first();
    expect($first->views)->toBeInt()
        ->and($first->published)->toBeBool();
});

it('preserves input order in the output', function () {
    $results = runWith('amphp', [
        'first' => DB::table('posts')->where('title', 'Alpha'),
        'second' => DB::table('posts')->where('title', 'Bravo'),
        'third' => DB::table('posts')->where('title', 'Charlie'),
    ]);

    expect(array_keys($results))->toBe(['first', 'second', 'third'])
        ->and($results['first']->first()->title)->toBe('Alpha')
        ->and($results['second']->first()->title)->toBe('Bravo')
        ->and($results['third']->first()->title)->toBe('Charlie');
});

it('runs amphp queries concurrently (faster than sequential for pg_sleep)', function () {
    $queries = fn () => array_fill(0, 3, 'select pg_sleep(0.2), 1 as n');

    $start = hrtime(true);
    runWith('sequential', $queries());
    $sequentialTime = (hrtime(true) - $start) / 1e9;

    $start = hrtime(true);
    runWith('amphp', $queries());
    $amphpTime = (hrtime(true) - $start) / 1e9;

    // Sequential ≈ 3 × 0.2 = 0.6s; amphp ≈ 0.2s. Leave generous headroom.
    expect($sequentialTime)->toBeGreaterThan(0.5);
    expect($amphpTime)->toBeLessThan($sequentialTime * 0.6);
});

it('throws naming the engine-agnostic rule when called inside a transaction', function () {
    DB::transaction(function () {
        runWith('sequential', [DB::table('posts')]);
    });
})->throws(ParallelQueryException::class, 'cannot run inside a database transaction');

it('rejects a non-SELECT query, naming the offending index', function () {
    runWith('sequential', [
        DB::table('posts'),              // #0 ok
        'delete from posts where id = 1', // #1 not a select
    ]);
})->throws(ParallelQueryException::class, 'Query #1 is not a SELECT');

it('exposes DB::parallel() as a macro honoring the configured engine', function (string $engine) {
    config()->set('parallel-query.engine', $engine);
    app()->forgetInstance(ParallelQuery::class); // rebind with the new engine

    $results = DB::parallel([
        'published' => Post::query()->where('published', true)->orderBy('id'),
        'top' => DB::table('posts')->orderByDesc('views'),
    ]);

    expect(array_keys($results))->toBe(['published', 'top'])
        ->and($results['published']->first())->toBeInstanceOf(Post::class)
        ->and($results['published'])->toHaveCount(2)
        ->and($results['top']->first()->title)->toBe('Bravo');
})->with(['sequential', 'amphp']);
