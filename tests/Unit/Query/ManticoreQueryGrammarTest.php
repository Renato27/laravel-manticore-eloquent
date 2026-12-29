<?php

use Carbon\CarbonPeriod;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use ManticoreEloquent\Database\ManticoreConnection;
use ManticoreEloquent\Database\Query\Grammars\ManticoreQueryGrammar;
use ManticoreEloquent\Database\Query\ManticoreQueryBuilder;
use ManticoreEloquent\Database\Query\Processors\ManticoreProcessor;

function mockManticoreConnection()
{
    $connection = Mockery::mock(ManticoreConnection::class);
    $connection->shouldReceive('columnTypes')->andReturn([])->byDefault();
    $connection->shouldReceive('getDatabaseName')->andReturn('')->byDefault();
    $connection->shouldReceive('getConfig')->andReturn(null)->byDefault();

    return $connection;
}

function manticoreQuery(string $table = 'companies'): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');

    return (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from($table);
}

afterEach(fn () => Mockery::close());

it('compiles a basic select like Eloquent', function () {
    $q = manticoreQuery()->where('country', 'BR');

    expect($q->toSql())->toBe(unlimited('select * from `companies` where `country` = ?'));
    expect($q->getBindings())->toBe(['BR']);
});

it('compiles a full-text MATCH as a bound parameter', function () {
    $q = manticoreQuery()->match('fintech')->where('country', 'BR');

    expect($q->toSql())->toContain('MATCH(?)');
    expect($q->getBindings())->toBe(['fintech', 'BR']);
});

it('prefixes the field when match() targets a specific field', function () {
    $q = manticoreQuery()->match('startup', 'title');

    expect($q->getBindings())->toBe(['@title startup']);
});

it('never emits row-level locks', function () {
    expect(manticoreQuery()->where('id', 1)->lock()->toSql())->not->toContain('for update');
});

it('appends a FACET clause', function () {
    expect(manticoreQuery()->match('cloud')->facet('country')->toSql())->toContain('FACET country');
});

it('takes a column, a JSON path and an alias in facet()', function () {
    expect(manticoreQuery()->facet('meta.author')->facet('year', 'published')->toSql())
        ->toEndWith('FACET meta.author FACET year AS published');
});

it('raises max_matches to the groups a facet limit asks for, which it would cut at 1000', function (string $facet, string $option) {
    expect(manticoreQuery('docs')->limit(1)->facet(new Expression($facet))->toSql())
        ->toBe("select * from `docs` limit 1 OPTION {$option} FACET {$facet}");
})->with([
    'a count' => ['id ORDER BY id ASC LIMIT 1500', 'max_matches=1500'],
    'an offset and a count' => ['id limit 1000, 500', 'max_matches=1500'],
]);

it('raises max_matches to the largest facet limit, or the rows if they reach further', function () {
    expect(manticoreQuery('docs')->limit(1)->facet(new Expression('id LIMIT 1200'))->facet(new Expression('g LIMIT 3000'))->toSql())
        ->toContain('OPTION max_matches=3000 FACET')
        ->and(manticoreQuery('docs')->limit(5000)->facet(new Expression('id LIMIT 1200'))->toSql())
        ->toContain('OPTION max_matches=5000 FACET');
});

it('leaves max_matches alone for a facet within 1000 groups', function () {
    expect(manticoreQuery('docs')->limit(1)->facet(new Expression('id LIMIT 1000'))->facet('category')->toSql())
        ->toBe('select * from `docs` limit 1 FACET id LIMIT 1000 FACET category');
});

it('keeps a max_matches set by hand over a facet limit', function () {
    expect(manticoreQuery('docs')->limit(1)->maxMatches(50)->facet(new Expression('id LIMIT 1500'))->toSql())
        ->toBe('select * from `docs` limit 1 OPTION max_matches=50 FACET id LIMIT 1500');
});

it('treats an empty facet alias as none', function () {
    expect(manticoreQuery()->facet('category', '')->toSql())->toEndWith('FACET category');
});

it('passes a raw facet expression through verbatim', function () {
    expect(manticoreQuery()->facet(new Expression('category ORDER BY COUNT(*) DESC LIMIT 50'))->toSql())
        ->toEndWith('FACET category ORDER BY COUNT(*) DESC LIMIT 50');
});

it('refuses a facet field that is not a plain name', function (string $field) {
    expect(fn () => manticoreQuery()->facet($field))->toThrow(InvalidArgumentException::class, 'Invalid facet field');
})->with([
    'category; DROP TABLE companies',
    'category LIMIT 50',
    '1category',
    'meta.',
    '',
]);

it('refuses a facet alias that is not a plain name', function () {
    expect(fn () => manticoreQuery()->facet('category', 'kind; x'))->toThrow(InvalidArgumentException::class, 'Invalid facet alias');
});

it('refuses an alias next to a raw facet, which would land after its LIMIT', function () {
    expect(fn () => manticoreQuery()->facet(new Expression('category LIMIT 5'), 'kind'))
        ->toThrow(InvalidArgumentException::class, 'alias of a raw facet');
});

it('names each facet result by its alias or its field', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('selectResultSets')->andReturn([[], [], [], [], []]);

    $query = (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs')
        ->facet('meta.author')
        ->facet('year', 'published')
        ->facet(new Expression('category ORDER BY COUNT(*) DESC LIMIT 5'))
        ->facet(new Expression('tag AS top ORDER BY COUNT(*) DESC'));

    expect(array_keys($query->getWithFacets()['facets']))->toBe(['meta.author', 'published', 'category', 'top']);
});

it('names a raw facet written in lower case or over several lines', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('selectResultSets')->andReturn([[], [], [], []]);

    $query = (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs')
        ->facet(new Expression('year as published order by year desc'))
        ->facet(new Expression("  category\n    ORDER BY COUNT(*) DESC"))
        ->facet(new Expression("tag\tAS\ttop"));

    expect(array_keys($query->getWithFacets()['facets']))->toBe(['published', 'category', 'top']);
});

it('compiles a knn() predicate with inlined float literals', function () {
    $q = manticoreQuery('docs')->knn('embedding', [0.1, 0.2, 0.3], 5);

    expect($q->toSql())->toContain('where knn(`embedding`, 5, (0.1, 0.2, 0.3))');
    expect($q->getBindings())->toBe([]); // vector is inlined, not bound
});

it('refuses a knn() query vector with a list inside it', function () {
    expect(fn () => manticoreQuery('docs')->knn('embedding', [[1, 2], 3]))
        ->toThrow(InvalidArgumentException::class, 'Column [embedding] takes a list of numbers');
});

it('casts integer vector components to float literals', function () {
    expect(manticoreQuery('docs')->knn('embedding', [1, 2], 5)->toSql())
        ->toContain('knn(`embedding`, 5, (1.0, 2.0))');
});

it('adds the ef argument to knn() when provided', function () {
    $sql = manticoreQuery('docs')->knn('embedding', [0.1, 0.2], 10, 2000)->toSql();

    expect($sql)->toContain('knn(`embedding`, 10, (0.1, 0.2), {ef=2000})');
});

it('renders any knn option the caller passes, without a list of known names', function () {
    $sql = manticoreQuery('docs')->knn('embedding', [0.1], 10, [
        'ef' => 2000, 'rescore' => true, 'oversampling' => 3.0, 'some_future_option' => 'auto',
    ])->toSql();

    expect($sql)->toContain('knn(`embedding`, 10, (0.1), {ef=2000, rescore=1, oversampling=3.0, some_future_option=auto})');
});

it('combines knn() with regular filters, binding only the regular ones', function () {
    $q = manticoreQuery('docs')->knn('embedding', [0.5, 0.6], 3)->where('published', true);

    expect($q->toSql())->toContain('knn(`embedding`, 3, (0.5, 0.6))');
    expect($q->getBindings())->toBe([true]);
});

it('adds a HIGHLIGHT() column without dropping the * select', function () {
    $q = manticoreQuery()->match('cloud')->highlight();

    expect($q->toSql())->toStartWith('select *, HIGHLIGHT() as `highlight`');
    expect($q->getBindings())->toBe(['cloud']);
});

it('scopes HIGHLIGHT() to a field', function () {
    expect(manticoreQuery()->highlight('title')->toSql())->toContain("HIGHLIGHT({}, 'title')");
});

it('renders HIGHLIGHT() options and an aliased column', function () {
    $sql = manticoreQuery()->highlight('body', ['before_match' => '<b>', 'limit' => 10], 'snippet')->toSql();

    expect($sql)->toContain("HIGHLIGHT({before_match='<b>', limit=10}, 'body') as `snippet`");
});

it('renders boolean HIGHLIGHT() options as 0/1', function () {
    $sql = manticoreQuery()->highlight(null, ['html_strip_mode' => true, 'force_all_words' => false])->toSql();

    expect($sql)->toContain('HIGHLIGHT({html_strip_mode=1, force_all_words=0})');
});

it('compiles whereIn natively', function () {
    $q = manticoreQuery()->whereIn('id', [1, 2, 3]);

    expect($q->toSql())->toBe(unlimited('select * from `companies` where `id` in (?, ?, ?)'));
    expect($q->getBindings())->toBe([1, 2, 3]);
});

it('compiles REPLACE INTO for full-document writes', function () {
    $query = manticoreQuery('articles')->from('articles');

    $sql = $query->getGrammar()->compileReplace(
        $query,
        [['id' => 1, 'title' => 'Hello']]
    );

    expect($sql)->toStartWith('replace into `articles`');
    expect($sql)->toContain('(`id`, `title`)');
});

it('renders boolean options as 0/1', function () {
    expect(manticoreQuery()->option('cutoff', true)->toSql())->toContain('OPTION cutoff=1');
    expect(manticoreQuery()->option('cutoff', false)->toSql())->toContain('OPTION cutoff=0');
});

it('renders a list option as a parenthesised tuple', function () {
    $sql = manticoreQuery()->option('field_weights', [10, 3])->toSql();

    expect($sql)->toContain('OPTION field_weights=(10,3)');
});

it('renders an associative option as key=value pairs', function () {
    $sql = manticoreQuery()->option('field_weights', ['title' => 10, 'body' => 3])->toSql();

    expect($sql)->toContain('OPTION field_weights=(title=10,body=3)');
});

