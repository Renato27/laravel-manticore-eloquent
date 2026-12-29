<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The migration commands of an application, run through artisan.
*/

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }
});

/**
 * Write two migrations, run the test body and clean up. migrate:fresh and db:wipe drop every
 * table on the server, so this runs only against a server without any.
 */
function withMigrations(Closure $body): void
{
    $schema = Schema::connection('manticore');

    if ($schema->getTables() !== []) {
        test()->markTestSkipped('This test drops every table, and the server has tables of its own.');
    }

    $path = sys_get_temp_dir().'/manticore-migrations-'.uniqid();
    mkdir($path);

    $write = fn (string $file, string $up, string $down) => file_put_contents("{$path}/{$file}.php", <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void { {$up} }

            public function down(): void { {$down} }
        };
        PHP);

    $write(
        '2026_01_01_000000_create_cycle_docs',
        "Schema::create('cycle_docs', function (Blueprint \$table) { \$table->id(); \$table->text('title'); \$table->timestamps(); });",
        "Schema::drop('cycle_docs');",
    );
    $write(
        '2026_01_02_000000_add_views_to_cycle_docs',
        "Schema::table('cycle_docs', fn (Blueprint \$table) => \$table->integer('views'));",
        "Schema::table('cycle_docs', fn (Blueprint \$table) => \$table->dropColumn('views'));",
    );

    $artisan = function (string $command, array $options = []) use ($path): string {
        if (str_starts_with($command, 'migrate') && $command !== 'migrate:status') {
            $options += ['--force' => true];
        }

        if (str_starts_with($command, 'migrate')) {
            $options += ['--path' => $path, '--realpath' => true];
        }

        expect(Artisan::call($command, $options + ['--database' => 'manticore']))->toBe(0);

        return Artisan::output();
    };

    try {
        $body($artisan);
    } finally {
        $schema->dropAllTables();
        array_map('unlink', glob("{$path}/*.php"));
        rmdir($path);
    }
}

/**
 * A filter by a numeric string only works when the driver knows the type of the column.
 */
function expectCycleTableToWork(): void
{
    $table = DB::connection('manticore')->table('cycle_docs');
    $table->replace(['id' => 1, 'title' => 'a', 'views' => '5']);

    expect(DB::connection('manticore')->table('cycle_docs')->where('views', '>=', '5')->count())->toBe(1);
}

it('runs the whole cycle of the migration commands', function () {
    withMigrations(function (Closure $artisan) {
        $schema = Schema::connection('manticore');

        expect($artisan('migrate', ['--pretend' => true]))->toContain('cycle_docs')
            ->and($schema->hasTable('cycle_docs'))->toBeFalse();

        $artisan('migrate');
        expect($schema->hasColumn('cycle_docs', 'views'))->toBeTrue()
            ->and($artisan('migrate'))->toContain('Nothing to migrate')
            ->and($artisan('migrate:status'))->toContain('add_views_to_cycle_docs');
        expectCycleTableToWork();

        $artisan('migrate:rollback', ['--step' => 1]);
        expect($schema->hasColumn('cycle_docs', 'views'))->toBeFalse();

        $artisan('migrate');
        expectCycleTableToWork();

        foreach (['migrate:refresh', 'migrate:fresh'] as $command) {
            $artisan($command);
            expect(DB::connection('manticore')->table('cycle_docs')->count())->toBe(0);
            expectCycleTableToWork();
        }

        $artisan('migrate:reset');
        expect($schema->hasTable('cycle_docs'))->toBeFalse()
            ->and($schema->hasTable('migrations'))->toBeTrue();
    });
});

it('drops every table with db:wipe, one whose name needs backticks too', function () {
    withMigrations(function (Closure $artisan) {
        $artisan('migrate');
        Schema::connection('manticore')->create('1cycle', fn ($table) => $table->integer('n'));

        $artisan('db:wipe', ['--force' => true]);

        expect(Schema::connection('manticore')->getTables())->toBe([]);
    });
});
