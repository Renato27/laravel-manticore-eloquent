<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Values that are easy to mangle on the way to the server and back.
*/

function hardTable(): Builder
{
    return DB::connection('manticore')->table('hard_docs');
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    $schema = Schema::connection('manticore');
    $schema->dropIfExists('hard_docs');
    $schema->create('hard_docs', function (Blueprint $table) {
        $table->text('body');
        $table->string('slug');
        $table->integer('n');
        $table->json('meta');
    });
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('hard_docs');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('returns a value as it was written, and finds it by a filter', function (string $value) {
    $meta = json_encode(['k' => $value], JSON_UNESCAPED_UNICODE);
    $row = ['body' => $value, 'slug' => $value, 'n' => 4294967295, 'meta' => $meta];

    hardTable()->insert(['id' => 1] + $row);
    hardTable()->replace(['id' => 2] + $row);
    hardTable()->insert(['id' => 3, 'body' => 'x', 'slug' => 'x', 'n' => 0, 'meta' => '{"k":"x"}']);
    hardTable()->replaceWhereId(3, $row);
    hardTable()->insert(['id' => 4, 'body' => $value, 'slug' => 'y', 'n' => 0, 'meta' => '{"k":"y"}']);
    hardTable()->where('id', 4)->update(['slug' => $value, 'n' => 4294967295, 'meta' => $meta]);

    foreach (hardTable()->orderBy('id')->get() as $found) {
        expect([$found->body, $found->slug, $found->n])->toBe([$value, $value, 4294967295])
            ->and(json_decode($found->meta, true))->toBe(['k' => $value]);
    }

    $ids = fn (Builder $query) => $query->orderBy('id')->pluck('id')->all();

    expect($ids(hardTable()->where('slug', $value)))->toBe([1, 2, 3, 4])
        ->and($ids(hardTable()->whereIn('slug', [$value])->where('n', 4294967295)))->toBe([1, 2, 3, 4])
        ->and($ids(hardTable()->where('meta->k', $value)))->toBe([1, 2, 3, 4]);
})->with([
    'quotes' => ["it's \"quoted\" `here`"],
    'backslashes' => ['a \\ b \\\\ c \\n'],
    'a backslash before a quote' => ["\\' or 1=1 -- \\"],
    'emoji and accents' => ['é ü 😀 नमस्ते'],
    'line breaks and tabs' => ["one\ntwo\r\nthree\tfour"],
    'question marks' => ['? ?? :name'],
    'percent and underscore' => ['100% a_b'],
]);

it('keeps a text of 1 MB and the largest id', function () {
    $body = str_repeat('palavra ', 131072);

    hardTable()->insert(['id' => PHP_INT_MAX, 'body' => $body, 'slug' => 'big', 'n' => 1, 'meta' => '{}']);

    expect(hardTable()->where('id', PHP_INT_MAX)->value('body'))->toBe($body)
        ->and(hardTable()->whereIn('id', [(string) PHP_INT_MAX])->value('id'))->toBe(PHP_INT_MAX);
});

it('runs toRawSql() with quotes and backslashes in it', function (string $value) {
    hardTable()->insert(['id' => 1, 'body' => 'alpha', 'slug' => $value, 'n' => 1, 'meta' => '{}']);

    $sql = hardTable()->match('alpha')->where('slug', $value)->where('n', '>=', '1')->toRawSql();

    expect(array_column(DB::connection('manticore')->select($sql), 'id'))->toBe([1]);
})->with(["O'Brien", 'a\\b', "\\'", 'say "hi"', 'why?']);
