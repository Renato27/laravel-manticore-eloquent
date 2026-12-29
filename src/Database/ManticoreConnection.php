<?php

namespace ManticoreEloquent\Database;

use DateTimeInterface;
use Exception;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use ManticoreEloquent\Database\Query\Grammars\ManticoreQueryGrammar;
use ManticoreEloquent\Database\Query\ManticoreQueryBuilder;
use ManticoreEloquent\Database\Query\Processors\ManticoreProcessor;
use ManticoreEloquent\Database\Schema\ManticoreSchemaBuilder;
use ManticoreEloquent\Database\Schema\ManticoreSchemaGrammar;

class ManticoreConnection extends MySqlConnection
{
    /**
     * Column types read from DESC, by table.
     *
     * @var array<string, array<string, string>>
     */
    protected array $columnTypes = [];

    /**
     * Column types of a table per DESC, empty unless it is a single existing table. An empty answer
     * is not remembered, since pretend() reads nothing.
     *
     * @param  string  $table
     * @return array<string, string>
     */
    public function columnTypes(string $table): array
    {
        $table = $this->getTablePrefix().$table;

        if (isset($this->columnTypes[$table])) {
            return $this->columnTypes[$table];
        }

        if (! preg_match('/^[\w\x80-\xff]+$/', $table)) {
            return [];
        }

        try {
            $columns = $this->select('DESC `'.$table.'`');
        } catch (QueryException) {
            return [];
        }

        if ($columns === []) {
            return [];
        }

        return $this->columnTypes[$table] = array_column($columns, 'Type', 'Field');
    }

    /**
     * Manticore reports a repeated id as a generic error and not as MySQL's 1062. Knowing it is what
     * lets createOrFirst() and firstOrCreate() find the document that already exists.
     *
     * @param  Exception  $exception
     * @return bool
     */
    protected function isUniqueConstraintError(Exception $exception)
    {
        return str_contains($exception->getMessage(), 'duplicate id');
    }

    /**
     * Forget the known column types when a statement can change them.
     *
     * @param  string  $query
     * @param  array  $bindings
     * @return bool
     */
    public function statement($query, $bindings = [])
    {
        if (preg_match('/^\s*(create|alter|drop)\b/i', $query)) {
            $this->columnTypes = [];
        }

        return parent::statement($query, $bindings);
    }

    /**
     * Forget the known column types: unprepared() may run several statements.
     *
     * @param  string  $query
     * @return bool
     */
    public function unprepared($query)
    {
        $this->columnTypes = [];

        return parent::unprepared($query);
    }

    /**
     * A timestamp column holds a Unix integer, so a date is sent as one. As a date string it
     * would be rejected by UPDATE, and stored as 0 by INSERT.
     *
     * @param  array  $bindings
     * @return array
     */
    public function prepareBindings(array $bindings)
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = $value->getTimestamp();
            }
        }

        return parent::prepareBindings($bindings);
    }

    /**
     * Use the Manticore query grammar in place of the MySQL one.
     *
     * @return ManticoreQueryGrammar
     */
    protected function getDefaultQueryGrammar(): ManticoreQueryGrammar
    {
        return $this->withManticoreTablePrefix(new ManticoreQueryGrammar($this));
    }

    /**
     * Use the Manticore schema grammar in place of the MySQL one.
     *
     * @return ManticoreSchemaGrammar
     */
    protected function getDefaultSchemaGrammar(): ManticoreSchemaGrammar
    {
        return $this->withManticoreTablePrefix(new ManticoreSchemaGrammar($this));
    }

    /**
     * Apply the table prefix on the versions that still have withTablePrefix() (Laravel 12 dropped
     * it). Those also need the grammar to be told the connection, for toRawSql().
     *
     * @template TGrammar of \Illuminate\Database\Grammar
     *
     * @param  TGrammar  $grammar
     * @return TGrammar
     */
    protected function withManticoreTablePrefix($grammar)
    {
        if (method_exists($grammar, 'setConnection')) {
            $grammar->setConnection($this);
        }

        return method_exists($this, 'withTablePrefix')
            ? $this->withTablePrefix($grammar)
            : $grammar;
    }

    /**
     * Hand back a schema builder that introspects Manticore via SHOW TABLES / DESC.
     *
     * @return ManticoreSchemaBuilder
     */
    public function getSchemaBuilder(): ManticoreSchemaBuilder
    {
        if ($this->schemaGrammar === null) {
            $this->useDefaultSchemaGrammar();
        }

        return new ManticoreSchemaBuilder($this);
    }

    /**
     * Use the Manticore result post-processor.
     *
     * @return ManticoreProcessor
     */
    protected function getDefaultPostProcessor(): ManticoreProcessor
    {
        return new ManticoreProcessor;
    }

    /**
     * Start queries on the Manticore-aware builder, so models inherit match()/option()/facet().
     *
     * @return ManticoreQueryBuilder
     */
    public function query(): ManticoreQueryBuilder
    {
        return new ManticoreQueryBuilder(
            $this,
            $this->getQueryGrammar(),
            $this->getPostProcessor()
        );
    }
}
