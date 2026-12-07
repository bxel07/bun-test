<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Execution engine
    |--------------------------------------------------------------------------
    |
    | Which executor DB::parallel() uses:
    |   - "sequential": run queries one by one through Laravel's PDO connection.
    |                   This is the baseline / safe fallback and needs no extras.
    |   - "amphp":      run queries concurrently using amphp/postgres.
    |
    | A future "rust" engine (ext-php-rs + SQLx) will plug in here as well; the
    | API (ParallelExecutor) stays the same, only this value changes.
    |
    */
    'engine' => env('PARALLEL_QUERY_ENGINE', 'sequential'),

    /*
    |--------------------------------------------------------------------------
    | Max connections (concurrency)
    |--------------------------------------------------------------------------
    |
    | Upper bound on simultaneous PostgreSQL connections the amphp pool opens.
    | Ignored by the sequential engine.
    |
    */
    'max_connections' => (int) env('PARALLEL_QUERY_MAX_CONNECTIONS', 10),

    /*
    |--------------------------------------------------------------------------
    | Timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | Soft upper bound (in seconds) for how long a single parallel query may run
    | before the amphp engine cancels it.
    |
    */
    'timeout' => (float) env('PARALLEL_QUERY_TIMEOUT', 15),

];
