<?php

namespace Yogi\ParallelQuery;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Yogi\ParallelQuery\Console\BenchmarkCommand;
use Yogi\ParallelQuery\Contracts\ParallelExecutor;
use Yogi\ParallelQuery\Executors\AmphpExecutor;
use Yogi\ParallelQuery\Executors\SequentialExecutor;

class ParallelQueryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/parallel-query.php',
            'parallel-query'
        );

        // Concrete engines.
        $this->app->bind(SequentialExecutor::class, function (Application $app): SequentialExecutor {
            return new SequentialExecutor(
                $app->make(ConnectionResolverInterface::class),
                $this->connectionName($app),
            );
        });

        $this->app->bind(AmphpExecutor::class, function (Application $app): AmphpExecutor {
            $name = $this->connectionName($app);

            return new AmphpExecutor(
                (array) $app['config']->get("database.connections.{$name}", []),
                (int) $app['config']->get('parallel-query.max_connections', 10),
                (float) $app['config']->get('parallel-query.timeout', 15),
            );
        });

        // The engine selected by config('parallel-query.engine').
        $this->app->bind(ParallelExecutor::class, function (Application $app): ParallelExecutor {
            return $this->resolveEngine($app, (string) $app['config']->get('parallel-query.engine', 'sequential'));
        });

        $this->app->bind(ParallelQuery::class, function (Application $app): ParallelQuery {
            return new ParallelQuery(
                $app->make(ParallelExecutor::class),
                $app->make(ConnectionResolverInterface::class),
                $this->connectionName($app),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/parallel-query.php' => $this->app->configPath('parallel-query.php'),
        ], 'parallel-query-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                BenchmarkCommand::class,
            ]);
        }

        $this->registerMacro();
    }

    /**
     * Register DB::parallel() as a macro on the DatabaseManager.
     *
     * DatabaseManager::__call checks for a macro before forwarding to the default
     * connection, so DB::parallel([...]) resolves here.
     */
    protected function registerMacro(): void
    {
        $container = $this->app;

        DatabaseManager::macro('parallel', function (array $queries) use ($container) {
            /** @var \Illuminate\Contracts\Container\Container $container */
            return $container->make(ParallelQuery::class)->run($queries);
        });
    }

    /**
     * Resolve a concrete engine by name. New engines (e.g. "rust") slot in here.
     */
    protected function resolveEngine(Application $app, string $engine): ParallelExecutor
    {
        return match ($engine) {
            'amphp' => $app->make(AmphpExecutor::class),
            // TODO(rust): add 'rust' => $app->make(RustExecutor::class) here.
            default => $app->make(SequentialExecutor::class),
        };
    }

    /**
     * The connection parallel queries target. Defaults to the app's default
     * connection, which for this prototype is the PostgreSQL ("pgsql") one.
     */
    protected function connectionName(Application $app): string
    {
        return (string) $app['config']->get('database.default', 'pgsql');
    }
}
