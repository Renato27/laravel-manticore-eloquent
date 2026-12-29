<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreEloquent\Eloquent\ManticoreModel;

class FacetDocument extends ManticoreModel
{
    protected $table = 'facet_docs';

    protected $guarded = [];

    public $timestamps = false;

    public function twin()
    {
        return $this->hasOne(self::class, 'id', 'id');
    }
}

class EagerFacetDocument extends FacetDocument
{
    protected static function booted(): void
    {
        static::addGlobalScope('twin', fn ($query) => $query->with('twin'));
    }
}

function facetTable(): Builder
{
    return DB::connection('manticore')->table('facet_docs');
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    Schema::connection('manticore')->dropIfExists('facet_docs');
    Schema::connection('manticore')->create('facet_docs', function (Blueprint $table) {
        $table->text('title');
        $table->string('category');
        $table->integer('year');
        $table->json('meta');
    });

    facetTable()->insert([
        ['id' => 1, 'title' => 'alpha', 'category' => 'a', 'year' => 2020, 'meta' => '{"author":"ann"}'],
        ['id' => 2, 'title' => 'alpha', 'category' => 'a', 'year' => 2021, 'meta' => '{"author":"ann"}'],
        ['id' => 3, 'title' => 'alpha', 'category' => 'b', 'year' => 2021, 'meta' => '{"author":"bob"}'],
        ['id' => 4, 'title' => 'beta', 'category' => 'c', 'year' => 2022, 'meta' => '{"author":"ann"}'],
    ]);
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('facet_docs');
    } catch (Throwable $e) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('returns the rows and each facet', function () {
    $result = facetTable()->match('alpha')->facet('category')->facet('year')->getWithFacets();

    expect($result['rows'])->toHaveCount(3)
        ->and($result['rows']->sortBy('id')->pluck('id')->all())->toBe([1, 2, 3])
        ->and(array_keys($result['facets']))->toBe(['category', 'year'])
        ->and($result['facets']['category']->pluck('count(*)', 'category')->sortKeys()->all())->toEqual(['a' => 2, 'b' => 1])
        ->and($result['facets']['year']->pluck('count(*)', 'year')->sortKeys()->all())->toEqual([2020 => 1, 2021 => 2]);
});

it('names a facet by its alias', function () {
    $result = facetTable()->facet('category', 'kind')->getWithFacets();

    expect(array_keys($result['facets']))->toBe(['kind'])
        ->and($result['facets']['kind']->first())->toHaveProperty('kind');
});

it('respects filters and a limit on the rows', function () {
    $result = facetTable()->where('year', '2021')->limit(1)->facet('category')->getWithFacets(['id']);

    expect($result['rows'])->toHaveCount(1)
        ->and(array_keys((array) $result['rows']->first()))->toBe(['id'])
        ->and($result['facets']['category']->pluck('count(*)', 'category')->sortKeys()->all())->toEqual(['a' => 1, 'b' => 1]);
});

it('returns no facets when none were asked for', function () {
    expect(facetTable()->getWithFacets())->toMatchArray(['facets' => []])
        ->and(facetTable()->getWithFacets()['rows'])->toHaveCount(4);
});

it('works from a model', function () {
    $result = FacetDocument::query()->facet('category')->getWithFacets();

    expect($result['rows'])->toHaveCount(4)
        ->and($result['rows']->first())->toBeInstanceOf(FacetDocument::class)
        ->and($result['facets']['category'])->toHaveCount(3);
});

it('reads only the given columns from a model', function () {
    $row = FacetDocument::query()->facet('category')->getWithFacets(['id'])['rows']->first();

    expect(array_keys($row->getAttributes()))->toBe(['id']);
});

it('applies the global scopes of a model', function () {
    $model = new class extends FacetDocument
    {
        protected static function booted(): void
        {
            self::addGlobalScope('recent', fn ($query) => $query->where('year', 2022));
        }
    };

    expect($model->newQuery()->facet('category')->getWithFacets()['rows']->pluck('id')->all())->toBe([4]);
});

it('runs a raw facet with its own order and limit, named by its field or its alias', function () {
    $result = facetTable()->limit(1)
        ->facet(DB::raw('category ORDER BY COUNT(*) DESC LIMIT 1'))
        ->facet(DB::raw('year AS published ORDER BY year DESC LIMIT 2'))
        ->getWithFacets();

    expect(array_keys($result['facets']))->toBe(['category', 'published'])
        ->and($result['facets']['category']->pluck('count(*)', 'category')->all())->toEqual(['a' => 2])
        ->and($result['facets']['published']->pluck('published')->all())->toEqual([2022, 2021]);
});

