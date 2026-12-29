<?php

namespace ManticoreEloquent\Database\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\Grammar;
use Illuminate\Support\Fluent;
use InvalidArgumentException;
use LogicException;

class ManticoreSchemaGrammar extends Grammar
{
    /**
     * Manticore columns take no modifiers (no nullable/default/auto-increment).
     *
     * @var string[]
     */
    protected $modifiers = [];

    /**
     * Compile CREATE TABLE, declaring id when there is no other column, since a table needs one.
     * $connection is passed by Laravel 10/11, while on 12 the grammar holds its own.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @param  Connection|null  $connection
     * @return string
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command, $connection = null): string
    {
        $columns = implode(', ', $this->getManticoreColumns($blueprint->getAddedColumns()) ?: ['`id` bigint']);

        $sql = sprintf('create table %s (%s)', $this->wrapTable($blueprint), $columns);

        $engine = $blueprint->engine ?? (($connection ?? $this->connection ?? null)?->getConfig('engine'));

        if (! empty($engine)) {
            $sql .= " engine='".$engine."'";
        }

        $options = $this->getManticoreTableOptions($blueprint);

        if ($options !== '') {
            $sql .= ' '.$options;
        }

        return $sql;
    }

    /**
     * Collect table-level Manticore options (min_infix_len, morphology, …) declared via the
     * Blueprint macros, and render them as the trailing key='value' pairs of CREATE TABLE.
     *
     * @param  Blueprint  $blueprint
     * @return string
     */
    protected function getManticoreTableOptions(Blueprint $blueprint): string
    {
        $options = [];

        foreach ($blueprint->getCommands() as $command) {
            if ($command->name === 'manticoreTableOptions') {
                $options = array_merge($options, $command->options ?? []);
            }
        }

        if (empty($options)) {
            return '';
        }

        $pairs = [];

        foreach ($options as $key => $value) {
            $pairs[] = $key."='".addcslashes((string) $value, "\\'")."'";
        }

        return implode(' ', $pairs);
    }

    /**
     * One ALTER per column, as Manticore adds them one at a time. Laravel 10 runs one command for
     * all the added columns, and later versions one for each.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return array<int, string>
     */
    public function compileAdd(Blueprint $blueprint, Fluent $command): array
    {
        $table = $this->wrapTable($blueprint);

        $columns = isset($command->column) ? [$command->column] : $blueprint->getAddedColumns();

        return array_map(fn (string $column) => "alter table {$table} add column {$column}", $this->getManticoreColumns($columns));
    }

    /**
     * Compile DROP TABLE.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return string
     */
    public function compileDrop(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table '.$this->wrapTable($blueprint);
    }

    /**
     * Compile DROP TABLE IF EXISTS.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return string
     */
    public function compileDropIfExists(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table if exists '.$this->wrapTable($blueprint);
    }

    /**
     * Compile a table rename.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return string
     */
    public function compileRename(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table '.$this->wrapTable($blueprint).' rename '.$this->wrapTable($command->to);
    }

    /**
     * Change int to bigint, or vector model options, one per statement. Anything but the options
     * and macro defaults is refused, as it would be ignored. Laravel 10 sends one command for all.
     *
     * @see https://manual.manticoresearch.com/Updating_table_schema_and_settings
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @param  Connection|null  $connection
     * @return array<int, string>
     *
     * @throws LogicException
     */
    public function compileChange(Blueprint $blueprint, Fluent $command, $connection = null)
    {
        $columns = isset($command->column) ? [$command->column] : $blueprint->getChangedColumns();
        $statements = [];

        foreach ($columns as $column) {
            $alter = 'alter table '.$this->wrapTable($blueprint).' modify column '.$this->wrap($column);

            if ($column->type === 'bigInteger') {
                $statements[] = $alter.' bigint';

                continue;
            }

            if (! in_array($column->type, ['floatVector', 'floatVectorArray'], true)) {
                throw new LogicException("Manticore can only change a column to bigInteger, or the knnOptions of a vector column, so it cannot change [{$column->name}] to [{$column->type}].");
            }

            if (empty($column->knnOptions) || $column->dims !== null || $column->knnType !== 'hnsw' || $column->similarity !== 'L2') {
                throw new LogicException("Manticore can only change the knnOptions of [{$column->name}], so pass at least one, and leave dims, knnType and similarity out.");
            }

            foreach ($column->knnOptions as $key => $value) {
                $statements[] = $alter.' '.$key."='".addcslashes((string) $value, "\\'")."'";
            }
        }

        return $statements;
    }