it('refuses an option name carrying a SQL fragment inside an option map', function () {
    expect(fn () => manticoreQuery()->option('field_weights', ['a=1), max_matches=(1' => 3])->toSql())
        ->toThrow(InvalidArgumentException::class, 'Invalid Manticore option name');
});

it('combines several options into a single OPTION clause', function () {
    $sql = manticoreQuery()->option('ranker', 'sph04')->maxMatches(2000)->toSql();

    expect($sql)->toContain('OPTION ranker=sph04, max_matches=2000');
});

it('asks for every row when the query has no limit', function () {
    expect(manticoreQuery('docs')->toSql())
        ->toBe('select * from `docs` limit 2147483646 OPTION max_matches=2147483646');
});

it('reaches an offset without a limit', function () {
    expect(manticoreQuery('docs')->offset(5)->toSql())
        ->toBe('select * from `docs` limit 2147483646 offset 5 OPTION max_matches=2147483646');
});

it('leaves an aggregate without the unlimited clause', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->once()
        ->withArgs(fn (string $sql) => str_starts_with($sql, 'select count(*)') && ! str_contains($sql, 'limit'))
        ->andReturn([(object) ['aggregate' => 3]]);

    $query = new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor);

    expect($query->from('docs')->count())->toBe(3);
});

it('lets an explicit max_matches win over the unlimited clause', function () {
    expect(manticoreQuery('docs')->maxMatches(50)->toSql())
        ->toBe('select * from `docs` limit 2147483646 OPTION max_matches=50');
});

function queryWithDefaultLimit(mixed $limit): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getConfig')->andReturn($limit);

    return (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');
}

it('caps a query without a limit at the default_limit of the connection', function () {
    expect(queryWithDefaultLimit(50)->toSql())->toBe('select * from `docs` limit 50')
        ->and(queryWithDefaultLimit('2000')->toSql())->toBe('select * from `docs` limit 2000 OPTION max_matches=2000')
        ->and(queryWithDefaultLimit(50)->limit(5)->toSql())->toBe('select * from `docs` limit 5');
});

it('asks for every row when default_limit is empty', function () {
    expect(queryWithDefaultLimit('')->toSql())->toBe(unlimited('select * from `docs`'));
});

it('refuses a default_limit that is not a positive integer', function (mixed $limit) {
    expect(fn () => queryWithDefaultLimit($limit)->toSql())->toThrow(InvalidArgumentException::class, 'default_limit');
})->with([0, -5, 'many', '10.5', '1e3', ' 50', true, 2.5]);

it('cuts a default_limit past the largest the server takes', function () {
    expect(queryWithDefaultLimit(3000000000)->toSql())->toBe(unlimited('select * from `docs`'));
});

it('takes a default_limit written as digits, as an env value comes', function () {
    expect(queryWithDefaultLimit('75')->toSql())->toBe('select * from `docs` limit 75');
});

function paginationQuery(int $count): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->andReturn([(object) ['aggregate' => $count]]);

    return (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');
}

it('caps the total of paginate() at a max_matches set by hand', function () {
    expect(paginationQuery(5000)->maxMatches(100)->getCountForPagination())->toBe(100)
        ->and(paginationQuery(40)->maxMatches(100)->getCountForPagination())->toBe(40)
        ->and(paginationQuery(5000)->option('max_matches', '300')->getCountForPagination())->toBe(300)
        ->and(paginationQuery(5000)->getCountForPagination())->toBe(5000);
});

it('treats an empty replace() as a no-op', function () {
    expect(manticoreQuery()->replace([]))->toBeTrue();
});

it('compiles a knn() predicate against a document id', function () {
    $q = manticoreQuery('docs')->knn('embedding', 123, 5);

    expect($q->toSql())->toContain('where knn(embedding, 5, 123) and `id` != ?');
    expect($q->getBindings())->toBe([123]);
});

it('adds the ef argument to a document-id knn()', function () {
    expect(manticoreQuery('docs')->knn('embedding', 123, 5, 2000)->toSql())
        ->toContain('knn(embedding, 5, 123, {ef=2000})');
});

it('rejects a non-identifier column in the document-id form', function () {
    manticoreQuery('docs')->knn('embedding); drop table docs; --', 1)->toSql();
})->throws(InvalidArgumentException::class);

it('rejects a knn option value carrying a SQL fragment', function ($value) {
    manticoreQuery('docs')->knn('embedding', 1, 10, ['ef' => $value])->toSql();
})->throws(InvalidArgumentException::class)->with([
    '2000}) OR 1=1 -- ',
    "1', drop table docs, '",
    "}) union select * from docs where match('')",
    [['2000', 'OR 1=1']],
]);

it('rejects a knn option name carrying a SQL fragment', function () {
    manticoreQuery('docs')->knn('embedding', 1, 10, ['ef=1, rescore' => 1])->toSql();
})->throws(InvalidArgumentException::class);

it('lets DB::raw() through as the deliberate escape hatch', function () {
    expect(manticoreQuery('docs')->knn('embedding', 1, 10, ['ef' => new Expression('2000')])->toSql())
        ->toContain('knn(embedding, 10, 1, {ef=2000})');
});

it('treats a null knn option as unset rather than zero', function () {
    $sql = manticoreQuery('docs')->knn('embedding', [0.1], 10, ['ef' => null, 'rescore' => true])->toSql();

    expect($sql)->toContain('knn(`embedding`, 10, (0.1), {rescore=1})');
});

it('keeps a knn option set to false', function () {
    expect(manticoreQuery('docs')->knn('embedding', [0.1], 10, ['rescore' => false])->toSql())
        ->toContain('knn(`embedding`, 10, (0.1), {rescore=0})');
});

it('passes a self-contained quoted literal through, the way manticore wants idf and comment', function ($value) {
    expect(manticoreQuery('docs')->option('idf', $value)->toSql())->toContain("OPTION idf={$value}");
})->with(["'plain,tfidf_unnormalized'", "'lib.so,name,opt=1'", "''"]);

it('rejects a quoted option value that closes its own literal', function ($value) {
    manticoreQuery('docs')->option('comment', $value)->toSql();
})->throws(InvalidArgumentException::class)->with([
    "'a', max_matches=1, comment='b'",
    "a' OR 1=1 -- ",
    "'a\\'",
]);

it('binds the values and then the id for a partial REPLACE', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')
        ->once()
        ->with(
            'replace into `t1_docs` set `title` = ?, `embedding` = (0.1, 0.2), `price` = ? where `id` = ?',
            ['Hello', 10, 42]
        )
        ->andReturn(true);

    $query = (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('t1_docs');

    expect($query->replaceWhereId(42, [
        'title' => 'Hello',
        'embedding' => new Expression('(0.1, 0.2)'),
        'price' => 10,
    ]))->toBeTrue();
});

it('treats an empty replaceWhereId() as a no-op', function () {
    expect(manticoreQuery()->replaceWhereId(1, []))->toBeTrue();
});

it('rejects a non-positive id in replaceWhereId()', function (int $id) {
    manticoreQuery()->replaceWhereId($id, ['title' => 'x']);
})->with([0, -5])->throws(InvalidArgumentException::class);

/**
 * A builder whose connection expects exactly one partial REPLACE with the given id binding.
 */
function expectPartialReplaceWithId(int|string $id): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')
        ->once()
        ->with('replace into `articles` set `tag` = ? where `id` = ?', ['beta', $id])
        ->andReturn(true);

    return (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('articles');
}

it('binds a uuid document id in replaceWhereId()', function () {
    expect(
        expectPartialReplaceWithId('550e8400-e29b-41d4-a716-446655440000')
            ->replaceWhereId('550e8400-e29b-41d4-a716-446655440000', ['tag' => 'beta'])
    )->toBeTrue();
});

it('accepts a uuid in any case in replaceWhereId()', function () {
    expect(
        expectPartialReplaceWithId('550E8400-E29B-41D4-A716-446655440000')
            ->replaceWhereId('550E8400-E29B-41D4-A716-446655440000', ['tag' => 'beta'])
    )->toBeTrue();
});

it('binds a numeric string id as an integer, which is the only form Buddy accepts', function () {
    expect(expectPartialReplaceWithId(42)->replaceWhereId('42', ['tag' => 'beta']))->toBeTrue();
});

/**
 * Ids Manticore refuses, per its own validation: versions outside 1-8, variants outside
 * 8/9/a/b and the nil UUID are all rejected by the server.
 */
dataset('invalid document ids', [
    'not a uuid' => 'not-a-uuid',
    'empty' => '',
    'zero as a string' => '0',
    'negative string' => '-5',
    'beyond PHP_INT_MAX' => '99999999999999999999',
    'version 0' => '550e8400-e29b-01d4-a716-446655440000',
    'version 9' => '550e8400-e29b-91d4-a716-446655440000',
    'variant c' => '550e8400-e29b-41d4-c716-446655440000',
    'nil uuid' => '00000000-0000-0000-0000-000000000000',
    'no dashes' => '550e8400e29b41d4a716446655440000',
    'trailing newline' => "550e8400-e29b-41d4-a716-446655440000\n",
    'sql fragment' => "550e8400-e29b-41d4-a716-446655440000'); drop table docs; --",
]);

it('rejects an invalid string id in replaceWhereId()', function (string $id) {
    manticoreQuery()->replaceWhereId($id, ['title' => 'x']);
})->with('invalid document ids')->throws(InvalidArgumentException::class);

it('validates the id even when replaceWhereId() has nothing to write', function () {
    manticoreQuery()->replaceWhereId('not-a-uuid', []);
})->throws(InvalidArgumentException::class);

it('compiles a uuid document id into knn() without quotes', function () {
    $q = manticoreQuery('docs')->knn('embedding', '550e8400-e29b-41d4-a716-446655440000', k: 10);

    expect($q->toSql())->toContain('where knn(embedding, 10, 550e8400-e29b-41d4-a716-446655440000)');
    expect($q->getBindings())->toBe([]);
});

it('never quotes a uuid in knn(), since Manticore reads a quoted string as text to embed', function () {
    expect(manticoreQuery('docs')->knn('embedding', '550e8400-e29b-41d4-a716-446655440000')->toSql())
        ->not->toContain("'");
});

it('keeps the option block after a uuid document id in knn()', function () {
    expect(manticoreQuery('docs')->knn('embedding', '550e8400-e29b-41d4-a716-446655440000', 5, 2000)->toSql())
        ->toContain('knn(embedding, 5, 550e8400-e29b-41d4-a716-446655440000, {ef=2000})');
});