it('counts a facet on a JSON path', function () {
    $result = facetTable()->match('alpha')->facet('meta.author')->getWithFacets();

    expect(array_keys($result['facets']))->toBe(['meta.author'])
        ->and($result['facets']['meta.author']->mapWithKeys(fn ($row) => [$row->{'meta.author'} => $row->{'count(*)'}])->sortKeys()->all())->toEqual(['ann' => 2, 'bob' => 1]);
});

it('names a facet on a JSON path by its alias, which pluck() can read', function () {
    $result = facetTable()->match('alpha')->facet('meta.author', 'author')->getWithFacets();

    expect($result['facets']['author']->pluck('count(*)', 'author')->sortKeys()->all())->toEqual(['ann' => 2, 'bob' => 1]);
});

it('refuses a facet field that would reach the server as SQL', function () {
    expect(fn () => facetTable()->facet('category LIMIT 1; DELETE FROM facet_docs')->getWithFacets())->toThrow(InvalidArgumentException::class)
        ->and(facetTable()->count())->toBe(4);
});

it('keeps get() returning only the rows', function () {
    expect(facetTable()->facet('category')->get())->toHaveCount(4);
});

/**
 * Create a table of near vectors, run the test body, and always drop it afterwards.
 */
function withFacetVectors(string $id, array $ids, Closure $body): void
{
    $schema = Schema::connection('manticore');
    $schema->dropIfExists('facet_vectors');
    $schema->create('facet_vectors', function (Blueprint $table) use ($id) {
        if ($id === 'uuid') {
            $table->uuid('id');
        }
        $table->string('category');
        $table->floatVector('v', 2);
    });

    try {
        DB::connection('manticore')->table('facet_vectors')->insert([
            ['id' => $ids[0], 'category' => 'a', 'v' => [0, 0]],
            ['id' => $ids[1], 'category' => 'b', 'v' => [0, 1]],
            ['id' => $ids[2], 'category' => 'b', 'v' => [5, 5]],
        ]);

        $body(fn () => DB::connection('manticore')->table('facet_vectors'));
    } finally {
        $schema->dropIfExists('facet_vectors');
    }
}

it('reads facets with knn() by document id', function (string $type, array $ids, mixed $source) {
    withFacetVectors($type, $ids, function (Closure $table) use ($ids, $source) {
        $result = $table()->knn('v', $source, k: 5)->facet('category')->getWithFacets();

        expect($result['rows']->pluck('id')->all())->toBe([$ids[1], $ids[2]])
            ->and($result['facets']['category']->pluck('count(*)', 'category')->all())->toEqual(['b' => 2]);
    });
})->with([
    'a numeric id' => ['bigint', [1, 2, 3], 1],
    'a numeric string' => ['bigint', [1, 2, 3], '1'],
    'a uuid' => ['uuid', ['550e8400-e29b-41d4-a716-446655440000', '660e8400-e29b-41d4-a716-446655440001', '770e8400-e29b-41d4-a716-446655440002'], '550e8400-e29b-41d4-a716-446655440000'],
]);

it('returns no rows and empty facets for a knn() by a document that does not exist', function () {
    withFacetVectors('bigint', [1, 2, 3], function (Closure $table) {
        $result = $table()->knn('v', 99)->facet('category', 'kind')->getWithFacets();

        expect($result['rows']->all())->toBe([])
            ->and(array_keys($result['facets']))->toBe(['kind'])
            ->and($result['facets']['kind']->all())->toBe([]);
    });
});

it('eager loads the relations of the rows it returns from a model', function (Closure $query) {
    $rows = $query()->facet('category')->getWithFacets()['rows'];

    expect($rows)->toHaveCount(4)
        ->and($rows->every(fn (FacetDocument $row) => $row->relationLoaded('twin')))->toBeTrue()
        ->and($query()->limit(1)->getWithFacets()['rows']->sole()->relationLoaded('twin'))->toBeTrue()
        ->and($query()->where('year', 1999)->getWithFacets()['rows'])->toHaveCount(0);
})->with([
    'with()' => [fn () => FacetDocument::with('twin')],
    'with() in a global scope' => [fn () => EagerFacetDocument::query()],
]);
