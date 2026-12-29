<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tables, columns and JSON keys named with non-ASCII letters.
 *
 * @see https://manual.manticoresearch.com/Creating_a_table/Data_types#Table-and-field-name-syntax
 */
function goods(string $table = 'товары_it'): Builder
{
    return DB::connection('manticore')->table($table);
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    if (! supportsNonAsciiNames()) {
        $this->markTestSkipped('Non-ASCII names need a newer Manticore.');
    }

    $schema = Schema::connection('manticore');
    $schema->dropIfExists('товары_it');
    $schema->dropIfExists('скидки_it');
    $schema->create('товары_it', function (Blueprint $table) {
        $table->text('имя');
        $table->integer('цена');
        $table->string('नमस्ते');
        $table->json('мета');
        $table->floatVector('вектор', dims: 2);
    });
    $schema->create('скидки_it', function (Blueprint $table) {
        $table->bigInteger('товар');
        $table->string('метка');
    });

    goods()->insert([
        ['id' => 1, 'имя' => 'red bag', 'цена' => 10, 'नमस्ते' => 'a', 'мета' => '{"цвет":"red","ранг":2}', 'вектор' => [0, 0]],
        ['id' => 2, 'имя' => 'blue bag', 'цена' => 30, 'नमस्ते' => 'b', 'мета' => '{"цвет":"blue","ранг":3}', 'вектор' => [0, 1]],
        ['id' => 3, 'имя' => 'green hat', 'цена' => 20, 'नमस्ते' => 'b', 'мета' => '{"цвет":"green","ранг":1}', 'вектор' => [5, 5]],
    ]);
    goods('скидки_it')->insert(['id' => 11, 'товар' => 2, 'метка' => 'sale']);
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('товары_it');
        Schema::connection('manticore')->dropIfExists('скидки_it');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('reads and writes columns named in non-ASCII letters', function () {
    expect(goods()->where('цена', '10')->pluck('नमस्ते')->all())->toBe(['a'])
        ->and(goods()->match('bag', 'имя')->pluck('id')->sort()->values()->all())->toBe([1, 2])
        ->and(goods()->where('мета->цвет', 'blue')->pluck('id')->all())->toBe([2]);

    goods()->where('id', 1)->update(['цена' => '15']);
    goods()->replaceWhereId(3, ['цена' => 25]);

    expect(goods()->where('id', 1)->value('цена'))->toBe(15)
        ->and(goods()->where('id', 3)->value('цена'))->toBe(25);
});

it('runs knn() on a column named in non-ASCII letters, by id and by vector', function () {
    expect(goods()->knn('вектор', 1, k: 5)->pluck('id')->all())->toBe([2, 3])
        ->and(goods()->knn('вектор', [5, 5], k: 5)->pluck('id')->all())->toBe([3, 2, 1]);
});

it('reads facets named in non-ASCII letters', function () {
    $facets = goods()->limit(10)->facet('नमस्ते', 'группа')->facet('мета.цвет')->getWithFacets()['facets'];

    expect(array_keys($facets))->toBe(['группа', 'мета.цвет'])
        ->and($facets['группа']->pluck('count(*)', 'группа')->all())->toEqual(['a' => 1, 'b' => 2])
        ->and($facets['мета.цвет'])->toHaveCount(3);
});

it('joins on qualified columns named in non-ASCII letters', function () {
    $rows = goods()->join('скидки_it', 'товары_it.id', '=', 'скидки_it.товар')
        ->where('скидки_it.метка', 'sale')
        ->pluck('id');

    expect($rows->all())->toBe([2]);
});

it('orders by the ASCII alias of a column named in non-ASCII letters', function () {
    expect(goods()->select('id', 'цена as price')->orderByDesc('price')->pluck('id')->all())->toBe([2, 3, 1])
        ->and(goods()->select('id', 'мета->ранг as rank')->orderByDesc('rank')->pluck('id')->all())->toBe([2, 1, 3]);
});

it('orders a join by the ASCII alias of a column of the joined table', function () {
    goods('скидки_it')->insert([['id' => 12, 'товар' => 1, 'метка' => 'new'], ['id' => 13, 'товар' => 3, 'метка' => 'last']]);

    $ids = goods()->join('скидки_it', 'товары_it.id', '=', 'скидки_it.товар')
        ->select('товары_it.id', 'скидки_it.метка as sort_key')
        ->orderByDesc('sort_key')
        ->pluck('id');

    expect($ids->all())->toBe([2, 1, 3]);
});