it('still compiles an integer document id in knn()', function () {
    expect(manticoreQuery('docs')->knn('embedding', 42, k: 10)->toSql())
        ->toContain('knn(embedding, 10, 42)');
});

it('compiles a numeric string document id in knn() as an integer', function () {
    expect(manticoreQuery('docs')->knn('embedding', '42', k: 10)->toSql())
        ->toContain('knn(embedding, 10, 42)');
});

it('rejects an invalid string document id in knn()', function (string $id) {
    manticoreQuery('docs')->knn('embedding', $id)->toSql();
})->with('invalid document ids')->throws(InvalidArgumentException::class);

it('rejects a non-identifier column when knn() gets a uuid', function () {
    manticoreQuery('docs')->knn('embedding); drop table docs; --', '550e8400-e29b-41d4-a716-446655440000')->toSql();
})->throws(InvalidArgumentException::class);

/**
 * A builder whose connection rejects the native partial REPLACE with the given message.
 */
function queryRejectingPartialReplace(string $message): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getName')->andReturn('manticore');
    $connection->shouldReceive('insert')
        ->once()
        ->andThrow(new QueryException('manticore', 'replace into', [], new Exception($message)));

    return (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('articles');
}

it('does not emulate a partial replace by numeric id when the server failed for another reason', function () {
    queryRejectingPartialReplace('table articles: no such attribute')->replaceWhereId(42, ['tag' => 'beta']);
})->throws(QueryException::class, 'no such attribute');

it('emulates a partial replace the server cannot parse, whatever the id', function (string $error) {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getName')->andReturn('manticore');
    $connection->shouldReceive('select')->with('DESC `articles`')->andReturn([]);
    $connection->shouldReceive('select')->with('SHOW CREATE TABLE `articles`')->andReturn([]);
    $connection->shouldReceive('select')->withArgs(fn (string $sql) => str_starts_with($sql, 'select *'))
        ->andReturn([(object) ['id' => 42, 'title' => 'kept', 'tag' => 'old']]);
    $connection->shouldReceive('insert')->once()->with(Mockery::pattern('/^replace into `articles` set/'), Mockery::any())
        ->andThrow(new QueryException('manticore', 'replace into', [], new Exception($error)));
    $connection->shouldReceive('insert')->once()
        ->with('replace into `articles` (`id`, `title`, `tag`) values (?, ?, ?)', [42, 'kept', 'beta'])
        ->andReturn(true);

    expect(queryOn($connection, 'articles')->replaceWhereId(42, ['tag' => 'beta']))->toBeTrue();
})->with([
    'a backslash in a value' => ["P01: syntax error, unexpected SET, expecting VALUES near 'set'"],
    'a table that needs backticks' => ["P01: syntax error, unexpected BAD_NUMERIC near '1abc'"],
]);

it('does not emulate a partial replace by uuid when the server failed for another reason', function () {
    queryRejectingPartialReplace('table articles: no such attribute')
        ->replaceWhereId('550e8400-e29b-41d4-a716-446655440000', ['tag' => 'beta']);
})->throws(QueryException::class, 'no such attribute');

it('leaves an auto-embeddings column out of the emulated partial replace, so it is regenerated', function () {
    $uuid = '550e8400-e29b-41d4-a716-446655440000';

    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getName')->andReturn('manticore');
    $connection->shouldReceive('columnTypes')->with('articles')
        ->andReturn(['id' => 'uuid', 'title' => 'text', 'tag' => 'string', 'vec' => 'float_vector', 'other' => 'float_vector']);
    $connection->shouldReceive('insert')->with('replace into `articles` set `title` = ? where `id` = ?', ['new text', $uuid])->never();
    $connection->shouldReceive('select')->with('DESC `articles`')->andReturn([
        (object) ['Field' => 'id', 'Type' => 'uuid', 'Properties' => ''],
        (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
        (object) ['Field' => 'tag', 'Type' => 'string', 'Properties' => ''],
        (object) ['Field' => 'vec', 'Type' => 'float_vector', 'Properties' => 'knn'],
        (object) ['Field' => 'other', 'Type' => 'float_vector', 'Properties' => 'knn'],
    ]);
    $connection->shouldReceive('select')->with('SHOW CREATE TABLE `articles`')->andReturn([
        (object) ['Table' => 'articles', 'Create Table' => "CREATE TABLE articles (\nid uuid,\ntitle text,\ntag string attribute,\nvec float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='title' api_timeout='10',\nother float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='L2'\n)"],
    ]);
    $connection->shouldReceive('select')
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === 'select * from `articles` where `id` = ? limit 1' && $bindings === [$uuid])
        ->andReturn([(object) ['title' => 'old text', 'id' => $uuid, 'tag' => 'kept', 'vec' => '0.5,0.6', 'other' => '0.1,0.2']]);
    $connection->shouldReceive('insert')
        ->once()
        ->with('replace into `articles` (`title`, `id`, `tag`, `other`) values (?, ?, ?, (0.1, 0.2))', ['new text', $uuid, 'kept'])
        ->andReturn(true);

    $query = (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('articles');

    expect($query->replaceWhereId($uuid, ['title' => 'new text']))->toBeTrue();
});

it('renders a float highlight option as a bare number', function () {
    expect(manticoreQuery('docs')->highlight('title', ['limit_words' => 1.5])->toSql())
        ->toContain("HIGHLIGHT({limit_words=1.5}, 'title')");
});

it('checks existence by selecting one row, since Manticore has no select exists()', function (array $rows, bool $expected) {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')
        ->once()
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === 'select * from `docs` where `tag` = ? limit 1' && $bindings === ['a'])
        ->andReturn($rows);

    $query = (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('docs')->where('tag', 'a');

    expect($query->exists())->toBe($expected);
    expect($query->toSql())->toBe(unlimited('select * from `docs` where `tag` = ?'));
})->with([
    'a row' => [[(object) ['id' => 1]], true],
    'no rows' => [[], false],
]);

it('starts keyset paging without a null filter, which Manticore rejects on an id', function () {
    expect(manticoreQuery('docs')->forPageAfterId(2, null)->toSql())
        ->toBe('select * from `docs` order by `id` asc limit 2');

    expect(manticoreQuery('docs')->forPageBeforeId(2, null)->toSql())
        ->toBe('select * from `docs` order by `id` desc limit 2');
});

it('continues keyset paging from the last id', function () {
    $after = manticoreQuery('docs')->orderBy('id', 'desc')->forPageAfterId(2, 7);
    expect($after->toSql())->toBe('select * from `docs` where `id` > ? order by `id` asc limit 2');
    expect($after->getBindings())->toBe([7]);

    $before = manticoreQuery('docs')->orderBy('id')->forPageBeforeId(2, 7);
    expect($before->toSql())->toBe('select * from `docs` where `id` < ? order by `id` desc limit 2');
    expect($before->getBindings())->toBe([7]);
});

it('searches with the vector of the document in knn() by a numeric id', function (int|string $id) {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')
        ->once()
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === 'select `embedding` from `docs` where `id` = ? limit 1' && $bindings === [42])
        ->andReturn([(object) ['embedding' => '0.5,0.25']]);
    $connection->shouldReceive('select')
        ->once()
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === unlimited('select * from `docs` where knn(`embedding`, 10, (0.5, 0.25)) and `id` != ?') && $bindings === [42])
        ->andReturn([(object) ['id' => 7]]);

    expect(queryOn($connection, 'docs')->knn('embedding', $id, k: 10)->get()->pluck('id')->all())->toBe([7]);
})->with([42, '42']);

it('leaves the table out of updated columns, since Manticore rejects qualified columns', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('update')
        ->once()
        ->with('update `docs` set `views` = ?, `updated_at` = ? where `id` = ?', [2, 1700000000, 1])
        ->andReturn(1);

    (new ManticoreQueryBuilder(
        $connection,
        new ManticoreQueryGrammar($connection),
        new ManticoreProcessor
    ))->from('docs')->where('id', 1)->update(['views' => 2, 'docs.updated_at' => 1700000000]);
});

it('keeps a json path intact when compiling updated columns', function () {
    $query = manticoreQuery('docs');

    expect($query->getGrammar()->compileUpdate($query, ['meta->a' => 1]))
        ->toContain('set meta.a = ?');
});

it('refuses a JSON path with a dot in update(), instead of writing another column', function () {
    expect(fn () => listQuery()->where('id', 1)->update(['meta->a.n' => 7]))
        ->toThrow(InvalidArgumentException::class, 'Invalid JSON path [meta->a.n].');
});

it('leaves its own table out of filters, since Manticore rejects qualified columns', function () {
    $q = manticoreQuery('docs')
        ->where('docs.tag', 'a')
        ->whereIn('docs.views', [1, 2])
        ->whereIntegerInRaw('docs.id', [3]);

    expect($q->toSql())->toBe(unlimited('select * from `docs` where `tag` = ? and `views` in (?, ?) and `id` in (3)'));
    expect($q->getBindings())->toBe(['a', 1, 2]);
});

it('leaves the table out inside nested filters', function () {
    $q = manticoreQuery('docs')->where(fn ($query) => $query->where('docs.tag', 'a')->orWhere('docs.tag', 'b'));

    expect($q->toSql())->toBe(unlimited('select * from `docs` where (`tag` = ? or `tag` = ?)'));
});

it('recognises an aliased table', function () {
    expect(manticoreQuery('docs as d')->where('d.tag', 'a')->toSql())
        ->toBe(unlimited('select * from `docs` as `d` where `tag` = ?'));
});

it('writes a qualified name without backticks, which Manticore rejects', function () {
    expect(manticoreQuery('docs')->where('other.tag', 'a')->toSql())
        ->toBe(unlimited('select * from `docs` where other.tag = ?'));
});

it('refuses a qualified name that could not go out unquoted', function (string $column) {
    expect(fn () => manticoreQuery('docs')->where($column, 'a')->toSql())->toThrow(InvalidArgumentException::class, 'Invalid column');
})->with(['a.b c', 'a.`b`', 'a.b) or (1']);

it('compiles a join the way Manticore reads it', function () {
    expect(manticoreQuery('docs')->join('b', 'docs.id', '=', 'b.doc_id')->where('docs.tag', 'a')->where('b.n', 1)->toSql())
        ->toBe(unlimited('select * from `docs` inner join `b` on docs.id = b.doc_id where docs.tag = ? and b.n = ?'));
});

