<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Connections set up as an application would: with a table prefix, split into read and write,
| and disconnected in the middle of its work.
*/

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }
});

it('runs reads, writes and schema changes through a table prefix', function () {
    config(['database.connections.prefixed' => ['prefix' => 'px_'] + config('database.connections.manticore')]);
    $db = DB::connection('prefixed');
    $schema = Schema::connection('prefixed');
    $drop = fn () => array_map([$schema, 'dropIfExists'], ['docs', 'owners', 'renamed']);
    $drop();

    try {
        $schema->create('docs', function (Blueprint $table) {
            $table->text('title');
            $table->integer('n');
            $table->floatVector('v', 2);
        });
        $schema->create('owners', function (Blueprint $table) {
            $table->bigInteger('doc_id');
            $table->integer('k');
        });
        $db->table('docs')->insert([['id' => 1, 'title' => 'x y', 'n' => '5', 'v' => [0, 0]], ['id' => 2, 'title' => 'y', 'n' => 6, 'v' => [0, 1]]]);
        $db->table('owners')->insert(['id' => 1, 'doc_id' => 1, 'k' => '3']);
        $schema->table('docs', fn (Blueprint $table) => $table->string('slug'));
        $db->table('docs')->where('n', '5')->update(['slug' => 'one']);
        $db->table('docs')->replaceWhereId(1, ['title' => 'a \\ b']);

        expect(Schema::connection('manticore')->hasTable('px_docs'))->toBeTrue()
            ->and($schema->hasColumn('docs', 'slug'))->toBeTrue()
            ->and($db->table('docs')->join('owners', 'docs.id', '=', 'owners.doc_id')->where('owners.k', 3)->pluck('docs.slug')->all())->toBe(['one'])
            ->and($db->table('docs')->facet('n')->getWithFacets()['facets']['n'])->toHaveCount(2)
            ->and($db->table('docs')->knn('v', 1)->pluck('id')->all())->toBe([2])
            ->and($db->table('docs')->where('id', 1)->value('title'))->toBe('a \\ b');

        $schema->rename('owners', 'renamed');

        expect($schema->hasTable('renamed'))->toBeTrue()
            ->and($db->table('renamed')->where('k', '3')->count())->toBe(1);
    } finally {
        $drop();
    }
});

it('reads its own writes through a sticky read and write connection', function () {
    $config = config('database.connections.manticore');
    config(['database.connections.split' => ['read' => ['host' => $config['host']], 'write' => ['host' => $config['host']], 'sticky' => true] + $config]);
    // Through another connection, or creating the table would already count as a write.
    $schema = Schema::connection('manticore');
    $schema->dropIfExists('split_docs');
    $schema->create('split_docs', fn (Blueprint $table) => $table->integer('n'));

    try {
        $split = DB::connection('split');

        expect($split->getReadPdo())->not->toBe($split->getPdo());

        $split->table('split_docs')->insert(['id' => 1, 'n' => '3']);

        expect($split->getReadPdo())->toBe($split->getPdo())
            ->and($split->table('split_docs')->where('n', '3')->count())->toBe(1);
    } finally {
        $schema->dropIfExists('split_docs');
    }
});

it('reconnects after disconnect()', function () {
    $db = DB::connection('manticore');
    $schema = Schema::connection('manticore');
    $schema->dropIfExists('reconnect_docs');
    $schema->create('reconnect_docs', fn (Blueprint $table) => $table->integer('n'));

    try {
        $db->table('reconnect_docs')->insert(['id' => 1, 'n' => 3]);
        $db->disconnect();

        expect($db->table('reconnect_docs')->where('n', '3')->count())->toBe(1);
    } finally {
        $schema->dropIfExists('reconnect_docs');
    }
});
