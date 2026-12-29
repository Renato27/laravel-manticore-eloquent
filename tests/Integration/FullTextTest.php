<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreEloquent\Eloquent\ManticoreModel;

class FullTextDocument extends ManticoreModel
{
    protected $table = 'fulltext_docs';

    public function scopeMatching($query, string $term): void
    {
        $query->match($term);
    }

    public function scopeMatchingAfterFirst($query, string $term): void
    {
        $query->match($term)->where('id', '>', 1);
    }

    public function scopeMatchingEitherViews($query, string $term): void
    {
        $query->match($term)->where('views', 1)->orWhere('views', 3);
    }
}

class ScopedFullTextDocument extends ManticoreModel
{
    protected $table = 'fulltext_docs';

    protected static function booted(): void
    {
        static::addGlobalScope('recent', fn ($query) => $query->where('views', '<', 3));
    }
}

function fullTextTable(): Builder
{
    return DB::connection('manticore')->table('fulltext_docs');
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    Schema::connection('manticore')->dropIfExists('fulltext_docs');
    Schema::connection('manticore')->create('fulltext_docs', function (Blueprint $table) {
        $table->text('title');
        $table->text('body');
        $table->integer('views');
    });

    fullTextTable()->insert([
        ['id' => 1, 'title' => 'alpha', 'body' => 'beta', 'views' => 1],
        ['id' => 2, 'title' => 'alpha beta', 'body' => 'gamma', 'views' => 2],
        ['id' => 3, 'title' => 'delta', 'body' => 'alpha', 'views' => 3],
    ]);
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('fulltext_docs');
    } catch (Throwable $e) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('takes any user text in matchText() as plain words', function (string $text) {
    expect(fullTextTable()->matchText($text)->orderBy('id')->pluck('id')->all())->toBe([1, 2]);
})->with([
    'parenthesis' => ['alpha (beta'],
    'closing' => ['alpha) beta'],
    'pipe' => ['alpha | beta'],
    'minus' => ['alpha -beta'],
    'bang' => ['alpha !beta'],
    'at' => ['alpha @beta'],
    'tilde' => ['alpha ~beta'],
    'quote' => ['alpha "beta'],
    'single quote' => ["alpha 'beta"],
    'ampersand' => ['alpha & beta'],
    'slash' => ['alpha / beta'],
    'caret' => ['^alpha beta'],
    'dollar' => ['alpha beta$'],
    'equals' => ['=alpha beta'],
    'less than' => ['alpha << beta'],
    'backslash' => ['alpha \\ beta'],
]);

it('does not let matchText() turn a word into an operator', function () {
    expect(fullTextTable()->match('@title delta')->pluck('id')->all())->toBe([3])
        ->and(fullTextTable()->matchText('@title delta')->count())->toBe(0)
        ->and(fullTextTable()->matchText('gamma | delta')->count())->toBe(0)
        ->and(fullTextTable()->matchText('alpha -beta')->orderBy('id')->pluck('id')->all())->toBe([1, 2]);
});

it('scopes matchText() to a field', function () {
    expect(fullTextTable()->matchText('alpha', 'body')->pluck('id')->all())->toBe([3]);
});

it('keeps the search syntax in match()', function () {
    expect(fullTextTable()->match('alpha -beta')->pluck('id')->all())->toBe([3])
        ->and(fullTextTable()->match('gamma | delta')->orderBy('id')->pluck('id')->all())->toBe([2, 3]);
});

it('combines several match() calls, since Manticore takes one MATCH', function () {
    expect(fullTextTable()->match('alpha')->match('gamma')->pluck('id')->all())->toBe([2])
        ->and(fullTextTable()->where('views', '>', 0)->match('alpha')->where('views', '<', 3)->match('beta', 'title')->pluck('id')->all())->toBe([2])
        ->and(fullTextTable()->match('alpha')->matchText('(gamma')->match('gamma')->pluck('id')->all())->toBe([2]);
});

it('keeps other filters when match() comes after them', function () {
    expect(fullTextTable()->where('views', 2)->match('alpha')->pluck('id')->all())->toBe([2])
        ->and(fullTextTable()->whereIn('views', [1, 3])->match('alpha')->orderBy('id')->pluck('id')->all())->toBe([1, 3]);
});