it('selects a table of its own as a star and its columns bare', function () {
    expect(manticoreQuery('docs')->select('docs.*', 'docs.a', 'docs.b as c', 'other.d as e', 'other.f')->join('other', 'docs.id', '=', 'other.x')->toSql())
        ->toStartWith('select *, `a`, `b` as `c`, other.d as `e`, other.f from `docs`');
});

it('drops an alias that repeats the column, which makes the server return no rows', function () {
    expect(manticoreQuery('docs')->select('docs.a as a', 'other.b as b')->join('other', 'docs.id', '=', 'other.x')->toSql())
        ->toStartWith('select `a`, other.b from `docs`');
});

it('takes its own table out of a select, an order and a group without a join', function () {
    expect(manticoreQuery('docs')->select('docs.*')->orderBy('docs.id')->groupBy('docs.a')->toSql())
        ->toBe(unlimited('select * from `docs` group by `a` order by `id` asc'));
});

it('takes its own table out of an aggregate', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->once()
        // Only Laravel 13 quotes the alias.
        ->withArgs(fn (string $sql) => str_replace('`aggregate`', 'aggregate', $sql) === 'select sum(`views`) as aggregate from `docs`')
        ->andReturn([(object) ['aggregate' => 2]]);

    expect(queryOn($connection)->sum('docs.views'))->toBe(2);
});

it('keeps the other table of an aggregate in a join', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->once()
        ->withArgs(fn (string $sql) => str_starts_with($sql, 'select max(other.n) as '))
        ->andReturn([(object) ['aggregate' => 2]]);

    expect(queryOn($connection)->join('other', 'docs.id', '=', 'other.x')->max('other.n'))->toBe(2);
});

it('writes a sub-select the way Manticore reads it, with no alias and no option outside', function () {
    $inner = manticoreQuery('docs')->select('id', 'a')->orderBy('a')->limit(5);

    expect(manticoreQuery('docs')->fromSub($inner, 't')->orderBy('id')->toSql())
        ->toBe('select * from (select `id`, `a` from `docs` order by `a` asc limit 5) order by `id` asc limit 2147483646')
        ->and(manticoreQuery('docs')->fromSub($inner, 't')->orderBy('id')->limit(2000)->toSql())
        ->toBe('select * from (select `id`, `a` from `docs` order by `a` asc limit 5) order by `id` asc limit 2000');
});

it('keeps a whereNotNull() written without a qualifier', function () {
    expect(manticoreQuery('docs')->whereNotNull('meta')->toSql())
        ->toBe(unlimited('select * from `docs` where `meta` is not null'));
});

it('keeps a qualified whereNull()', function () {
    expect(manticoreQuery('docs')->whereNull('docs.meta')->toSql())
        ->toBe(unlimited('select * from `docs` where `meta` is null'));
});

it('leaves the table out of update and delete filters', function () {
    $query = manticoreQuery('docs')->where('docs.id', 1);

    expect($query->getGrammar()->compileUpdate($query, ['views' => 2]))
        ->toBe('update `docs` set `views` = ? where `id` = ?');
    expect($query->getGrammar()->compileDelete($query))
        ->toBe('delete from `docs` where `id` = ?');
});

it('leaves raw filters and raw tables alone', function () {
    expect(manticoreQuery('docs')->whereRaw('docs.a = 1')->toSql())
        ->toBe(unlimited('select * from `docs` where docs.a = 1'));

    expect(manticoreQuery('docs')->where(new Expression('docs.a'), 1)->toSql())
        ->toBe(unlimited('select * from `docs` where docs.a = ?'));

    expect(manticoreQuery('docs')->fromRaw('docs')->where('docs.a', 1)->toSql())
        ->toBe(unlimited('select * from docs where docs.a = ?'));
});

it('does not change the query while compiling it', function () {
    $query = manticoreQuery('docs')->select('docs.tag')->distinct()->groupBy('docs.views')->where('docs.tag', 'a')->whereNotNull('docs.tag');

    $query->toSql();

    expect($query->wheres)->toHaveCount(2);
    expect($query->wheres[0]['column'])->toBe('docs.tag');
    expect($query->limit)->toBeNull()
        ->and($query->columns)->toBe(['docs.tag'])
        ->and($query->groups)->toBe(['docs.views'])
        ->and($query->distinct)->toBeTrue();
});

function typedQuery(): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->with('docs')->andReturn([
        'id' => 'bigint', 'views' => 'uint', 'score' => 'float', 'slug' => 'string',
        'seen_at' => 'timestamp', 'on' => 'bool', 'ref' => 'uuid', 'meta' => 'json',
    ]);

    return (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');
}

it('puts a filter value in its column type', function (string $column, mixed $value, mixed $binding) {
    expect(typedQuery()->where($column, $value)->getBindings())->toBe([$binding]);
})->with([
    'a number in a uint column' => ['views', '10', 10],
    'a qualified bigint column' => ['docs.id', '10', 10],
    'a number in a bool column' => ['on', '1', 1],
    'a number in a timestamp' => ['seen_at', '1000', 1000],
    'the epoch in a timestamp' => ['seen_at', '1970-01-01 00:00:00 UTC', 0],
    'true in a string column' => ['slug', true, '1'],
    'false in a string column' => ['slug', false, '0'],
    'a bool in a uint column' => ['views', true, true],
    'a number in a string column' => ['slug', 10, '10'],
    'a uuid is never converted' => ['ref', '123', '123'],
    'a json path is not a column' => ['meta->views', '10', '10'],
    'a word stays for the server' => ['views', 'abc', 'abc'],
    'a decimal in an int column' => ['views', '1.5', '1.5'],
    'an oversized number' => ['id', '99999999999999999999', '99999999999999999999'],
    'a word in a timestamp column' => ['seen_at', 'not a date', 'not a date'],
]);

it('filters a string column by a float as a string', function () {
    expect(typedQuery()->where('slug', 1.5)->getBindings())->toBe(['1.5']);
});

it('binds a float written to a string column, instead of inlining it', function () {
    expect(listQuery()->where('id', 1)->update(['name' => 1.5]))->toBe('update `docs` set `name` = ? where `id` = ?');
});

it('writes <=> as =, which is the operator the server has', function () {
    expect(typedQuery()->where('views', '<=>', 10)->toSql())->toBe(unlimited('select * from `docs` where `views` = ?'));
});

it('keeps the OR of orWhereBetween()', function () {
    expect(typedQuery()->where('views', 1)->orWhereBetween('id', [1, 2])->toSql())
        ->toBe(unlimited('select * from `docs` where `views` = ? or `id` between ? and ?'));
});

it('keeps the OR of orWhereFullText()', function () {
    expect(manticoreQuery('docs')->where('a', 1)->orWhereFullText('title', 'x')->toSql())
        ->toBe(unlimited('select * from `docs` where `a` = ? or MATCH(?)'));
});

it('reads a date string as a Unix integer in a timestamp column', function () {
    expect(typedQuery()->where('seen_at', '2026-01-02 00:00:00')->getBindings())->toBe([strtotime('2026-01-02 00:00:00')]);
});

it('inlines a float, since PDO would quote it', function () {
    $q = typedQuery()->where('score', '>', 2.5)->where('views', '>', 1.5)->where('score', '<', '7.5');

    expect($q->toSql())->toBe(unlimited('select * from `docs` where `score` > 2.5 and `views` > 1.5 and `score` < 7.5'))
        ->and($q->getBindings())->toBe([]);
});

it('never inlines anything but a number', function () {
    $q = typedQuery()->where('score', '1 or 1=1');

    expect($q->toSql())->toContain('`score` = ?')
        ->and($q->getBindings())->toBe(['1 or 1=1']);
});

it('puts the values of whereIn and whereBetween in their column type', function () {
    expect(typedQuery()->whereIn('views', ['1', '2'])->getBindings())->toBe([1, 2])
        ->and(typedQuery()->whereNotIn('slug', [1])->getBindings())->toBe(['1'])
        ->and(typedQuery()->whereBetween('views', ['1', '2'])->getBindings())->toBe([1, 2]);
});

it('takes only the ends of a DatePeriod in whereBetween', function () {
    $period = new DatePeriod(new DateTimeImmutable('2026-01-01'), new DateInterval('P1D'), new DateTimeImmutable('2026-01-04'));

    $bindings = typedQuery()->whereBetween('seen_at', $period)->getBindings();

    expect(array_map(fn (DateTimeInterface $date) => $date->format('Y-m-d'), $bindings))->toBe(['2026-01-01', '2026-01-04']);
})->skip(! method_exists(Builder::class, 'resolveDatePeriodBounds'), 'This Laravel takes no DatePeriod in whereBetween().');

it('leaves a filter on a raw table without looking up any type', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldNotReceive('columnTypes');

    $query = new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor);

    expect($query->fromRaw('docs')->where('views', '10')->getBindings())->toBe(['10']);
});

it('filters null by the empty value of the column', function (string $column, string $where) {
    expect(typedQuery()->whereNull($column)->toSql())->toBe(unlimited("select * from `docs` where {$where}"));
})->with([
    'an integer' => ['views', '`views` = 0'],
    'a bigint' => ['id', '`id` = 0'],
    'a float' => ['score', '`score` = 0'],
    'a bool' => ['on', '`on` = 0'],
    'a timestamp' => ['seen_at', '`seen_at` = 0'],
    'a string' => ['slug', "`slug` = ''"],
    'a qualified one' => ['docs.views', '`views` = 0'],
    'json keeps null' => ['meta', '`meta` is null'],
    'an unknown type' => ['other', '`other` is null'],
]);

it('filters not null by the empty value of the column', function (string $column, string $where) {
    expect(typedQuery()->whereNotNull($column)->toSql())->toBe(unlimited("select * from `docs` where {$where}"));
})->with([
    'an integer' => ['views', '`views` != 0'],
    'a string' => ['slug', "`slug` != ''"],
    'json keeps null' => ['meta', '`meta` is not null'],
    'an unknown type' => ['other', '`other` is not null'],
]);

it('keeps the boolean of a null filter', function () {
    expect(typedQuery()->where('slug', 'a')->orWhereNull('views')->toSql())
        ->toBe(unlimited('select * from `docs` where `slug` = ? or `views` = 0'));
});

it('compiles what a relation adds to a foreign key', function () {
    expect(typedQuery()->where('docs.views', 1)->whereNotNull('docs.views')->toSql())
        ->toBe(unlimited('select * from `docs` where `views` = ? and `views` != 0'));
});

