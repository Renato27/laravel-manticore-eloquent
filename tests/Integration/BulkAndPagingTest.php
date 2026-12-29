<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Large batches, empty filters and the ways of walking a table that the other files leave out.
*/

function bulkTable(): Builder
{
    return DB::connection('manticore')->table('bulk_docs');
}

function fillBulkTable(int $rows): void
{
    bulkTable()->insert(array_map(fn (int $id) => ['id' => $id, 'title' => "row {$id}", 'n' => $id % 3], range(1, $rows)));
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    $schema = Schema::connection('manticore');
    $schema->dropIfExists('bulk_docs');
    $schema->create('bulk_docs', function (Blueprint $table) {
        $table->text('title');
        $table->integer('n');
    });
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('bulk_docs');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('inserts 5000 rows at once and finds 4000 of them with whereIn()', function () {
    fillBulkTable(5000);
    $ids = array_map('strval', range(1, 4000));

    expect(bulkTable()->count())->toBe(5000)
        ->and(bulkTable()->whereIn('id', $ids)->get())->toHaveCount(4000)
        ->and(bulkTable()->whereNotIn('id', $ids)->count())->toBe(1000);
});

it('takes empty filters', function () {
    fillBulkTable(3);
    $ids = fn (Builder $query) => $query->orderBy('id')->pluck('id')->all();

    expect($ids(bulkTable()->whereIn('n', [])))->toBe([])
        ->and($ids(bulkTable()->whereNotIn('n', [])))->toBe([1, 2, 3])
        ->and($ids(bulkTable()->where('n', 1)->orWhereIn('n', [])))->toBe([1])
        ->and($ids(bulkTable()->whereIn('id', collect())))->toBe([]);
});

it('aggregates no rows, and pages past the last one', function () {
    fillBulkTable(3);
    $none = fn () => bulkTable()->where('n', 9);
    $past = bulkTable()->orderBy('id')->paginate(2, page: 9);

    expect($none()->count())->toBe(0)
        ->and($none()->sum('n'))->toEqual(0)
        ->and($none()->exists())->toBeFalse()
        ->and($past->items())->toBe([])
        ->and($past->total())->toBe(3)
        ->and(bulkTable()->orderBy('id')->simplePaginate(2, page: 9)->items())->toBe([]);
});

it('cursor paginates by two columns', function () {
    fillBulkTable(7);
    $seen = [];
    $cursor = null;

    do {
        $page = bulkTable()->orderBy('n')->orderByDesc('id')->cursorPaginate(2, ['*'], 'cursor', $cursor);
        array_push($seen, ...array_column($page->items(), 'id'));
    } while ($cursor = $page->nextCursor());

    expect($seen)->toBe([6, 3, 7, 4, 1, 5, 2]);
});

it('walks ids downwards with lazyByIdDesc()', function () {
    fillBulkTable(7);

    expect(bulkTable()->lazyByIdDesc(3)->pluck('id')->all())->toBe([7, 6, 5, 4, 3, 2, 1]);
});

it('deletes while chunkById() walks, without skipping a row', function () {
    fillBulkTable(7);
    $seen = [];

    bulkTable()->chunkById(2, function ($rows) use (&$seen) {
        array_push($seen, ...$rows->pluck('id')->all());
        bulkTable()->whereIn('id', $rows->pluck('id'))->delete();
    });

    expect($seen)->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and(bulkTable()->count())->toBe(0);
});