    /**
     * Manticore has no foreign keys to declare, so the column stays and the constraint is left out,
     * as with indexes.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return null
     */
    public function compileForeign(Blueprint $blueprint, Fluent $command)
    {
        return null;
    }

    /**
     * Manticore has no foreign keys, so there is none to drop.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return null
     */
    public function compileDropForeign(Blueprint $blueprint, Fluent $command)
    {
        return null;
    }

    /**
     * A text field is already full-text indexed.
     *
     * @see https://manual.manticoresearch.com/Creating_a_table/Data_types
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return null
     */
    public function compileFulltext(Blueprint $blueprint, Fluent $command)
    {
        return null;
    }

    /**
     * A text field is already full-text indexed, so there is no separate index to drop.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return null
     */
    public function compileDropFullText(Blueprint $blueprint, Fluent $command)
    {
        return null;
    }

    /**
     * Compile one ALTER … DROP COLUMN per dropped column.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return array<int, string>
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): array
    {
        $table = $this->wrapTable($blueprint);

        return array_map(
            fn ($column) => "alter table {$table} drop column ".$this->wrap($column),
            $command->columns
        );
    }

    /**
     * Column definitions, minus the implicit `id` Manticore manages on its own. A UUID id
     * has to be declared, since that is what makes the table use UUID document ids.
     *
     * @param  array  $columns
     * @return array<int, string>
     */
    protected function getManticoreColumns(array $columns): array
    {
        $definitions = [];

        foreach ($columns as $column) {
            if (strtolower($column->name) === 'id' && $column->type !== 'uuid') {
                continue;
            }

            $definitions[] = $this->wrap($column).' '.$this->getType($column);
        }

        return $definitions;
    }

    /**
     * The definition of a column, or a clear error when Manticore has no type for it.
     *
     * @see https://manual.manticoresearch.com/Creating_a_table/Data_types
     *
     * @param  Fluent  $column
     * @return string
     *
     * @throws LogicException
     */
    protected function getType(Fluent $column)
    {
        if (! method_exists($this, 'type'.ucfirst($column->type))) {
            throw new LogicException("Manticore has no column type for [{$column->type}], used by column [{$column->name}].");
        }

        return parent::getType($column);
    }

    /**
     * Full-text searchable field. Defaults to Manticore's implicit `indexed stored`;
     * use ->indexed()/->stored() on the column to spell the options out explicitly.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeText(Fluent $column): string
    {
        $parts = ['text'];

        if (! empty($column->indexed)) {
            $parts[] = 'indexed';
        }

        if (! empty($column->stored)) {
            $parts[] = 'stored';
        }

        return implode(' ', $parts);
    }

    /**
     * UUID document id. Manticore only allows this type on the `id` column and rejects it
     * anywhere else.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeUuid(Fluent $column): string
    {
        return 'uuid';
    }

    /**
     * Plain string attribute (filterable/sortable, not full-text).
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeString(Fluent $column): string
    {
        return 'string';
    }

    /**
     * Char behaves like a string attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeChar(Fluent $column): string
    {
        return 'string';
    }

    /**
     * 32-bit integer attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Tiny integers collapse to a 32-bit integer.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTinyInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Small integers collapse to a 32-bit integer.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeSmallInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Medium integers collapse to a 32-bit integer.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeMediumInteger(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * 64-bit integer attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeBigInteger(Fluent $column): string
    {
        return 'bigint';
    }

    /**
     * Floating-point attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeFloat(Fluent $column): string
    {
        return 'float';
    }

    /**
     * Doubles are stored as float.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeDouble(Fluent $column): string
    {
        return 'float';
    }

    /**
     * Decimals are stored as float — Manticore has no fixed-precision type.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeDecimal(Fluent $column): string
    {
        return 'float';
    }

    /**
     * Boolean attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeBoolean(Fluent $column): string
    {
        return 'bool';
    }

    /**
     * JSON document attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeJson(Fluent $column): string
    {
        return 'json';
    }

    /**
     * JSONB maps to the same json type.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeJsonb(Fluent $column): string
    {
        return 'json';
    }

    /**
     * Stored as a Unix timestamp.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTimestamp(Fluent $column): string
    {
        return 'timestamp';
    }

    /**
     * Datetimes are stored as a Unix timestamp.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeDateTime(Fluent $column): string
    {
        return 'timestamp';
    }

    /**
     * Dates are stored as a Unix timestamp.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeDate(Fluent $column): string
    {
        return 'timestamp';
    }

    /**
     * Multi-value attribute (uint set).
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeMva(Fluent $column): string
    {
        return 'multi';
    }

    /**
     * Multi-value attribute (bigint set).
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeMva64(Fluent $column): string
    {
        return 'multi64';
    }

    /**
     * Float vector column for KNN / semantic search, with its knn_* options inline.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeFloatVector(Fluent $column): string
    {
        return $this->vectorType('float_vector', $column);
    }

    /**
     * Several vectors per document. Without knn_type they are stored, not searchable, and options
     * are refused, as the server drops them, a model too, so it never embeds.
     *
     * @see https://manual.manticoresearch.com/Creating_a_table/Data_types#Float-vector-array
     *
     * @param  Fluent  $column
     * @return string
     *
     * @throws InvalidArgumentException
     */
    protected function typeFloatVectorArray(Fluent $column): string
    {
        if (! isset($column->knnType) && (isset($column->dims) || isset($column->similarity) || ! empty($column->knnOptions))) {
            throw new InvalidArgumentException("Column [{$column->name}] has no knnType, so its vectors are stored without a KNN index and it takes no options. Give it a knnType, or leave out dims, similarity and knnOptions.");
        }

        return $this->vectorType('float_vector_array', $column);
    }