it('gives an update and a delete without a filter a where that matches everything', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('update')->once()
        ->with('update `docs` set `views` = ? where `id` > ?', [1, 0])->andReturn(2);
    $connection->shouldReceive('delete')->once()
        ->with('delete from `docs` where `id` > ?', [0])->andReturn(2);

    $query = fn () => (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');

    expect($query()->update(['views' => 1]))->toBe(2)
        ->and($query()->delete())->toBe(2);
});

it('leaves a delete by id without any extra filter', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('delete')->once()
        ->with('delete from `docs` where `id` = ?', [5])->andReturn(1);

    expect((new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs')->delete(5))->toBe(1);
});

it('wraps each index of a table list', function () {
    expect(manticoreQuery('a,b')->limit(1)->toSql())->toBe('select * from `a`, `b` limit 1');
});

it('escapes the search syntax in matchText()', function () {
    expect(manticoreQuery()->matchText('a(b)|c-d!e@f~g"h&i/j^k$l=m<n\\o')->getBindings())
        ->toBe(['a\\(b\\)\\|c\\-d\\!e\\@f\\~g\\"h\\&i\\/j\\^k\\$l\\=m\\<n\\\\o']);
});

it('prefixes the field in matchText()', function () {
    expect(manticoreQuery()->matchText('a', 'title')->getBindings())->toBe(['@title a']);
});

it('puts match() first and merges the next one into it', function () {
    $q = manticoreQuery()->where('a', 1)->match('x')->where('b', 2)->match('y');

    expect($q->toSql())->toBe(unlimited('select * from `companies` where MATCH(?) and `a` = ? and `b` = ?'))
        ->and($q->getBindings())->toBe(['(x) (y)', 1, 2]);
});

it('leaves an or match() where it is, for the server to reject', function () {
    $q = manticoreQuery()->where('a', 1)->match('x', null, 'or');

    expect($q->toSql())->toBe(unlimited('select * from `companies` where `a` = ? or MATCH(?)'))
        ->and($q->getBindings())->toBe([1, 'x']);
});

it('compiles whereFullText() to MATCH', function () {
    expect(manticoreQuery()->whereFullText('title', 'a(b')->getBindings())->toBe(['@title a\\(b'])
        ->and(manticoreQuery()->whereFullText(['title', 'body'], 'x')->getBindings())->toBe(['@(title,body) x']);
});

it('writes a json path the way Manticore reads it', function () {
    expect(manticoreQuery('docs')->where('meta->a->b', 1)->toSql())->toBe(unlimited('select * from `docs` where meta.a.b = ?'))
        ->and(manticoreQuery('docs')->whereNull('meta->a')->toSql())->toBe(unlimited('select * from `docs` where meta.a is null'))
        ->and(manticoreQuery('docs')->where('meta->l[0]', 1)->toSql())->toBe(unlimited('select * from `docs` where meta.l[0] = ?'));
});

it('refuses a json path with anything but names and indexes, since it goes out unquoted', function (string $path) {
    expect(fn () => manticoreQuery('docs')->where($path, 1)->toSql())->toThrow(InvalidArgumentException::class, 'Invalid JSON path');
})->with(['meta->a` = 1 or `b', 'meta->a b', "meta->'a'", 'me ta->a', 'meta->a)--']);

it('compiles distinct() over named columns to a group by', function () {
    expect(manticoreQuery('docs')->select('a', 'b')->distinct()->toSql())
        ->toBe(unlimited('select `a`, `b` from `docs` group by `a`, `b`'))
        ->and(manticoreQuery('docs')->select('a')->groupBy('c')->distinct()->limit(1)->toSql())
        ->toBe('select `a` from `docs` group by `c`, `a` limit 1');
});

it('leaves a distinct() it cannot name for the server to reject', function () {
    expect(manticoreQuery('docs')->distinct()->toSql())->toBe(unlimited('select distinct * from `docs`'));
});

it('compiles upsert() to a REPLACE', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')->once()
        ->with('replace into `docs` (`id`, `v`) values (?, ?), (?, ?)', [1, 2, 3, 4])->andReturn(true);

    $query = (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');

    expect($query->upsert([['id' => 1, 'v' => 2], ['id' => 3, 'v' => 4]], 'id', ['v']))->toBe(2);
});

it('refuses increments before reaching the server', function (string $method) {
    expect(fn () => manticoreQuery('docs')->{$method}('views'))->toThrow(LogicException::class, $method);
})->with(['increment', 'decrement']);

it('refuses a join type the server would run as an inner join', function () {
    expect(fn () => manticoreQuery('docs')->rightJoin('b', 'docs.id', '=', 'b.x')->toSql())
        ->toThrow(LogicException::class, 'cannot run a right join')
        ->and(fn () => manticoreQuery('docs')->crossJoin('b')->toSql())
        ->toThrow(LogicException::class, 'cannot run a cross join');
});

it('finds the type of a column of a joined table', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->with('b')->andReturn(['n' => 'uint', 's' => 'string']);

    $query = (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))
        ->from('a')->join('b', 'a.id', '=', 'b.x');

    expect($query->where('b.n', '5')->where('b.s', 5)->getBindings())->toBe([5, '5']);
});

it('takes the operator shortcut with a value in the operator position', function () {
    expect(typedQuery()->where('views', '5', null, 'and')->getBindings())->toBe([5]);
});

it('counts by a star, since Manticore takes no other column in COUNT', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->once()
        ->withArgs(fn (string $sql) => str_starts_with($sql, 'select count(*)'))
        ->andReturn([(object) ['aggregate' => 2]]);

    $query = new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor);

    expect($query->from('docs')->count('views'))->toBe(2);
});

it('keeps a distinct count', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')->once()
        ->withArgs(fn (string $sql) => str_starts_with($sql, 'select count(distinct `views`)'))
        ->andReturn([(object) ['aggregate' => 2]]);

    $query = new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor);

    expect($query->from('docs')->distinct()->count('views'))->toBe(2);
});

function queryOn(ManticoreConnection $connection, string $table = 'docs'): ManticoreQueryBuilder
{
    return (new ManticoreQueryBuilder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from($table);
}

it('reads a lone value that looks like an operator as the value', function () {
    $q = typedQuery()->where('slug', '>');

    expect($q->toSql())->toBe(unlimited('select * from `docs` where `slug` = ?'))
        ->and($q->getBindings())->toBe(['>']);
});

it('leaves what is not a plain value alone, whatever the column', function () {
    expect(typedQuery()->where('slug', new Expression("'x'"))->toSql())->toContain("`slug` = 'x'")
        ->and(typedQuery()->where('slug', null)->toSql())->toContain("`slug` = ''")
        ->and(typedQuery()->where('slug', null)->getBindings())->toBe([])
        ->and(typedQuery()->where('slug', '=', fn ($sub) => $sub->select('a')->from('b')->limit(1))->toSql())->toContain('`slug` = (select')
        ->and(typedQuery()->where('on', true)->getBindings())->toBe([true]);
});

it('does not read the type of a column of the same name in another table', function () {
    expect(typedQuery()->where('other.views', '10')->getBindings())->toBe(['10']);
});

it('explains what to use when upsert() cannot run', function () {
    expect(fn () => typedQuery()->upsert(['id' => 1, 'views' => 2, 'slug' => 'a'], 'id', ['views']))
        ->toThrow(LogicException::class, 'Manticore can only run upsert() as a REPLACE, keyed by id and writing every column. To change some columns, use update(), or replaceWhereId() for one document.');
});

it('keeps the paging defaults of Laravel in forPageAfterId and forPageBeforeId', function () {
    $after = manticoreQuery('docs')->forPageAfterId();
    $before = manticoreQuery('docs')->forPageBeforeId();

    expect($after->toSql())->toBe('select * from `docs` where `id` > ? order by `id` asc limit 15')
        ->and($after->getBindings())->toBe([0])
        ->and($before->toSql())->toBe('select * from `docs` where `id` < ? order by `id` desc limit 15')
        ->and($before->getBindings())->toBe([0]);
});

it('lines up the columns of rows given in a different order to replace()', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')->once()
        ->with('replace into `docs` (`id`, `v`) values (?, ?), (?, ?)', [1, 2, 3, 4])->andReturn(true);

    expect(queryOn($connection)->replace([['v' => 2, 'id' => 1], ['id' => 3, 'v' => 4]]))->toBeTrue();
});

it('runs before-query callbacks on replace() and replaceWhereId()', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')->twice()->andReturn(true);

    $ran = 0;

    queryOn($connection)->beforeQuery(function () use (&$ran) {
        $ran++;
    })->replace(['id' => 1, 'v' => 2]);

    queryOn($connection)->beforeQuery(function () use (&$ran) {
        $ran++;
    })->replaceWhereId(1, ['v' => 2]);

    expect($ran)->toBe(2);
});

function listColumns(): array
{
    return ['id' => 'bigint', 'tags' => 'mva', 'big' => 'mva64', 'vec' => 'float_vector', 'vecs' => 'float_vector_array', 'name' => 'string'];
}

function listQuery(): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(listColumns());
    $connection->shouldReceive('update')->andReturnUsing(fn (string $sql) => $sql);
    $connection->shouldReceive('insert')->andReturnUsing(fn (string $sql) => $sql);

    return queryOn($connection);
}

it('writes a list as a tuple of numbers, so nothing else reaches the SQL', function (string $column, mixed $value, string $tuple) {
    expect(listQuery()->where('id', 1)->update([$column => $value]))
        ->toBe("update `docs` set `{$column}` = {$tuple} where `id` = ?");
})->with([
    'a list' => ['tags', [1, '2'], '(1, 2)'],
    'what it reads back as' => ['tags', '3,4', '(3, 4)'],
    'a zero in what it reads back as' => ['tags', '0,5', '(0, 5)'],
    'an empty value' => ['tags', '', '()'],
    'an empty list' => ['big', [], '()'],
    'an injection in a list' => ['tags', ['1) or (1=1', 2], '(1, 2)'],
    'an injection in a string' => ['big', '5) or (1=1,6', '(5, 6)'],
    'a vector' => ['vec', [1, '2.5'], '(1.0, 2.5)'],
    'a vector as it reads back' => ['vec', '0.5,1', '(0.5, 1.0)'],
]);