it('fails loudly on an or next to match(), which the server does not have', function () {
    fullTextTable()->where('views', 1)->match('alpha', null, 'or')->get();
})->throws(QueryException::class);

it('runs whereFullText() on one or several fields', function () {
    expect(fullTextTable()->whereFullText('body', 'alpha')->pluck('id')->all())->toBe([3])
        ->and(fullTextTable()->whereFullText(['title', 'body'], 'gamma')->pluck('id')->all())->toBe([2])
        ->and(fullTextTable()->whereFullText('title', 'alpha (beta')->pluck('id')->all())->toBe([2]);
});

// The keyword operators, which the server reads only in capitals.
// https://manual.manticoresearch.com/Searching/Full_text_matching/Operators
it('takes a keyword operator in matchText() as a plain word', function (string $text) {
    fullTextTable()->insert(['id' => 4, 'title' => 'alpha beta maybe sentence paragraph zone zonespan near notnear 3 regex a']);

    expect(fullTextTable()->matchText($text)->pluck('id')->all())->toBe([4])
        ->and(fullTextTable()->matchText($text, 'title')->pluck('id')->all())->toBe([4]);
})->with([
    'alpha MAYBE', 'MAYBE', 'alpha_MAYBE', 'alpha,MAYBE', '-MAYBE', 'alpha SENTENCE beta', 'alpha PARAGRAPH beta',
    'PARAGRAPH alpha', 'ZONE:alpha', 'alpha ZONESPAN:beta', 'alpha NEAR/3 beta', 'alpha NOTNEAR/3 beta', 'REGEX(/a/)',
]);

// The server takes an empty text as no search, and one of spaces as matching nothing.
it('searches a blank text in a field as it does without one', function (string $blank, array $ids) {
    $found = fn (Builder $query) => $query->orderBy('id')->pluck('id')->all();

    expect($found(fullTextTable()->matchText($blank)))->toBe($ids)
        ->and($found(fullTextTable()->matchText($blank, 'title')))->toBe($ids)
        ->and($found(fullTextTable()->match($blank, 'title')))->toBe($ids);
})->with(['empty' => ['', [1, 2, 3]], 'spaces' => ['   ', []]]);

it('leaves an empty search out when it combines two', function () {
    $ids = fn (Builder $query) => $query->orderBy('id')->pluck('id')->all();

    expect($ids(fullTextTable()->matchText('')->matchText('', 'title')))->toBe([1, 2, 3])
        ->and($ids(fullTextTable()->matchText('beta')->matchText('', 'title')))->toBe([1, 2])
        ->and($ids(fullTextTable()->matchText('', 'title')->matchText('beta')))->toBe([1, 2]);
});

it('keeps match() apart from the conditions Eloquent groups around a scope', function (Closure $search, array $ids) {
    fullTextTable()->insert([
        ['id' => 4, 'title' => 'delta', 'body' => 'delta', 'views' => 1],
        ['id' => 5, 'title' => 'delta', 'body' => 'delta', 'views' => 3],
    ]);

    expect($search()->orderBy('id')->pluck('id')->all())->toBe($ids);
})->with([
    'a scope after an orWhere' => [fn () => FullTextDocument::where('views', 1)->orWhere('views', 3)->matchingAfterFirst('alpha'), [3]],
    'a scope after two orWhere' => [fn () => FullTextDocument::where('views', 1)->orWhere('views', 2)->orWhere('views', 3)->matching('alpha'), [1, 2, 3]],
    'a global scope' => [fn () => ScopedFullTextDocument::query()->match('alpha')->where('views', 2)->orWhere('views', 1), [1, 2]],
    'a scope with an orWhere of its own' => [fn () => FullTextDocument::where('id', '<', 3)->matchingEitherViews('alpha'), [1]],
    'a second search after a scope' => [fn () => FullTextDocument::where('views', 1)->orWhere('views', 3)->matchingAfterFirst('alpha')->match('delta'), [3]],
    'two searches and a global scope' => [fn () => ScopedFullTextDocument::where('views', 1)->orWhere('views', 2)->match('alpha')->match('beta'), [1, 2]],
]);
