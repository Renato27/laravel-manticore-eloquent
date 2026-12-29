<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreEloquent\Eloquent\ManticoreModel;

/*
| The search page of an application, with every part of it in one query.
*/

class SearchProduct extends ManticoreModel
{
    use SoftDeletes;

    protected $table = 'search_products';

    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::addGlobalScope('listed', fn (EloquentBuilder $query) => $query->where('listed', true));
    }
}

function productTable(): Builder
{
    return DB::connection('manticore')->table('search_products');
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    $schema = Schema::connection('manticore');
    $schema->dropIfExists('search_products');
    $schema->create('search_products', function (Blueprint $table) {
        $table->text('title');
        $table->string('brand');
        $table->integer('price');
        $table->boolean('listed');
        $table->floatVector('v', 2);
        $table->softDeletes();
    });

    productTable()->insert(array_map(fn (array $row) => array_combine(['id', 'title', 'brand', 'price', 'listed', 'v'], $row), [
        [1, 'red running shoe', 'acme', 50, true, [0, 0]],
        [2, 'blue running shoe', 'acme', 80, true, [0, 1]],
        [3, 'green running shoe', 'zeta', 90, true, [0, 2]],
        [4, 'running sock', 'zeta', 5, true, [9, 9]],
        [5, 'hidden running shoe', 'acme', 60, false, [0, 3]],
    ]));
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('search_products');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('searches, filters, facets, highlights and pages in one flow', function () {
    $search = fn () => productTable()->matchText('running "shoe')->whereBetween('price', ['50', '90'])->where('listed', true);

    $result = $search()->select('id')->highlight('title')->facet('brand')->orderBy('price')->forPage(2, 2)->getWithFacets();

    expect($result['rows']->pluck('id')->all())->toBe([3])
        ->and($result['rows'][0]->highlight)->toBe('green <b>running shoe</b>')
        ->and($result['facets']['brand']->pluck('count(*)', 'brand')->all())->toEqual(['acme' => 2, 'zeta' => 1])
        ->and($search()->count())->toBe(3)
        ->and($search()->orderBy('price')->paginate(2, page: 2)->total())->toBe(3);
});

it('runs knn() with match() and filters, and counts and pages the result', function () {
    $search = fn () => productTable()->match('shoe')->knn('v', [0.0, 0.0], 10)->where('price', '>', '50')->where('listed', true);

    expect($search()->pluck('id')->all())->toBe([2, 3])
        ->and($search()->count())->toBe(2)
        ->and($search()->paginate(1, page: 2)->pluck('id')->all())->toBe([3]);
});

it('updates and deletes what a search matches', function () {
    productTable()->match('sock')->update(['price' => '7']);
    productTable()->match('green')->delete();

    expect(productTable()->where('id', 4)->value('price'))->toBe(7)
        ->and(productTable()->orderBy('id')->pluck('id')->all())->toBe([1, 2, 4, 5]);
});

it('keeps global scopes and soft deletes in a search on a model', function () {
    $ids = fn () => SearchProduct::query()->match('shoe')->orderBy('id')->pluck('id')->all();

    expect($ids())->toBe([1, 2, 3]);

    SearchProduct::query()->find(2)->delete();

    expect($ids())->toBe([1, 3])
        ->and(SearchProduct::withTrashed()->match('shoe')->orderBy('id')->pluck('id')->all())->toBe([1, 2, 3])
        ->and(SearchProduct::onlyTrashed()->match('shoe')->pluck('id')->all())->toBe([2])
        ->and(SearchProduct::query()->match('shoe')->paginate(1)->total())->toBe(2);

    SearchProduct::onlyTrashed()->match('blue')->restore();

    expect($ids())->toBe([1, 2, 3]);
});

// Buddy runs a knn() by a numeric id, and gets each of these wrong. ServerLimitsTest shows it.
it('limits, pages and returns every neighbour of a numeric id', function () {
    productTable()->insert(array_map(fn (int $i) => ['id' => $i, 'title' => 'x', 'price' => $i, 'v' => [0, $i]], range(10, 1200)));
    $near = fn () => productTable()->knn('v', 1, 5);

    expect($near()->limit(3)->pluck('price')->all())->toBe([80, 90, 60])
        ->and($near()->limit(3)->cursor()->pluck('price')->all())->toBe([80, 90, 60])
        ->and($near()->paginate(3, page: 1)->pluck('id')->all())->toBe([2, 3, 5])
        ->and($near()->paginate(3, page: 2)->pluck('id')->all())->toBe([10, 11, 12])
        ->and($near()->get())->toHaveCount($near()->count())
        ->and($near()->count())->toBe(1195);
});