it('refuses a list inside a list, whose parts would be cast to 1', function (string $column) {
    expect(fn () => listQuery()->where('id', 1)->update([$column => [[1, 2], 3]]))
        ->toThrow(InvalidArgumentException::class, "Column [{$column}] takes a list of numbers");
})->with(['a vector' => ['vec'], 'a multi-value attribute' => ['tags']]);

it('inserts one row whose first value is a list', function (array $row, string $sql) {
    expect(listQuery()->insert($row))->toBe($sql);
})->with([
    'a vector first' => [['vec' => [1, 2], 'id' => 1], 'insert into `docs` (`vec`, `id`) values ((1.0, 2.0), ?)'],
    'a multi-value attribute first' => [['tags' => [1, 2], 'id' => 1], 'insert into `docs` (`tags`, `id`) values ((1, 2), ?)'],
    'only lists' => [['vec' => [1, 2], 'tags' => [3]], 'insert into `docs` (`vec`, `tags`) values ((1.0, 2.0), (3))'],
]);

it('inserts a batch whose keys are not 0, 1, 2', function () {
    expect(listQuery()->insert([3 => ['id' => 1, 'tags' => [1]], 7 => ['id' => 2, 'tags' => [2]]]))
        ->toBe('insert into `docs` (`id`, `tags`) values (?, (1)), (?, (2))');
});

it('inserts a batch keyed by labels, casting the lists in each row', function (array $batch, string $sql) {
    expect(listQuery()->insert($batch))->toBe($sql);
})->with([
    'a vector in a labeled row' => [
        ['doc-one' => ['id' => 1, 'vec' => [1, 2]]],
        'insert into `docs` (`id`, `vec`) values (?, (1.0, 2.0))',
    ],
    'UUID keys, rows that open with a list' => [
        ['0b4f5c1e-9d2a-4c6b-8f1e-2a3b4c5d6e7f' => ['tags' => [2], 'id' => 1], '1c5a6d2f-0e3b-4d7c-9a2f-3b4c5d6e7f80' => ['tags' => [3], 'id' => 2]],
        'insert into `docs` (`id`, `tags`) values (?, (2)), (?, (3))',
    ],
]);

it('reads a row whose lists have integer keys as one row', function () {
    expect(listQuery()->insert(['vec' => [2 => 0.5, 5 => 1], 'tags' => [1 => 3]]))
        ->toBe('insert into `docs` (`vec`, `tags`) values ((0.5, 1.0), (3))');
});

dataset('rows of lists with named keys', [
    'a vector' => [['vec' => ['x' => 1, 'y' => 2]], '`vec`', '(1.0, 2.0)'],
    'a vector with some keys named' => [['vec' => [1, 'y' => 2]], '`vec`', '(1.0, 2.0)'],
    'a multi-value attribute' => [['tags' => ['a' => 1, 'b' => 2]], '`tags`', '(1, 2)'],
    'a 64-bit multi-value attribute' => [['big' => ['a' => 1]], '`big`', '(1)'],
    'a vector array' => [['vecs' => ['a' => [1, 2], 'b' => [3, 4]]], '`vecs`', '[[1.0, 2.0], [3.0, 4.0]]'],
    'several columns' => [['vec' => ['x' => 1], 'tags' => ['a' => 2]], '`vec`, `tags`', '(1.0), (2)'],
    'a vector array labeled like a column' => [['vecs' => ['id' => [1, 2]]], '`vecs`', '[[1.0, 2.0]]'],
    'a vector labeled like columns' => [['vec' => ['id' => 0.5, 'name' => 1]], '`vec`', '(0.5, 1.0)'],
    'a multi-value attribute labeled like a column' => [['tags' => ['id' => 1]], '`tags`', '(1)'],
]);

it('inserts one row whose lists have named keys', function (array $row, string $columns, string $values) {
    expect(listQuery()->insert($row))->toBe("insert into `docs` ({$columns}) values ({$values})");
})->with('rows of lists with named keys');

it('replaces one row whose lists have named keys', function (array $row, string $columns, string $values) {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(listColumns());
    $connection->shouldReceive('insert')->once()
        ->with("replace into `docs` ({$columns}) values ({$values})", [])->andReturn(true);

    expect(queryOn($connection)->replace($row))->toBeTrue();
})->with('rows of lists with named keys');

it('keeps a batch whose label is the name of a list column, when the row is not that list', function (array $batch, string $sql) {
    expect(listQuery()->insert($batch))->toBe($sql);
})->with([
    'a vector' => [['vec' => ['id' => 1, 'vec' => [1, 2]]], 'insert into `docs` (`id`, `vec`) values (?, (1.0, 2.0))'],
    'a multi-value attribute' => [['tags' => ['id' => 1, 'tags' => [2]]], 'insert into `docs` (`id`, `tags`) values (?, (2))'],
    'a vector array' => [['vecs' => ['id' => 1, 'vecs' => [[1, 2]]]], 'insert into `docs` (`id`, `vecs`) values (?, [[1.0, 2.0]])'],
]);

it('keeps a batch whose rows hold lists with named keys', function () {
    expect(listQuery()->insert([['id' => 1, 'vec' => ['x' => 1, 'y' => 2]], ['id' => 2, 'vec' => ['x' => 3, 'y' => 4]]]))
        ->toBe('insert into `docs` (`id`, `vec`) values (?, (1.0, 2.0)), (?, (3.0, 4.0))');
});

it('upserts one row that opens with a list', function (array $row, ?array $update, string $tuple) {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(listColumns());
    $connection->shouldReceive('insert')->once()
        ->with("replace into `docs` (`id`, `vec`) values (?, {$tuple})", [1])->andReturn(true);

    expect(queryOn($connection)->upsert($row, 'id', $update))->toBe(1);
})->with([
    'a list, every column by default' => [['vec' => [1, 2], 'id' => 1], null, '(1.0, 2.0)'],
    'a list, every column named' => [['vec' => [1, 2], 'id' => 1], ['vec', 'id'], '(1.0, 2.0)'],
    'named keys, every column by default' => [['vec' => ['x' => 3, 'y' => 4], 'id' => 1], null, '(3.0, 4.0)'],
]);

it('keeps the columns an upsert() was told to write, when a label matches them', function () {
    expect(fn () => listQuery()->upsert(['vec' => ['id' => 0.5], 'id' => 7, 'name' => 'new text'], 'id', ['id']))
        ->toThrow(LogicException::class, 'Manticore can only run upsert() as a REPLACE');
});

it('reads an array without column names as a list when the column types are unknown', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('insert')->once()->andReturn(true);

    expect(queryOn($connection)->upsert(['a' => [1, 2], 'b' => [3, 4]], 'id'))->toBe(1);
});

it('replaces a batch keyed by labels, casting the lists in each row', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(['vec' => 'float_vector']);
    $connection->shouldReceive('insert')->once()
        ->with('replace into `docs` (`id`, `vec`) values (?, (1.0, 2.0))', [1])->andReturn(true);

    expect(queryOn($connection)->replace(['doc-one' => ['id' => 1, 'vec' => [1, 2]]]))->toBeTrue();
});

it('replaces one row whose first value is a list', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(['vec' => 'float_vector']);
    $connection->shouldReceive('insert')->once()
        ->with('replace into `docs` (`vec`, `id`) values ((1.0, 2.0), ?)', [1])->andReturn(true);

    expect(queryOn($connection)->replace(['vec' => [1, 2], 'id' => 1]))->toBeTrue();
});

it('leaves a list on any other column alone', function () {
    expect(listQuery()->where('id', 1)->update(['name' => [1, 2]]))->toBe('update `docs` set `name` = ? where `id` = ?');
});

it('wraps a table list with spaces', function () {
    expect(manticoreQuery('a, b')->limit(1)->toSql())->toBe('select * from `a`, `b` limit 1');
});

it('refuses a highlight option name that would be read as SQL', function () {
    expect(fn () => manticoreQuery('docs')->highlight('title', ['limit=5}), id as pwned, HIGHLIGHT({limit' => 1]))
        ->toThrow(InvalidArgumentException::class, 'Invalid Manticore option name');
});

it('puts a whereNullSafeEquals() value in its column type, as where() does', function () {
    expect(typedQuery()->whereNullSafeEquals('views', '10')->getBindings())->toBe([10])
        ->and(typedQuery()->whereNullSafeEquals('seen_at', '2026-01-02 00:00:00 UTC')->getBindings())->toBe([1767312000])
        ->and(typedQuery()->whereNullSafeEquals('score', 1.5)->toSql())->toContain('`score` = 1.5')
        ->and(typedQuery()->whereNullSafeEquals('views', null)->toSql())->toContain('`views` = 0')
        ->and(typedQuery()->where('slug', 'a')->whereNullSafeEquals('views', '10', 'or')->toSql())->toContain('or `views` = ?');
});

it('escapes quotes in highlight fields and options', function () {
    expect(manticoreQuery('docs')->getGrammar()->compileHighlight("a'b"))->toBe("HIGHLIGHT({}, 'a\\'b')")
        ->and(manticoreQuery('docs')->getGrammar()->compileHighlight(null, ['before_match' => "it's"]))->toBe("HIGHLIGHT({before_match='it\\'s'})");
});

it('names the column it refuses', function () {
    expect(fn () => manticoreQuery('docs')->where('a b.c', 1)->toSql())->toThrow(InvalidArgumentException::class, 'Invalid column [a b.c].');
});

it('recognises a sub-select written by hand in capitals', function () {
    expect(manticoreQuery('docs')->fromRaw('(SELECT id FROM x LIMIT 1)')->orderBy('id')->toSql())
        ->toBe('select * from (SELECT id FROM x LIMIT 1) order by `id` asc limit 2147483646');
});

it('only raises max_matches past the 1000 the server allows by default', function () {
    expect(manticoreQuery('docs')->limit(1000)->toSql())->toBe('select * from `docs` limit 1000')
        ->and(manticoreQuery('docs')->limit(1001)->toSql())->toBe('select * from `docs` limit 1001 OPTION max_matches=1001')
        ->and(manticoreQuery('docs')->limit(1)->offset(999)->toSql())->toBe('select * from `docs` limit 1 offset 999')
        ->and(manticoreQuery('docs')->limit(1)->offset(1000)->toSql())->toBe('select * from `docs` limit 1 offset 1000 OPTION max_matches=1001');
});

it('renders option values', function () {
    expect(manticoreQuery('docs')->limit(1)->option('a', 5)->option('b', new Expression('raw'))->option('c', ['x' => 1])->option('d', 'word')->toSql())
        ->toBe('select * from `docs` limit 1 OPTION a=5, b=raw, c=(x=1), d=word');
});

