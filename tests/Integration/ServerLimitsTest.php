<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What the driver says Manticore does not do, run against the server with raw SQL. docs/compatibility.md
 * points here wherever the manual does not state the limit. When a release adds one of these, this
 * test fails, and the driver and the docs can take advantage of it.
 */
beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_a');
    $db->statement('DROP TABLE IF EXISTS limits_b');
    $db->statement('CREATE TABLE limits_a (title text, name string, n int, f float, ts timestamp, j json)');
    $db->statement('CREATE TABLE limits_b (a_id bigint, note string)');
    $db->statement("INSERT INTO limits_a (id, title, name, n, f, ts, j) VALUES (1, 'one', 'alpha', 1, 1.5, 1000, '{\"l\":[1,2]}')");
    $db->statement("INSERT INTO limits_a (id, title, name, n, f, ts, j) VALUES (2, 'two', 'beta', 2, 2.5, 2000, '{\"l\":[3]}')");
    $db->statement("INSERT INTO limits_b (id, a_id, note) VALUES (11, 1, 'x')");
});

afterEach(function () {
    try {
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS limits_a');
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS limits_b');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('rejects this SQL', function (string $sql) {
    DB::connection('manticore')->select($sql);
})->with([
    // Sub-selects only exist in FROM: SELECT * FROM (SELECT ...) ORDER BY ... LIMIT ...
    // https://manual.manticoresearch.com/Searching/Sub-selects
    'a subquery in IN' => 'SELECT id FROM limits_a WHERE id IN (SELECT a_id FROM limits_b)',
    'EXISTS, used by whereHas' => 'SELECT * FROM limits_a WHERE EXISTS (SELECT * FROM limits_b WHERE limits_a.id = limits_b.a_id)',
    'a subquery in the select list, used by withCount' => 'SELECT limits_a.*, (SELECT COUNT(*) FROM limits_b WHERE limits_a.id = limits_b.a_id) AS c FROM limits_a',
    'SELECT EXISTS, used by exists()' => 'SELECT EXISTS(SELECT 1 FROM limits_a)',
    'a sub-select with an alias' => 'SELECT * FROM (SELECT id FROM limits_a LIMIT 5) AS t ORDER BY id ASC',
    'a sub-select without an order outside' => 'SELECT * FROM (SELECT id FROM limits_a LIMIT 5)',
    'a sub-select with columns outside' => 'SELECT id FROM (SELECT id FROM limits_a LIMIT 5) ORDER BY id ASC',
    'an aggregate outside a sub-select' => 'SELECT COUNT(*) FROM (SELECT id FROM limits_a LIMIT 5) ORDER BY id ASC',

    // The syntax is {INNER | LEFT} JOIN, once: https://manual.manticoresearch.com/Searching/Joining
    'a cross join' => 'SELECT * FROM limits_a CROSS JOIN limits_b',
    'two joins' => 'SELECT * FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id INNER JOIN limits_b ON limits_a.id = limits_b.a_id',

    // The manual only documents COUNT(*) and COUNT(DISTINCT):
    // https://manual.manticoresearch.com/Searching/Grouping
    'COUNT of a column' => 'SELECT COUNT(n) FROM limits_a',
    // The manual gives ORDER BY random(), which this server rejects. RAND() works, as
    // the rand_seed option documents, and it is what Laravel writes.
    // https://manual.manticoresearch.com/Searching/Sorting_and_ranking
    'ORDER BY random()' => 'SELECT id FROM limits_a ORDER BY random()',

    // Not stated in the manual, so proved here.
    'REGEX compared with 1 in WHERE' => "SELECT id FROM limits_a WHERE REGEX(name, '^al') = 1",
    'COUNT DISTINCT of a string of the joined table' => 'SELECT COUNT(DISTINCT limits_b.note) FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id',
    'a star of the left table' => 'SELECT limits_a.* FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id',
    'MAX of a string' => 'SELECT MAX(name) FROM limits_a',
    'MIN of a string' => 'SELECT MIN(name) FROM limits_a',
    'backticks in a join' => 'SELECT * FROM limits_a INNER JOIN limits_b ON `limits_a`.`id` = `limits_b`.`a_id`',
    'backticks around a table and column in the select list' => 'SELECT `limits_a`.`n` FROM limits_a',
    'backticks around a table and column in WHERE' => 'SELECT id FROM limits_a WHERE `limits_a`.`n` = 1',
    'backticks around a table and column in ORDER BY' => 'SELECT id FROM limits_a ORDER BY `limits_a`.`n` ASC',
    'backticks around a table and column in GROUP BY' => 'SELECT n, COUNT(*) FROM limits_a GROUP BY `limits_a`.`n`',
    'JSON_CONTAINS, used by whereJsonContains' => "SELECT id FROM limits_a WHERE json_contains(`j`, '1', '$.\"l\"')",
    'JSON_LENGTH, used by whereJsonLength' => "SELECT id FROM limits_a WHERE json_length(`j`, '$.\"l\"') = 2",
    'a table alias in a join' => 'SELECT * FROM limits_a AS a INNER JOIN limits_b AS b ON a.id = b.a_id',
    'a star of the other table' => 'SELECT limits_b.* FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id',
    'a named text field with its table in a join' => 'SELECT limits_a.title FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id',
    'UNION' => 'SELECT id FROM limits_a UNION SELECT id FROM limits_a',
    'LIKE, which the manual does not list among the operators of WHERE' => "SELECT id FROM limits_a WHERE name LIKE 'al%'",
    'SELECT DISTINCT' => 'SELECT DISTINCT name FROM limits_a',
    '<=>, which the manual does not list among the operators' => 'SELECT id FROM limits_a WHERE n <=> 1',
    'FOR UPDATE' => 'SELECT id FROM limits_a WHERE id = 1 FOR UPDATE',
    'LOCK IN SHARE MODE' => 'SELECT id FROM limits_a WHERE id = 1 LOCK IN SHARE MODE',

    // A function or expression cannot be used directly in WHERE: filter on its alias.
    // https://manual.manticoresearch.com/Searching/Filters
    'two columns compared, used by whereColumn' => 'SELECT id FROM limits_a WHERE n > id',
    'a date function, used by whereDate' => "SELECT id FROM limits_a WHERE DATE(ts) = '2026-01-01'",
    'ANY over a JSON array in WHERE' => 'SELECT id FROM limits_a WHERE ANY(x = 1 FOR x IN j.l)',
    'LENGTH in WHERE' => 'SELECT id FROM limits_a WHERE LENGTH(j.l) = 2',

    // https://manual.manticoresearch.com/Searching/Full_text_matching/Basic_usage
    'two MATCH' => "SELECT id FROM limits_a WHERE MATCH('one') AND MATCH('two')",
    'MATCH with OR' => "SELECT id FROM limits_a WHERE MATCH('one') OR n = 2",

    // IS NULL is for JSON: https://manual.manticoresearch.com/Searching/Expressions
    'IS NULL on an integer' => 'SELECT id FROM limits_a WHERE n IS NULL',
    'a filter on a text field' => "SELECT id FROM limits_a WHERE title = 'one'",

    // A quoted number is only taken in some forms, which the manual does not state. The driver
    // sends numbers unquoted, so none of this reaches the server.
    'a quoted number with >=' => "SELECT id FROM limits_a WHERE n >= '1'",
    'a quoted number with no spaces' => "SELECT id FROM limits_a WHERE n='1'",
    'a quoted number in IN' => "SELECT id FROM limits_a WHERE n IN ('1')",
    'a quoted number in BETWEEN' => "SELECT id FROM limits_a WHERE n BETWEEN '1' AND '2'",
    'a quoted number on a float' => "SELECT id FROM limits_a WHERE f = '1.5'",
    // The driver does not know the type of a joined column or of an aggregate.
    'a quoted number on a column of the joined table' => "SELECT limits_a.id FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id WHERE limits_b.a_id = '1'",
    'a float in NOT BETWEEN' => 'SELECT id FROM limits_a WHERE f NOT BETWEEN 1.0 AND 2.0',
    'a quoted number in HAVING' => "SELECT n, COUNT(*) AS c FROM limits_a GROUP BY n HAVING c >= '1'",
    'a float compared with avg() in HAVING' => 'SELECT name, AVG(f) AS a FROM limits_a GROUP BY name HAVING a > 2.6',
    'OR in HAVING, used by orHaving' => 'SELECT name, COUNT(*) AS c FROM limits_a GROUP BY name HAVING c > 5 OR c < 2',
    'a float in NOT BETWEEN in HAVING' => 'SELECT name, MAX(f) AS m FROM limits_a GROUP BY name HAVING m NOT BETWEEN 1.5 AND 2.5',
    'a quoted number on a timestamp' => "SELECT id FROM limits_a WHERE ts = '1000'",
    'a number on a string' => 'SELECT id FROM limits_a WHERE name = 1',
])->throws(QueryException::class);

// The page of REGEX() has it return 1 on a match and 0 otherwise, and shows it in a select list only:
// https://manual.manticoresearch.com/Functions/String_functions
it('filters by REGEX() in WHERE when it is not compared', function () {
    $rows = DB::connection('manticore')->select('SELECT id FROM limits_a WHERE REGEX(name, ?)', ['^al']);

    expect(array_column($rows, 'id'))->toBe([1]);
});

it('rejects this statement', function (string $sql) {
    DB::connection('manticore')->statement($sql);
})->with([
    // The syntax has no LIMIT or ORDER BY, and requires WHERE:
    // https://manual.manticoresearch.com/Data_creation_and_modification/Updating_documents/UPDATE
    'UPDATE without WHERE' => 'UPDATE limits_a SET n = 1',
    'UPDATE with LIMIT' => 'UPDATE limits_a SET n = 1 WHERE id = 1 LIMIT 1',
    'UPDATE with ORDER BY' => 'UPDATE limits_a SET n = 1 WHERE id = 1 ORDER BY id',
    'an expression in UPDATE, used by increment()' => 'UPDATE limits_a SET n = n + 1 WHERE id = 1',
    'a full-text field in UPDATE' => "UPDATE limits_a SET title = 'x' WHERE id = 1",
    'NULL in UPDATE' => 'UPDATE limits_a SET n = NULL WHERE id = 1',
    'a string at a JSON path, which takes numbers only' => "UPDATE limits_a SET j.l = 'x' WHERE id = 1",

    // https://manual.manticoresearch.com/Data_creation_and_modification/Deleting_documents
    'DELETE without WHERE' => 'DELETE FROM limits_a',
    'DELETE with LIMIT' => 'DELETE FROM limits_a WHERE id = 1 LIMIT 1',
    'DELETE with ORDER BY' => 'DELETE FROM limits_a WHERE id = 1 ORDER BY id',

    // Not stated in the manual, so proved here.
    'a foreign key' => 'ALTER TABLE limits_a ADD CONSTRAINT c FOREIGN KEY (n) REFERENCES limits_b (id)',
    'a unique index' => 'CREATE UNIQUE INDEX i ON limits_a (n)',
    'an index' => 'CREATE INDEX i ON limits_a (n)',
    'a primary key' => 'ALTER TABLE limits_a ADD PRIMARY KEY (n)',
    'a full-text index' => 'ALTER TABLE limits_a ADD FULLTEXT i (title)',
    'a comment' => "CREATE TABLE limits_c (n int comment 'c')",
    'backticks around a table and column in UPDATE' => 'UPDATE limits_a SET `limits_a`.`n` = 1 WHERE id = 1',
    'a view' => 'CREATE VIEW v AS SELECT id FROM limits_a',
    'a default' => 'CREATE TABLE limits_c (n int default 1)',
    'not null' => 'CREATE TABLE limits_c (n int not null)',
    'a table without columns' => 'CREATE TABLE limits_c ()',
    'INSERT ... SELECT, used by insertUsing' => 'INSERT INTO limits_b (id) SELECT id FROM limits_a',
    'INSERT IGNORE' => "INSERT IGNORE INTO limits_a (id, name) VALUES (1, 'x')",
    'ON DUPLICATE KEY' => "INSERT INTO limits_a (id, name) VALUES (1, 'x') ON DUPLICATE KEY UPDATE name = 'y'",
    'NULL in INSERT' => 'INSERT INTO limits_a (id, n) VALUES (3, NULL)',

    // ALTER adds, drops and widens columns, and changes the model options of a vector column, which
    // AutoEmbeddingsTest covers: https://manual.manticoresearch.com/Updating_table_schema_and_settings
    'RENAME COLUMN' => 'ALTER TABLE limits_a RENAME COLUMN n TO m',
    'MODIFY COLUMN to another type than bigint' => 'ALTER TABLE limits_a MODIFY COLUMN name text',
])->throws(QueryException::class);

it('ignores these writes without an error, which the driver works around', function () {
    $db = DB::connection('manticore');

    $db->statement("UPDATE limits_a SET n = '77' WHERE id = 1");
    $db->statement("UPDATE limits_a SET f = '9.5' WHERE id = 1");
    $db->statement('UPDATE limits_a SET name = 5 WHERE id = 1');

    $row = $db->selectOne('SELECT n, f, name FROM limits_a WHERE id = 1');

    expect($row->n)->toBe(1)
        ->and($row->f)->toBe(1.5)
        ->and($row->name)->toBe('alpha');
});

it('stores what cannot go in a numeric column without an error, which the driver refuses', function () {
    $db = DB::connection('manticore');

    $db->statement("INSERT INTO limits_a (id, n) VALUES (3, 'abc')");
    $db->statement("INSERT INTO limits_a (id, n) VALUES ('7abc', 1)");
    $db->statement('UPDATE limits_a SET n = 1.7 WHERE id = 1');
    $db->statement("INSERT INTO limits_a (id, j) VALUES (4, 'not json')");

    expect($db->selectOne('SELECT n FROM limits_a WHERE id = 3')->n)->toBe(0)
        ->and($db->select('SELECT id FROM limits_a WHERE id = 7'))->toHaveCount(1)
        ->and($db->selectOne('SELECT n FROM limits_a WHERE id = 1')->n)->toBe(1071225242)
        ->and($db->selectOne('SELECT j FROM limits_a WHERE id = 4')->j)->toBeNull();
});

it('trims out-of-range numbers, as the manual says', function () {
    // https://manual.manticoresearch.com/Data_creation_and_modification/Updating_documents/UPDATE
    $db = DB::connection('manticore');
    $db->statement('INSERT INTO limits_a (id, n) VALUES (3, -1)');

    expect($db->selectOne('SELECT n FROM limits_a WHERE id = 3')->n)->toBe(4294967295);
});

it('reports a duplicate id with an error of its own, not the 1062 of MySQL', function () {
    DB::connection('manticore')->statement('INSERT INTO limits_a (id, n) VALUES (1, 1)');
})->throws(UniqueConstraintViolationException::class, 'duplicate id');

it('orders at random with RAND(), which Laravel writes', function () {
    expect(DB::connection('manticore')->select('SELECT id FROM limits_a ORDER BY RAND()'))->toHaveCount(2);
});

it('returns 20 rows and stops at 1000 unless told otherwise', function () {
    // https://manual.manticoresearch.com/Searching/Pagination
    $db = DB::connection('manticore');

    foreach (range(3, 40) as $id) {
        $db->statement("INSERT INTO limits_a (id, name) VALUES ({$id}, 'x')");
    }

    expect($db->select('SELECT id FROM limits_a'))->toHaveCount(20)
        ->and(fn () => $db->select('SELECT id FROM limits_a LIMIT 1 OFFSET 1000'))->toThrow(QueryException::class);
});

it('counts the documents of the left table in COUNT(*) on a left join, not the rows', function () {
    $db = DB::connection('manticore');
    $db->statement("INSERT INTO limits_b (id, a_id, note) VALUES (12, 1, 'y')");

    expect($db->select('SELECT limits_a.id FROM limits_a LEFT JOIN limits_b ON limits_a.id = limits_b.a_id'))->toHaveCount(3);

    $count = (array) $db->selectOne('SELECT COUNT(*) FROM limits_a LEFT JOIN limits_b ON limits_a.id = limits_b.a_id');

    expect((int) reset($count))->toBe(2);
});

it('returns no more joined rows than the documents of the left table, or 1000, whatever max_matches says', function () {
    // The manual's Joining page states no such cap, and its own LEFT JOIN example returns more rows
    // than its left table has documents. SHOW META still counts every row.
    $db = DB::connection('manticore');
    $db->statement('INSERT INTO limits_a (id, n) VALUES '.implode(', ', array_map(fn ($id) => "({$id}, 1)", range(3, 101))));
    $db->statement('INSERT INTO limits_b (id, a_id, note) VALUES '.implode(', ', array_map(fn ($id) => "({$id}, 1, 'x')", range(12, 21))));

    $rows = $db->select('SELECT limits_a.id FROM limits_a LEFT JOIN limits_b ON limits_a.n = limits_b.a_id LIMIT 5000 OPTION max_matches=5000');
    $meta = collect($db->select('SHOW META'))->pluck('Value', 'Variable_name');

    expect($rows)->toHaveCount(1000)
        ->and((int) $meta['total_found'])->toBe(100 * 11 + 1);
});

it('fails knn() by document id on a float_vector_array, which the manual does not cover', function () {
    if (! supportsFloatVectorArray()) {
        $this->markTestSkipped('float_vector_array needs Manticore 29.9.0 or later.');
    }

    // The manual's "Find similar docs by id" names no column type, and its float_vector_array
    // sections never mention it. Buddy reads the document's vectors and builds a query it cannot parse.
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_vectors');
    $db->statement("CREATE TABLE limits_vectors (v float_vector_array knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement('INSERT INTO limits_vectors (id, v) VALUES (1, [[1,0],[0,1]]), (2, [[1,1]])');

        expect(fn () => $db->select('SELECT id FROM limits_vectors WHERE knn(v, 5, 1)'))->toThrow(QueryException::class)
            ->and($db->select('SELECT id FROM limits_vectors WHERE knn(v, 5, (1,0))'))->toHaveCount(2);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_vectors');
    }
});

it('drops the options of a float_vector_array without knn_type, which the manual does not cover', function () {
    if (! supportsFloatVectorArray()) {
        $this->markTestSkipped('float_vector_array needs Manticore 29.9.0 or later.');
    }

    // The manual says such a column "needs no options at all", not what becomes of them. The
    // server takes them and keeps none: no width check, and a model, even a missing one, never runs.
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_vectors');
    $db->statement("CREATE TABLE limits_vectors (title text, v float_vector_array knn_dims='2' hnsw_similarity='l2' hnsw_m='32' model_name='no-such/model' from='title')");

    try {
        $db->statement("INSERT INTO limits_vectors (id, title, v) VALUES (1, 'a', [[1,2,3]]), (2, 'b', [])");

        expect($db->select('SHOW CREATE TABLE limits_vectors')[0]->{'Create Table'})->toContain("v float_vector_array\n)")
            ->and(collect($db->select('SELECT id, v FROM limits_vectors ORDER BY id ASC'))->pluck('v')->all())
            ->toBe(['[[1.000000,2.000000,3.000000]]', '[]']);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_vectors');
    }
});

it('leaves the document out of knn() by its id only when the select lists id, which the manual does not cover', function () {
    // The manual's "Find similar docs by id" example selects id and shows no source document, but
    // never says it is left out. Without id in the select it comes back first, at distance 0.
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_vectors');
    $db->statement("CREATE TABLE limits_vectors (name string, v float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement("INSERT INTO limits_vectors (id, name, v) VALUES (1, 'a', (0,0)), (2, 'b', (0,1)), (3, 'c', (5,5))");

        expect(array_column($db->select('SELECT id, name FROM limits_vectors WHERE knn(v, 5, 1)'), 'name'))->toBe(['b', 'c'])
            ->and(array_column($db->select('SELECT name FROM limits_vectors WHERE knn(v, 5, 1)'), 'name'))->toBe(['a', 'b', 'c']);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_vectors');
    }
});

it('finds nothing by knn() on a document id with the column in backticks, which the manual does not cover', function () {
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_vectors');
    $db->statement("CREATE TABLE limits_vectors (v float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement('INSERT INTO limits_vectors (id, v) VALUES (1, (0,0)), (2, (0,1)), (3, (5,5))');

        expect($db->select('SELECT id FROM limits_vectors WHERE knn(`v`, 5, 1)'))->toBe([])
            ->and($db->select('SELECT id FROM limits_vectors WHERE knn(v, 5, 1)'))->toHaveCount(2);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_vectors');
    }
});

it('skips the non-ASCII bytes of an ORDER BY name, which the manual does not cover', function () {
    if (! supportsNonAsciiNames()) {
        $this->markTestSkipped('Non-ASCII names need a newer Manticore.');
    }

    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_names');
    $db->statement('CREATE TABLE limits_names (n int, né int, имя int, j json)');

    try {
        $db->statement('INSERT INTO limits_names (id, n, né, имя, j) VALUES '
            ."(1, 2, 2, 2, '{\"key\":2,\"ключ\":2}'), (2, 3, 1, 3, '{\"key\":3,\"ключ\":3}'), (3, 1, 3, 1, '{\"key\":1,\"ключ\":1}')");
        $ids = fn (string $sql) => array_column($db->select($sql), 'id');

        // `né` sorts by n, and j.ключ keeps the order of the ids, both without an error.
        expect($ids('SELECT id FROM limits_names ORDER BY `né` DESC'))->toBe([2, 1, 3])
            ->and($ids('SELECT id, `né` AS a FROM limits_names ORDER BY a DESC'))->toBe([3, 1, 2])
            ->and($ids('SELECT id FROM limits_names ORDER BY j.key DESC'))->toBe([2, 1, 3])
            ->and($ids('SELECT id FROM limits_names ORDER BY j.ключ DESC'))->toBe([1, 2, 3])
            ->and($ids('SELECT id, j.ключ AS a FROM limits_names ORDER BY a DESC'))->toBe([2, 1, 3])
            ->and(fn () => $db->select('SELECT id FROM limits_names ORDER BY `имя` DESC'))
            ->toThrow(QueryException::class, "'desc' not found");
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_names');
    }
});

it('skips the non-ASCII bytes of the ORDER BY of FACET and WITHIN GROUP too, which the manual does not cover', function () {
    if (! supportsNonAsciiNames()) {
        $this->markTestSkipped('Non-ASCII names need a newer Manticore.');
    }

    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_names');
    $db->statement('CREATE TABLE limits_names (g int, n int, né int)');

    try {
        $db->statement('INSERT INTO limits_names (id, g, n, né) VALUES (1, 1, 2, 2), (2, 1, 3, 1), (3, 1, 1, 3)');
        $facet = fn (string $facet) => array_column(
            array_map(fn ($row) => (array) $row, $db->selectResultSets("SELECT id FROM limits_names LIMIT 1 FACET {$facet}")[1]),
            str_contains($facet, ' AS a ') ? 'a' : 'né'
        );

        expect($facet('né ORDER BY né DESC'))->toBe([1, 2, 3]) // by n
            ->and($facet('né AS a ORDER BY a DESC'))->toBe([3, 2, 1])
            ->and($db->selectOne('SELECT id FROM limits_names GROUP BY g WITHIN GROUP ORDER BY né DESC')->id)->toBe(2)
            ->and($db->selectOne('SELECT id, né AS a FROM limits_names GROUP BY g WITHIN GROUP ORDER BY a DESC')->id)->toBe(3);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_names');
    }
});

it('updates no JSON path in a column named in non-ASCII letters, which the manual does not cover', function () {
    if (! supportsNonAsciiNames()) {
        $this->markTestSkipped('Non-ASCII names need a newer Manticore.');
    }

    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_names');
    $db->statement('CREATE TABLE limits_names (j json, мета json)');

    try {
        $db->statement("INSERT INTO limits_names (id, j, мета) VALUES (1, '{\"ключ\":1}', '{\"a\":1}')");
        $db->statement('UPDATE limits_names SET j.ключ = 2 WHERE id = 1');

        expect($db->select('SELECT id FROM limits_names WHERE j.ключ = 2 AND мета.a = 1'))->toHaveCount(1)
            ->and(fn () => $db->statement('UPDATE limits_names SET мета.a = 2 WHERE id = 1'))
            ->toThrow(QueryException::class, "attribute 'мета.a' not found");
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_names');
    }
});

it('takes a quoted number in these forms, so the rule is not that it rejects them', function () {
    $db = DB::connection('manticore');

    expect($db->select("SELECT id FROM limits_a WHERE n = '1'"))->toHaveCount(1)
        ->and($db->select("SELECT id FROM limits_a WHERE n > '1'"))->toHaveCount(1);
});

it('reads any join type but inner and left as an alias, and runs an inner join', function () {
    // The syntax is {INNER | LEFT} JOIN: https://manual.manticoresearch.com/Searching/Joining
    $db = DB::connection('manticore');
    $db->statement("INSERT INTO limits_b (id, a_id, note) VALUES (12, 99, 'no document')");

    foreach (['RIGHT', 'FULL', 'ANYTHING'] as $type) {
        expect($db->select("SELECT limits_a.id, limits_b.id FROM limits_a {$type} JOIN limits_b ON limits_a.id = limits_b.a_id"))->toHaveCount(1);
    }
});

it('returns no rows for an alias that repeats the column in a join', function () {
    expect(DB::connection('manticore')->select('SELECT limits_a.id AS id FROM limits_a INNER JOIN limits_b ON limits_a.id = limits_b.a_id'))->toHaveCount(0);
});

it('finds elements of a JSON array of strings with IN, and of numbers only on newer servers', function () {
    // The manual does not say, so this test is the proof: on 29.9.0 and older j.l IN (2) finds nothing;
    // on 31.0.16 and 32.1.3 it finds id 1 (l = [1,2], from beforeEach) and id 3.
    $db = DB::connection('manticore');
    $db->statement('REPLACE INTO limits_a (id, j) VALUES (3, \'{"s":["x"],"l":[2]}\')');
    $version = strtok($db->selectOne("SHOW STATUS LIKE 'version'")->Value, ' ');

    expect($db->select("SELECT id FROM limits_a WHERE j.s IN ('x')"))->toHaveCount(1)
        ->and($db->select('SELECT id FROM limits_a WHERE j.l IN (2)'))->toHaveCount(version_compare($version, '31.0.16', '>=') ? 2 : 0);
});

it('takes these alternatives the manual gives for what WHERE cannot do', function () {
    $db = DB::connection('manticore');

    expect($db->select('SELECT id, n > id AS c FROM limits_a WHERE c = 1'))->toHaveCount(0)
        ->and($db->select("SELECT id, REGEX(name, '^al') AS r FROM limits_a WHERE r = 1"))->toHaveCount(1)
        ->and($db->select('SELECT id, ANY(x = 1 FOR x IN j.l) AS c FROM limits_a WHERE c = 1'))->toHaveCount(1)
        ->and($db->select('SELECT id, LENGTH(j.l) AS c FROM limits_a WHERE c = 2'))->toHaveCount(1)
        ->and($db->select('SELECT id, YEAR(ts) AS y FROM limits_a WHERE y = 1970'))->toHaveCount(2);
});

it('rolls back inserts but not updates, as the manual says', function () {
    // https://manual.manticoresearch.com/Data_creation_and_modification/Transactions
    $db = DB::connection('manticore');

    $db->unprepared('BEGIN');
    $db->statement('UPDATE limits_a SET n = 50 WHERE id = 1');
    $db->statement("INSERT INTO limits_a (id, name) VALUES (9, 'x')");
    $db->unprepared('ROLLBACK');

    expect($db->selectOne('SELECT n FROM limits_a WHERE id = 1')->n)->toBe(50)
        ->and($db->select('SELECT id FROM limits_a WHERE id = 9'))->toHaveCount(0);
});

// The manual has k as deprecated, in favour of LIMIT: https://manual.manticoresearch.com/Searching/KNN
it('returns more rows than the k of a knn(), so only LIMIT caps them', function () {
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_knn');
    $db->statement("CREATE TABLE limits_knn (n int, v float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement('INSERT INTO limits_knn (id, n, v) VALUES '.implode(', ', array_map(fn (int $i) => "({$i}, {$i}, (0, {$i}))", range(1, 10))));
        $ids = fn (string $rest) => array_column($db->select("SELECT id FROM limits_knn WHERE knn(v, 3, (0, 0)) {$rest}"), 'id');

        expect($ids(''))->toHaveCount(10)
            ->and($ids('LIMIT 3'))->toBe([1, 2, 3]);

        // On disk too, once there is a filter.
        $db->statement('FLUSH RAMCHUNK limits_knn');

        expect($ids('AND n > 0'))->toHaveCount(10)
            ->and($ids('AND n > 0 LIMIT 3'))->toBe([1, 2, 3]);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_knn');
    }
});

it('returns one row past the LIMIT of a knn() by document id, which the manual does not cover', function () {
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_knn');
    $db->statement("CREATE TABLE limits_knn (n int, v float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement('INSERT INTO limits_knn (id, n, v) VALUES '.implode(', ', array_map(fn (int $i) => "({$i}, {$i}, (0, {$i}))", range(1, 10))));
        $ids = fn (string $target, string $rest) => array_column($db->select("SELECT id FROM limits_knn WHERE knn(v, 3, {$target}) AND id != 1 {$rest}"), 'id');

        expect($ids('1', 'LIMIT 3'))->toBe([2, 3, 4, 5])
            ->and($ids('1', 'LIMIT 3 OFFSET 3'))->toBe([5, 6, 7])
            ->and($ids('(0, 1)', 'LIMIT 3'))->toBe([2, 3, 4]);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_knn');
    }
});

it('drops the facets of a knn() by document id with a limit, which the manual does not cover', function () {
    $db = DB::connection('manticore');
    $db->statement('DROP TABLE IF EXISTS limits_knn');
    $db->statement("CREATE TABLE limits_knn (n int, v float_vector knn_type='hnsw' knn_dims='2' hnsw_similarity='l2')");

    try {
        $db->statement('INSERT INTO limits_knn (id, n, v) VALUES (1, 1, (0, 0)), (2, 2, (0, 1))');

        expect($db->selectResultSets('SELECT id FROM limits_knn WHERE knn(v, 5, 1) FACET n'))->toHaveCount(2)
            ->and($db->selectResultSets('SELECT id FROM limits_knn WHERE knn(v, 5, 1) LIMIT 5 FACET n'))->toHaveCount(1)
            ->and($db->selectResultSets('SELECT id FROM limits_knn WHERE knn(v, 5, (0, 0)) LIMIT 5 FACET n'))->toHaveCount(2);
    } finally {
        $db->statement('DROP TABLE IF EXISTS limits_knn');
    }
});