    /**
     * A vector type with whichever knn_* options the column sets.
     *
     * @param  string  $type
     * @param  Fluent  $column
     * @return string
     */
    protected function vectorType(string $type, Fluent $column): string
    {
        $parts = [$type];

        if (isset($column->knnType)) {
            $parts[] = "knn_type='".addcslashes((string) $column->knnType, "\\'")."'";
        }

        if (isset($column->dims)) {
            $parts[] = "knn_dims='".addcslashes((string) $column->dims, "\\'")."'";
        }

        if (isset($column->similarity)) {
            $parts[] = "hnsw_similarity='".addcslashes((string) $column->similarity, "\\'")."'";
        }

        foreach ((array) ($column->knnOptions ?? []) as $key => $value) {
            $parts[] = $key."='".addcslashes((string) $value, "\\'")."'";
        }

        return implode(' ', $parts);
    }

    /**
     * Tiny text is a full-text field, as text is.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTinyText(Fluent $column): string
    {
        return $this->typeText($column);
    }

    /**
     * Medium text is a full-text field, as text is.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeMediumText(Fluent $column): string
    {
        return $this->typeText($column);
    }

    /**
     * Long text is a full-text field, as text is.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeLongText(Fluent $column): string
    {
        return $this->typeText($column);
    }

    /**
     * Enums are stored as a string attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeEnum(Fluent $column): string
    {
        return 'string';
    }

    /**
     * Sets are stored as a string attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeSet(Fluent $column): string
    {
        return 'string';
    }

    /**
     * IP addresses are stored as a string attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeIpAddress(Fluent $column): string
    {
        return 'string';
    }

    /**
     * MAC addresses are stored as a string attribute.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeMacAddress(Fluent $column): string
    {
        return 'string';
    }

    /**
     * Manticore has no type for a time of day, so it stays as written.
     *
     * @see https://manual.manticoresearch.com/Creating_a_table/Data_types
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTime(Fluent $column): string
    {
        return 'string';
    }

    /**
     * A time of day with a timezone is stored as a string, as time is.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTimeTz(Fluent $column): string
    {
        return 'string';
    }

    /**
     * Years are stored as an integer.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeYear(Fluent $column): string
    {
        return 'integer';
    }

    /**
     * Stored as a Unix timestamp, as timestamp is.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTimestampTz(Fluent $column): string
    {
        return 'timestamp';
    }

    /**
     * Datetimes with a timezone are stored as a Unix timestamp.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeDateTimeTz(Fluent $column): string
    {
        return 'timestamp';
    }

    /**
     * Wrap an identifier in Manticore backticks, leaving * alone.
     *
     * @param  string  $value
     * @return string
     */
    protected function wrapValue($value): string
    {
        if ($value !== '*') {
            return '`'.str_replace('`', '``', $value).'`';
        }

        return $value;
    }
}