it('leaves a plain Laravel builder using this grammar as Laravel writes it', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');

    $query = (new Builder($connection, new ManticoreQueryGrammar($connection), new ManticoreProcessor))->from('docs');

    expect($query->whereNull('a')->toSql())->toBe('select * from `docs` where `a` is null');
});

it('ignores an empty or star field in match()', function () {
    expect(manticoreQuery()->match('a', '')->getBindings())->toBe(['a'])
        ->and(manticoreQuery()->match('a', '*')->getBindings())->toBe(['a']);
});

it('leaves a distinct() of a star for the server to reject', function () {
    expect(manticoreQuery('docs')->select('*')->distinct()->toSql())->toBe(unlimited('select distinct * from `docs`'));
});

it('refuses what cannot go in a numeric column before reaching the server', function (string $column, mixed $value) {
    expect(fn () => typedQuery()->where('id', 1)->update([$column => $value]))
        ->toThrow(InvalidArgumentException::class, "Column [{$column}]");
})->with([
    ['views', 'abc'],
    ['id', '01KQZX'],
    ['score', 'abc'],
    ['on', 'yes'],
    ['seen_at', 'not a date'],
    ['meta', 'not json'],
    ['views', 1e20],
    ['id', INF],
    ['on', NAN],
    ['seen_at', -1e20],
]);

function vectorArrayQuery(): ManticoreQueryBuilder
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->andReturn(['id' => 'bigint', 'chunks' => 'float_vector_array', 'name' => 'string']);
    $connection->shouldReceive('update')->andReturnUsing(fn (string $sql) => $sql);
    $connection->shouldReceive('insert')->andReturnUsing(fn (string $sql) => $sql);

    return queryOn($connection);
}

it('writes a float_vector_array as an array of vectors of numbers, so nothing else reaches the SQL', function (mixed $value, string $literal) {
    expect(vectorArrayQuery()->where('id', 1)->update(['chunks' => $value]))
        ->toBe("update `docs` set `chunks` = {$literal} where `id` = ?");
})->with([
    'several vectors' => [[[1, '2.5'], [3, 4]], '[[1.0, 2.5], [3.0, 4.0]]'],
    'one vector' => [[[0.25, -1]], '[[0.25, -1.0]]'],
    'what it reads back as' => ['[[1.000000,0.500000],[0.000000,2.000000]]', '[[1.0, 0.5], [0.0, 2.0]]'],
    'no vectors' => [[], '[]'],
    'no vectors as it reads back' => ['[]', '[]'],
    'an empty value' => ['', '[]'],
    'a null, which has no NULL to go to' => [null, '[]'],
    'an injection in a vector' => [[['1]]) or (1=1', 2]], '[[1.0, 2.0]]'],
]);

it('inserts a float_vector_array as an array of vectors', function () {
    expect(vectorArrayQuery()->insert(['id' => 1, 'chunks' => [[0.1, 0.2], [0.3, 0.4]]]))
        ->toBe('insert into `docs` (`id`, `chunks`) values (?, [[0.1, 0.2], [0.3, 0.4]])');
});

it('inserts one row whose first value is a float_vector_array', function () {
    expect(vectorArrayQuery()->insert(['chunks' => [[0.1, 0.2]], 'id' => 1]))
        ->toBe('insert into `docs` (`chunks`, `id`) values ([[0.1, 0.2]], ?)');
});

it('refuses a float_vector_array value that is not an array of vectors', function (mixed $value) {
    expect(fn () => vectorArrayQuery()->where('id', 1)->update(['chunks' => $value]))
        ->toThrow(InvalidArgumentException::class, 'Column [chunks] is of type float_vector_array');
})->with([
    'a flat list, which the server cannot split into vectors' => [[0.1, 0.2]],
    'a flat list as a string' => ['[0.1, 0.2]'],
    'a word' => ['many'],
    'an injection in a string' => ['[[1]]) or (1=1'],
    'a JSON object, whose keys would be dropped' => ['{"embedding": [1, 2]}'],
    'vectors as JSON objects' => ['[{"x": 1, "y": 2}]'],
    'a vector as a component, which would be cast to 1.0' => [[[[1, 2], 3]]],
    'a vector as a component, in a string' => ['[[[1, 2], 3]]'],
    'a JSON object as a component' => ['[[{"x": 1}, 2]]'],
]);

it('refuses knn() by document id on a float_vector_array column', function () {
    expect(fn () => vectorArrayQuery()->knn('chunks', 3, 5)->toSql())
        ->toThrow(LogicException::class, 'knn() by document id');
});

it('searches a float_vector_array column with one query vector, as a float_vector', function () {
    expect(vectorArrayQuery()->knn('chunks', [1, 0], 5)->toSql())->toContain('where knn(`chunks`, 5, (1.0, 0.0))');
});

it('leaves an auto-embeddings float_vector_array out of the emulated partial replace', function () {
    $uuid = '550e8400-e29b-41d4-a716-446655440000';

    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getName')->andReturn('manticore');
    $connection->shouldReceive('columnTypes')->with('articles')
        ->andReturn(['id' => 'uuid', 'title' => 'text', 'chunks' => 'float_vector_array', 'kept' => 'float_vector_array']);
    $connection->shouldReceive('insert')->with('replace into `articles` set `title` = ? where `id` = ?', ['new text', $uuid])->never();
    $connection->shouldReceive('select')->with('DESC `articles`')->andReturn([
        (object) ['Field' => 'id', 'Type' => 'uuid', 'Properties' => ''],
        (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
        (object) ['Field' => 'chunks', 'Type' => 'float_vector_array', 'Properties' => 'knn'],
        (object) ['Field' => 'kept', 'Type' => 'float_vector_array', 'Properties' => 'knn'],
    ]);
    $connection->shouldReceive('select')->with('SHOW CREATE TABLE `articles`')->andReturn([
        (object) ['Table' => 'articles', 'Create Table' => "CREATE TABLE articles (\nid uuid,\ntitle text,\nchunks float_vector_array knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='title' chunk_strategy='sentence',\nkept float_vector_array knn_type='hnsw' knn_dims='2' hnsw_similarity='L2'\n)"],
    ]);
    $connection->shouldReceive('select')
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === 'select * from `articles` where `id` = ? limit 1' && $bindings === [$uuid])
        ->andReturn([(object) ['title' => 'old text', 'id' => $uuid, 'chunks' => '[[0.500000,0.600000]]', 'kept' => '[[0.100000,0.200000]]']]);
    $connection->shouldReceive('insert')
        ->once()
        ->with('replace into `articles` (`title`, `id`, `kept`) values (?, ?, [[0.1, 0.2]])', ['new text', $uuid])
        ->andReturn(true);

    expect(queryOn($connection, 'articles')->replaceWhereId($uuid, ['title' => 'new text']))->toBeTrue();
});

/**
 * A connection to `articles`, whose `vec` is a float_vector defined as $vec in SHOW CREATE TABLE.
 */
function articlesWithVector(string $vec): ManticoreConnection
{
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->with('articles')
        ->andReturn(['id' => 'bigint', 'title' => 'text', 'tag' => 'string', 'vec' => 'float_vector']);
    $connection->shouldReceive('select')->with('SHOW CREATE TABLE `articles`')->andReturn([
        (object) ['Table' => 'articles', 'Create Table' => "CREATE TABLE articles (\nid bigint,\ntitle text,\ntag string attribute,\nvec {$vec}\n)"],
    ]);

    return $connection;
}

it('replaces the whole document by a numeric id when it has an auto-embeddings column, since a partial REPLACE keeps the old vector', function () {
    $connection = articlesWithVector("float_vector knn_type='hnsw' hnsw_similarity='COSINE' model_name='openai:embed' from='title' api_url='http://litellm:4000/v1/embeddings'");
    $connection->shouldReceive('select')->with('DESC `articles`')->andReturn([
        (object) ['Field' => 'id', 'Type' => 'bigint', 'Properties' => ''],
        (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
        (object) ['Field' => 'tag', 'Type' => 'string', 'Properties' => ''],
        (object) ['Field' => 'vec', 'Type' => 'float_vector', 'Properties' => 'knn'],
    ]);
    $connection->shouldReceive('select')
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === 'select * from `articles` where `id` = ? limit 1' && $bindings === [42])
        ->andReturn([(object) ['id' => 42, 'title' => 'old text', 'tag' => 'kept', 'vec' => '0.5,0.6']]);
    $connection->shouldReceive('insert')
        ->once()
        ->with('replace into `articles` (`id`, `title`, `tag`) values (?, ?, ?)', [42, 'new text', 'kept'])
        ->andReturn(true);

    expect(queryOn($connection, 'articles')->replaceWhereId(42, ['title' => 'new text']))->toBeTrue();
});

it('keeps the native partial replace by a numeric id when no vector is generated by the server', function () {
    $connection = articlesWithVector("float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='L2'");
    $connection->shouldReceive('insert')
        ->once()
        ->with('replace into `articles` set `title` = ? where `id` = ?', ['new text', 42])
        ->andReturn(true);

    expect(queryOn($connection, 'articles')->replaceWhereId(42, ['title' => 'new text']))->toBeTrue();
});

it('leaves the document out of knn() by a numeric id, which Manticore only does when the select lists id', function (int|string $id) {
    $q = manticoreQuery('docs')->select('title')->knn('embedding', $id, k: 10);

    expect($q->toSql())->toBe(unlimited('select `title` from `docs` where knn(embedding, 10, 42) and `id` != ?'))
        ->and($q->getBindings())->toBe([42]);
})->with(['an integer' => 42, 'a numeric string' => '42']);

it('adds no id filter to knn() by a vector', function () {
    expect(manticoreQuery('docs')->knn('embedding', [0.1, 0.2], k: 10)->getBindings())->toBe([]);
});

it('compiles knnText() with the text bound, which Manticore embeds with the model of the column', function () {
    $q = manticoreQuery('docs')->knnText('embedding', "it's a purse", k: 5);

    expect($q->toSql())->toBe(unlimited('select * from `docs` where knn(`embedding`, 5, ?)'))
        ->and($q->getBindings())->toBe(["it's a purse"]);
});

