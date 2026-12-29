<?php

namespace ManticoreEloquent;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;
use ManticoreEloquent\Database\ManticoreConnection;
use ManticoreEloquent\Database\ManticoreConnector;

class ManticoreEloquentServiceProvider extends ServiceProvider
{
    /**
     * Merge the package config and register the Manticore database driver.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/manticore-eloquent.php', 'manticore-eloquent');

        $this->registerManticoreDriver();
    }

    /**
     * Publish the config and wire up the connection and the macros.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/manticore-eloquent.php' => config_path('manticore-eloquent.php'),
        ], 'config');

        $this->registerManticoreDatabaseConnection();
        $this->registerBlueprintMacros();
        $this->registerEloquentMacros();
    }

    /**
     * getWithFacets() on Eloquent, since the query builder knows nothing of scopes and models.
     * Scopes are applied once, so that a with() they add is eager loaded, as get() does.
     *
     * @return void
     */
    protected function registerEloquentMacros(): void
    {
        EloquentBuilder::macro('getWithFacets', function (array $columns = ['*']) {
            $builder = $this->applyScopes();
            $result = $builder->getQuery()->getWithFacets($columns);
            $models = $builder->hydrate($result['rows']->all())->all();

            if (count($models) > 0) {
                $models = $builder->eagerLoadRelations($models);
            }

            $result['rows'] = $builder->getModel()->newCollection($models);

            return $result;
        });
    }

    /**
     * Register the "manticore" database driver (driver => 'manticore').
     *
     * @return void
     */
    protected function registerManticoreDriver(): void
    {
        $this->app->bind('db.connector.manticore', function () {
            return new ManticoreConnector;
        });

        Connection::resolverFor('manticore', function ($connection, $database, $prefix, $config) {
            return new ManticoreConnection($connection, $database, $prefix, $config);
        });
    }

    /**
     * Auto-derive the database connection from config/manticore-eloquent.php so users
     * don't have to edit config/database.php. Respects a manually-defined connection.
     *
     * @return void
     */
    protected function registerManticoreDatabaseConnection(): void
    {
        $name = (string) config('manticore-eloquent.connection', 'manticore');

        if (config("database.connections.{$name}") !== null) {
            return;
        }

        config([
            "database.connections.{$name}" => [
                'driver' => 'manticore',
                'host' => config('manticore-eloquent.host', '127.0.0.1'),
                'port' => config('manticore-eloquent.port', 9306),
                'database' => null,
                'username' => config('manticore-eloquent.username', null),
                'password' => config('manticore-eloquent.password', null),
                'engine' => config('manticore-eloquent.engine', null),
                'default_limit' => config('manticore-eloquent.default_limit', null),
                'prefix' => '',
            ],
        ]);
    }

    /**
     * Register the Manticore column types and table options on Blueprint. floatVectorArray defaults
     * to L2 only when indexed, so a similarity without knn reaches the grammar, which refuses it.
     *
     * @return void
     */
    protected function registerBlueprintMacros(): void
    {
        if (! Blueprint::hasMacro('mva')) {
            Blueprint::macro('mva', function (string $column) {
                return $this->addColumn('mva', $column);
            });
        }

        if (! Blueprint::hasMacro('mva64')) {
            Blueprint::macro('mva64', function (string $column) {
                return $this->addColumn('mva64', $column);
            });
        }

        if (! Blueprint::hasMacro('floatVector')) {
            Blueprint::macro('floatVector', function (string $column, ?int $dims = null, string $knnType = 'hnsw', string $similarity = 'L2', array $knnOptions = []) {
                return $this->addColumn('floatVector', $column, compact('dims', 'knnType', 'similarity', 'knnOptions'));
            });
        }

        if (! Blueprint::hasMacro('floatVectorArray')) {
            Blueprint::macro('floatVectorArray', function (string $column, ?int $dims = null, ?string $knnType = 'hnsw', ?string $similarity = null, array $knnOptions = []) {
                $similarity ??= $knnType === null ? null : 'L2';

                return $this->addColumn('floatVectorArray', $column, compact('dims', 'knnType', 'similarity', 'knnOptions'));
            });
        }

        if (! Blueprint::hasMacro('manticoreOptions')) {
            Blueprint::macro('manticoreOptions', function (array $options) {
                return $this->addCommand('manticoreTableOptions', compact('options'));
            });
        }

        if (! Blueprint::hasMacro('minInfixLen')) {
            Blueprint::macro('minInfixLen', function (int $length) {
                return $this->manticoreOptions(['min_infix_len' => $length]);
            });
        }

        if (! Blueprint::hasMacro('morphology')) {
            Blueprint::macro('morphology', function (string $morphology) {
                return $this->manticoreOptions(['morphology' => $morphology]);
            });
        }
    }
}