it('adds the ef argument to knnText()', function () {
    expect(manticoreQuery('docs')->knnText('embedding', 'purse', 10, ['ef' => 100, 'rescore' => true])->toSql())
        ->toContain('knn(`embedding`, 10, ?, {ef=100, rescore=1})');
});

it('takes an integer ef in knnText(), as in knn()', function () {
    expect(manticoreQuery('docs')->knnText('embedding', 'purse', 10, 2000)->toSql())
        ->toContain('knn(`embedding`, 10, ?, {ef=2000})');
});

it('keeps the knnText() binding in the order of the filters', function () {
    $q = manticoreQuery('docs')->where('tag', 'x')->knnText('embedding', 'purse')->where('views', 1);

    expect($q->getBindings())->toBe(['x', 'purse', 1]);
});

it('runs knnText() as one query, without reading a document first', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('select')
        ->once()
        ->withArgs(fn (string $sql, array $bindings = []) => $sql === unlimited('select * from `docs` where knn(`embedding`, 10, ?)') && $bindings === ['550e8400-e29b-41d4-a716-446655440000'])
        ->andReturn([]);

    queryOn($connection)->knnText('embedding', '550e8400-e29b-41d4-a716-446655440000')->get();
});

it('takes knnText() on a float_vector_array column', function () {
    expect(vectorArrayQuery()->knnText('chunks', 'how do I rotate a certificate')->toSql())
        ->toContain('knn(`chunks`, 10, ?)');
});

/*
| Names with non-ASCII letters, which the server takes from 29.9.0.
*/

it('takes a non-ASCII name wherever it takes a plain one', function (string $name) {
    $query = manticoreQuery('docs')->select("docs.{$name} as {$name}")->where("meta->{$name}->{$name}", 1);

    expect($query->toSql())->toBe(unlimited("select `{$name}` from `docs` where meta.{$name}.{$name} = ?"))
        ->and(manticoreQuery('docs')->join('tags', "tags.{$name}", '=', "docs.{$name}")->toSql())
        ->toContain("on tags.{$name} = docs.{$name}")
        ->and(manticoreQuery('docs')->knn($name, 1, 5)->toSql())->toContain("knn({$name}, 5, 1)")
        ->and(manticoreQuery('docs')->facet("meta.{$name}", $name)->facet($name)->toSql())
        ->toEndWith("FACET meta.{$name} AS {$name} FACET {$name}");
})->with(['имя', '名前', 'नमस्ते', 'naïve', 'х_1']);

it('drops the alias of a sub-select named in non-ASCII letters', function () {
    $query = manticoreQuery('docs');

    expect($query->newQuery()->fromSub(manticoreQuery('docs'), 'नमस्ते')->toSql())->not->toContain('नमस्ते');
});

it('still refuses a name that is not plain', function (Closure $build) {
    expect(fn () => $build(manticoreQuery('docs'))->toSql())->toThrow(InvalidArgumentException::class, 'Invalid');
})->with([
    'a qualified column' => [fn ($query) => $query->where('docs.a b', 1)->join('tags', 'tags.id', '=', 'docs.id')],
    'a JSON path' => [fn ($query) => $query->where('meta->a b', 1)],
    'a knn column by id' => [fn ($query) => $query->knn('a b', 1)],
    'a knn column starting with a digit' => [fn ($query) => $query->knn('1имя', 1)],
    'a facet field' => [fn ($query) => $query->facet('имя b')],
    'a facet field starting with a digit' => [fn ($query) => $query->facet('1имя')],
    'a facet alias' => [fn ($query) => $query->facet('имя', 'a b')],
]);

it('names a facet by its non-ASCII alias', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('selectResultSets')->andReturn([[], [], []]);

    $query = queryOn($connection, 'docs')->facet('год', 'выпуск')->facet(new Expression('тег AS नमस्ते'));

    expect(array_keys($query->getWithFacets()['facets']))->toBe(['выпуск', 'नमस्ते']);
});

it('reads the column types of a table named in non-ASCII letters', function () {
    $connection = Mockery::mock(ManticoreConnection::class)->makePartial();
    $connection->shouldReceive('select')->once()->with('DESC `नमस्ते`')->andReturn([(object) ['Field' => 'цена', 'Type' => 'uint']]);

    expect($connection->columnTypes('नमस्ते'))->toBe(['цена' => 'uint'])
        ->and($connection->columnTypes('a b'))->toBe([]);
});

it('casts a value by the type of a qualified non-ASCII column in a join', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->with('таблица')->andReturn(['цена' => 'uint']);

    $query = queryOn($connection, 'docs')->join('таблица', 'таблица.id', '=', 'docs.id')->where('таблица.цена', '10');

    expect($query->getBindings())->toBe([10]);
});

it('leaves an auto-embeddings column with a non-ASCII name out of a whole replace', function () {
    $connection = mockManticoreConnection();
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('columnTypes')->with('articles')
        ->andReturn(['id' => 'bigint', 'title' => 'text', 'नमस्ते' => 'float_vector']);
    $connection->shouldReceive('select')->with('DESC `articles`')->andReturn([
        (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
    ]);
    $connection->shouldReceive('select')->with('SHOW CREATE TABLE `articles`')->andReturn([
        (object) ['Create Table' => "CREATE TABLE articles (\nid bigint,\ntitle text,\nनमस्ते float_vector knn_type='hnsw' model_name='m' from='title'\n)"],
    ]);
    $connection->shouldReceive('select')->withArgs(fn (string $sql) => str_starts_with($sql, 'select *'))
        ->andReturn([(object) ['id' => 1, 'title' => 'old', 'नमस्ते' => '0.5,0.6']]);
    $connection->shouldReceive('insert')->once()
        ->with('replace into `articles` (`id`, `title`) values (?, ?)', [1, 'new'])->andReturn(true);

    expect(queryOn($connection, 'articles')->replaceWhereId(1, ['title' => 'new']))->toBeTrue();
});

it('refuses to order by a name with non-ASCII letters, which the server would ignore', function (Closure $build, string $column) {
    expect(fn () => $build(manticoreQuery('docs'))->toSql())
        ->toThrow(LogicException::class, "Manticore cannot order by [{$column}]");
})->with([
    'a column' => [fn ($query) => $query->orderBy('имя'), 'имя'],
    'one ASCII letter apart' => [fn ($query) => $query->orderBy('n')->orderByDesc('né'), 'né'],
    'a qualified column' => [fn ($query) => $query->join('tags', 'tags.id', '=', 'docs.id')->orderBy('tags.имя'), 'tags.имя'],
    'a JSON path' => [fn ($query) => $query->orderBy('meta->ключ'), 'meta->ключ'],
    'outside a sub-select' => [fn ($query) => $query->newQuery()->fromSub(manticoreQuery('docs'), 't')->orderBy('имя'), 'имя'],
]);

it('orders by an ASCII alias, an expression, or a column of a table named in non-ASCII letters', function () {
    expect(manticoreQuery('docs')->select('имя as name')->orderBy('name')->toSql())
        ->toBe(unlimited('select `имя` as `name` from `docs` order by `name` asc'))
        ->and(manticoreQuery('docs')->orderByRaw('`имя` desc')->orderBy(new Expression('weight() + 0 /* é */'))->toSql())
        ->toContain('order by `имя` desc, weight() + 0 /* é */ asc')
        ->and(manticoreQuery('таблица')->orderBy('таблица.n')->toSql())
        ->toBe(unlimited('select * from `таблица` order by `n` asc'));
});

it('does not remember a table as having no columns, which is what pretend() reads', function () {
    $connection = Mockery::mock(ManticoreConnection::class)->makePartial();
    $connection->shouldReceive('select')->twice()->with('DESC `docs`')
        ->andReturn([], [(object) ['Field' => 'n', 'Type' => 'uint']]);

    expect($connection->columnTypes('docs'))->toBe([])
        ->and($connection->columnTypes('docs'))->toBe(['n' => 'uint'])
        ->and($connection->columnTypes('docs'))->toBe(['n' => 'uint']);
});

it('forgets the column types after unprepared(), which may run several statements', function () {
    $connection = Mockery::mock(ManticoreConnection::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $connection->shouldReceive('select')->twice()->andReturn([(object) ['Field' => 'n', 'Type' => 'uint']]);
    $connection->shouldReceive('run')->once()->andReturn(true);

    $connection->columnTypes('docs');
    $connection->unprepared('select 1; alter table docs add column x int');
    $connection->columnTypes('docs');
});

it('casts the values of a Collection in whereIn() and whereBetween()', function () {
    $query = typedQuery()->whereIn('views', collect(['10', '20']))->whereBetween('views', collect(['1', '2']));

    expect($query->getBindings())->toBe([10, 20, 1, 2]);
});

it('leaves a subquery in whereIn() and a period in whereBetween() to Laravel', function () {
    $period = CarbonPeriod::create('2026-01-01', '1 day', '2026-01-03');
    $query = typedQuery()->whereIn('views', fn ($sub) => $sub->select('n')->from('other'))->whereBetween('seen_at', $period);

    expect($query->toSql())->toContain('`views` in (select `n` from `other`')
        ->and(array_map(fn (DateTimeInterface $date) => $date->format('Y-m-d'), $query->getBindings()))->toBe(['2026-01-01', '2026-01-03']);
});

it('escapes the keyword operators in matchText()', function () {
    expect(manticoreQuery()->matchText('a_MAYBE -SENTENCE PARAGRAPH ZONE:x ZONESPAN:y maybe NEAR/2')->getBindings())
        ->toBe(['a_\\MAYBE \\-\\SENTENCE \\PARAGRAPH \\ZONE:x \\ZONESPAN:y maybe NEAR\\/2']);
});

it('leaves the field and empty searches out of a blank one', function () {
    expect(manticoreQuery()->match('', 'title')->getBindings())->toBe([''])
        ->and(manticoreQuery()->match('  ', 'title')->getBindings())->toBe(['  '])
        ->and(manticoreQuery()->match('')->match('x')->getBindings())->toBe(['x'])
        ->and(manticoreQuery()->match('x')->match('', 'title')->getBindings())->toBe(['x']);
});

it('escapes backslashes in highlight fields and options, so none can close the string', function () {
    $grammar = manticoreQuery('docs')->getGrammar();

    expect($grammar->compileHighlight('a\\'))->toBe("HIGHLIGHT({}, 'a\\\\')")
        ->and($grammar->compileHighlight(null, ['before_match' => "\\'"]))->toBe("HIGHLIGHT({before_match='\\\\\\''})");
});
