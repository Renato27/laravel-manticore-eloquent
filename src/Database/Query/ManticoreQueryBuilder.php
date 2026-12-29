<?php

namespace ManticoreEloquent\Database\Query;

use Carbon\CarbonPeriod;
use Closure;
use DatePeriod;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ManticoreEloquent\Database\Query\Grammars\ManticoreQueryGrammar;
use RuntimeException;

class ManticoreQueryBuilder extends Builder
{
    /**
     * Manticore query OPTION pairs, e.g. ['ranker' => 'sph04', 'max_matches' => 5000].
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * Add a MATCH() condition in search syntax (use matchText() for user text); calls share the one
     * MATCH() the server takes. A blank one is left unscoped, as that is a syntax error. It rides on
     * the first where, as Eloquent groups the wheres of a scope by their count.
     *
     * @param  string  $query
     * @param  string|null  $field
     * @param  string  $boolean
     * @return static
     */
    public function match(string $query, ?string $field = null, string $boolean = 'and'): static
    {
        $expression = $field !== null && $field !== '' && $field !== '*' && trim($query) !== ''
            ? '@'.$field.' '.$query
            : $query;

        $where = ['type' => 'Match', 'value' => $expression, 'boolean' => $boolean];

        if ($boolean !== 'and') {
            $this->wheres[] = $where;
            $this->addBinding($expression, 'where');

            return $this;
        }

        $this->restoreLeadingMatch();

        $first = $this->wheres[0] ?? null;
        $previous = ($first['type'] ?? null) === 'Match' ? $first['value'] : ($first['match']['value'] ?? null);

        if ($previous !== null) {
            $where['value'] = $previous === '' || $expression === '' ? $previous.$expression : "({$previous}) ({$expression})";
            $this->bindings['where'][0] = $where['value'];
        } else {
            array_unshift($this->bindings['where'], $expression);
        }

        if ($first === null || $first['type'] === 'Match') {
            $this->wheres[0] = $where;
        } else {
            $this->wheres[0]['match'] = $where;
        }

        return $this;
    }

    /**
     * Puts a MATCH() that a scope has since grouped back on the first where, for the next to merge with.
     *
     * @return void
     */
    protected function restoreLeadingMatch(): void
    {
        $wheres = $this->grammar->matchFirst($this->wheres);

        if (count($wheres) > count($this->wheres)) {
            $match = array_shift($wheres);
            $wheres[0]['match'] = $match;
        }

        $this->wheres = $wheres;
    }

    /**
     * Add a MATCH() condition for plain words, such as a user's: nothing in them is read as search
     * syntax, so MAYBE, SENTENCE, PARAGRAPH, ZONE: and ZONESPAN: are broken up too.
     *
     * @param  string  $text
     * @param  string|null  $field
     * @param  string  $boolean
     * @return static
     */
    public function matchText(string $text, ?string $field = null, string $boolean = 'and'): static
    {
        $escaped = addcslashes($text, '\\()|-!@~"&/^$=<');

        return $this->match(preg_replace('/(?=MAYBE|SENTENCE|PARAGRAPH|ZONE)/', '\\\\', $escaped), $field, $boolean);
    }

    /**
     * Add a full-text condition on one or several fields. Manticore has it as MATCH().
     *
     * @param  string|array<int, string>  $columns
     * @param  string  $value
     * @param  array<string, mixed>  $options
     * @param  string  $boolean
     * @return static
     */
    public function whereFullText($columns, $value, array $options = [], $boolean = 'and')
    {
        $columns = (array) $columns;

        return $this->matchText($value, count($columns) > 1 ? '('.implode(',', $columns).')' : $columns[0], $boolean);
    }

    /**
     * Add a basic where clause, with the value in its column's type. <=> goes out as =, since the
     * server does not have it and there is no NULL to make them differ.
     *
     * @param  mixed  $column
     * @param  mixed  $operator
     * @param  mixed  $value
     * @param  string  $boolean
     * @return static
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if (is_string($column)) {
            [$value, $operator] = $this->prepareValueAndOperator($value, $operator, func_num_args() === 2);

            if ($this->invalidOperator($operator)) {
                [$value, $operator] = [$operator, '='];
            }

            if ($operator === '<=>') {
                $operator = '=';
            }

            $value = $this->castToColumn($column, $value);
        }

        return parent::where($column, $operator, $value, $boolean);
    }

    /**
     * Compare as where() does, with the value in its column's type. The parent is not called, as
     * not every supported Laravel has it.
     *
     * @param  ExpressionContract|string  $column
     * @param  mixed  $value
     * @param  string  $boolean
     * @return static
     */
    public function whereNullSafeEquals($column, $value, $boolean = 'and')
    {
        return $this->where($column, '=', $value, $boolean);
    }

    /**
     * Add a "where in" clause, with the values in their column's type.
     *
     * @param  ExpressionContract|string  $column
     * @param  mixed  $values
     * @param  string  $boolean
     * @param  bool  $not
     * @return static
     */
    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        if (is_array($values)) {
            $values = array_map(fn ($value) => $this->castToColumn($column, $value), $values);
        }

        return parent::whereIn($column, $values, $boolean, $not);
    }

    /**
     * Add a "where between" clause, with the values in their column's type; a period is left to
     * Laravel. NOT BETWEEN on a float becomes two comparisons, as the server takes no float in it.
     *
     * @param  ExpressionContract|string  $column
     * @param  iterable<mixed>  $values
     * @param  string  $boolean
     * @param  bool  $not
     * @return static
     */
    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        if (! $values instanceof CarbonPeriod && ! $values instanceof DatePeriod) {
            $values = is_array($values) ? $values : iterator_to_array($values, false);
            $values = array_map(fn ($value) => $this->castToColumn($column, $value), Arr::flatten($values));
        }

        if ($not && is_array($values) && $this->columnType($column) === 'float') {
            return $this->where(fn (self $query) => $query->where($column, '<', $values[0])->orWhere($column, '>', $values[1]), boolean: $boolean);
        }

        return parent::whereBetween($column, $values, $boolean, $not);
    }

    /**
     * Add a "having" clause, with floats inlined as PDO quotes them. The parent gets only the given
     * arguments, so its two-argument shortcut still applies.
     *
     * @param  ExpressionContract|Closure|string  $column
     * @param  mixed  $operator
     * @param  mixed  $value
     * @param  string  $boolean
     * @return static
     */
    public function having($column, $operator = null, $value = null, $boolean = 'and')
    {
        return parent::having(...array_map(fn ($argument) => $this->inlineFloat($argument), func_get_args()));
    }

    /**
     * Add a "having between" clause, with floats inlined as in having(); a period is left to Laravel.
     *
     * @param  ExpressionContract|string  $column
     * @param  iterable<mixed>  $values
     * @param  string  $boolean
     * @param  bool  $not
     * @return static
     */
    public function havingBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        if (! $values instanceof CarbonPeriod && ! $values instanceof DatePeriod) {
            $values = is_array($values) ? $values : iterator_to_array($values, false);
            $values = array_map(fn ($value) => $this->inlineFloat($value), Arr::flatten($values));
        }

        return parent::havingBetween($column, $values, $boolean, $not);
    }

    /**
     * Insert rows, with the values in their columns' types.
     *
     * @param  array<mixed>  $values
     * @return bool
     */
    public function insert(array $values)
    {
        return parent::insert($this->castRows($values));
    }

    /**
     * Insert a row and get its id, with the values in their columns' types.
     *
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence
     * @return int
     */
    public function insertGetId(array $values, $sequence = null)
    {
        return parent::insertGetId($this->castRow($values), $sequence);
    }

    /**
     * Update documents, with the values in their columns' types.
     *
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function update(array $values)
    {
        $this->requireWhere();

        return parent::update($this->castRow($values));
    }

    /**
     * Delete documents.
     *
     * @param  mixed  $id
     * @return int
     */
    public function delete($id = null)
    {
        if ($id === null) {
            $this->requireWhere();
        }

        return parent::delete($id);
    }

    /**
     * Manticore's UPDATE has no LIMIT, so this updates every document that matches, where
     * Laravel stops at the first.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     * @return bool
     */
    public function updateOrInsert(array $attributes, array|callable $values = [])
    {
        $exists = $this->where($attributes)->exists();

        if ($values instanceof Closure) {
            $values = $values($exists);
        }

        if (! $exists) {
            return $this->insert(array_merge($attributes, $values));
        }

        return empty($values) || $this->update($values);
    }

    /**
     * UPDATE and DELETE need a WHERE on Manticore, so a query meant for every document gets one
     * that matches them all. A UUID id only takes = and !=, so it is compared with a new UUID.
     *
     * @return void
     */
    protected function requireWhere(): void
    {
        if (empty($this->wheres)) {
            $this->columnType('id') === 'uuid'
                ? $this->where('id', '!=', (string) Str::uuid())
                : $this->where('id', '>', 0);
        }
    }

    /**
     * Put a value in its column's type, as Manticore does not convert reliably (ServerLimitsTest):
     * a string column gets a bool as 1 or 0, and a float is inlined, safe once cast, as PDO quotes it.
     *
     * @param  mixed  $column
     * @param  mixed  $value
     * @return mixed
     */
    protected function castToColumn(mixed $column, mixed $value): mixed
    {
        if (is_bool($value)) {
            return $this->columnType($column) === 'string' ? (string) (int) $value : $value;
        }

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return $value;
        }

        $type = $this->columnType($column);

        return match (true) {
            $type === 'string' => (string) $value,
            is_float($value), $type === 'float' && is_numeric($value) => new Expression(var_export((float) $value, true)),
            $type === 'timestamp' && is_string($value) => $this->timestampFrom($value),
            in_array($type, ['uint', 'bigint', 'bool'], true) && filter_var($value, FILTER_VALIDATE_INT) !== false => (int) $value,
            default => $value,
        };
    }

    /**
     * A float written into the SQL, as PDO binds it quoted; any other value as given.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function inlineFloat(mixed $value): mixed
    {
        return is_float($value) ? new Expression(var_export($value, true)) : $value;
    }

    /**
     * A Unix integer from a date string or a number in a string. Anything else is left for
     * the server to reject.
     *
     * @param  string  $value
     * @return int|string
     */
    protected function timestampFrom(string $value): int|string
    {
        if (filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }

        $time = strtotime($value);

        return $time === false ? $value : $time;
    }

    /**
     * The type of a column of this query's table, if it can be known.
     *
     * @param  mixed  $column
     * @return string|null
     */
    public function columnType(mixed $column): ?string
    {
        if (! is_string($column) || ! is_string($this->from)) {
            return null;
        }

        $names = preg_split('/\s+as\s+/i', $this->from);

        if (! empty($this->joins) && preg_match('/^([\w\x80-\xff]+)\.([\w\x80-\xff]+)$/', $column, $qualified)) {
            return $this->connection->columnTypes($qualified[1])[$qualified[2]] ?? null;
        }

        return $this->connection->columnTypes($names[0])[Str::after($column, last($names).'.')] ?? null;
    }

    /**
     * Put one row in its columns' types: a null becomes the column's empty value, as there is no NULL
     * to write, and a list goes out as a tuple, as does the "a,b" form it reads back as.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function castRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if ($value === null) {
                $row[$column] = $this->emptyValue($column);
            } elseif ((is_array($value) || is_string($value)) && $this->columnType($column) === 'float_vector_array') {
                $row[$column] = VectorArray::literal($value, $column);
            } elseif (is_array($value) || (is_string($value) && $this->isListColumn($column))) {
                $row[$column] = $this->isListColumn($column) ? $this->formatTuple($value, $this->columnType($column), $column) : $value;
            } else {
                $row[$column] = $this->castForWrite($column, $value);
            }
        }

        return $row;
    }

    /**
     * Cast a value for writing, as Manticore silently stores garbage instead (ServerLimitsTest):
     * a decimal rounds, as in MySQL; a word, invalid JSON, or INF or NAN for an integer are refused.
     *
     * @param  string  $column
     * @param  mixed  $value
     * @return mixed
     *
     * @throws InvalidArgumentException
     */
    protected function castForWrite(string $column, mixed $value): mixed
    {
        $type = $this->columnType($column);

        $isInteger = in_array($type, ['uint', 'bigint', 'bool', 'timestamp'], true);

        if ($isInteger
            && is_numeric($value)
            && (is_float($value) || filter_var($value, FILTER_VALIDATE_INT) === false)
            && abs((float) $value) < PHP_INT_MAX) {
            $value = (int) round((float) $value);
        }

        $isInvalid = $isInteger && is_float($value);

        if (! $isInvalid) {
            $value = $this->castToColumn($column, $value);

            $isInvalid = is_string($value) && match ($type) {
                'uint', 'bigint', 'float', 'bool', 'timestamp' => true,
                'json' => $value !== '' && json_decode($value) === null && json_last_error() !== JSON_ERROR_NONE,
                default => false,
            };
        }

        if ($isInvalid) {
            throw new InvalidArgumentException("Column [{$column}] is of type {$type}, so it cannot store [{$value}].");
        }

        return $value;
    }

    /**
     * Whether a column holds a list of values.
     *
     * @param  string  $column
     * @return bool
     */
    protected function isListColumn(string $column): bool
    {
        return in_array($this->columnType($column), ['mva', 'mva64', 'float_vector'], true);
    }

    /**
     * The value of a column that has none.
     *
     * @param  string  $column
     * @return mixed
     */
    protected function emptyValue(string $column): mixed
    {
        return match ($this->columnType($column)) {
            'uint', 'bigint', 'float', 'bool', 'timestamp' => 0,
            'string', 'text', 'json' => '',
            'mva', 'mva64', 'float_vector' => new Expression('()'),
            'float_vector_array' => new Expression('[]'),
            default => null,
        };
    }

    /**
     * Put a row, or a list of rows, in their columns' types. Once cast, a row's lists are literals,
     * and Laravel reads it as one row.
     *
     * @param  array<mixed>  $rows
     * @return array<mixed>
     */
    protected function castRows(array $rows): array
    {
        return $this->isBatch($rows) ? array_map([$this, 'castRow'], $rows) : $this->castRow($rows);
    }

    /**
     * Whether every value is a row, under any keys, and so the values are not one row. A row may open
     * with a list, such as a vector, so the first value cannot tell, as it does in Laravel.
     *
     * @param  array<mixed>  $values
     * @return bool
     */
    protected function isBatch(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (! is_array($value) || $this->isColumnValue((string) $key, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an array is a column's value and not a row: it has no column names, or the shape of the
     * column its key names, since a vector may be labeled with anything, even a column's name.
     *
     * @param  string  $key
     * @param  array<mixed>  $value
     * @return bool
     */
    protected function isColumnValue(string $key, array $value): bool
    {
        return array_filter(array_keys($value), 'is_string') === [] || match ($this->columnType($key)) {
            'mva', 'mva64', 'float_vector' => VectorArray::isFlatList($value),
            'float_vector_array' => VectorArray::isListOfVectors($value),
            default => false,
        };
    }

    /**
     * Run upsert() as a REPLACE, as there is no ON DUPLICATE KEY (ServerLimitsTest). It rewrites the
     * whole document by id, so it must be keyed by id and write every column.
     *
     * @param  array<mixed>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     * @return int
     *
     * @throws LogicException
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if (empty($values)) {
            return 0;
        }

        $rows = $this->isBatch($values) ? $values : [$values];
        $columns = array_keys(reset($rows));

        if ((array) $uniqueBy !== ['id'] || array_diff($columns, $update ?? $columns, ['id']) !== []) {
            throw new LogicException(
                'Manticore can only run upsert() as a REPLACE, keyed by id and writing every column. '
                .'To change some columns, use update(), or replaceWhereId() for one document.'
            );
        }

        $this->replace($rows);

        return count($rows);
    }

    /**
     * Manticore's UPDATE takes values, not expressions, so this could only be a read and a write,
     * which would lose increments made in between. ServerLimitsTest shows it.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     * @return int
     *
     * @throws LogicException
     */
    public function incrementEach(array $columns, array $extra = [])
    {
        throw new LogicException('Manticore has no atomic increment(): its UPDATE takes values, not expressions. Read the value and write the new one with update().');
    }

    /**
     * Always throws, for the reason in incrementEach().
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     * @return int
     *
     * @throws LogicException
     */
    public function decrementEach(array $columns, array $extra = [])
    {
        throw new LogicException('Manticore has no atomic decrement(): its UPDATE takes values, not expressions. Read the value and write the new one with update().');
    }

    /**
     * Run the select and read its facets, which come back as extra result sets. Each facet is
     * named by its alias or its field, and holds the field and a count(*).
     *
     * @param  array<int, ExpressionContract|string>  $columns
     * @return array{rows: Collection, facets: array<string, Collection>}
     */
    public function getWithFacets(array $columns = ['*']): array
    {
        $query = clone $this;
        $query->columns ??= $columns;

        $names = array_map(
            static fn (string $facet) => preg_match('/\s+as\s+([A-Za-z_\x80-\xff][\w\x80-\xff]*)/i', $facet, $alias)
                ? $alias[1]
                : preg_split('/\s+/', trim($facet))[0],
            $this->options['__facets'] ?? []
        );

        if (! $query->resolveKnnDocumentIds()) {
            return ['rows' => collect(), 'facets' => array_combine($names, array_map(static fn () => collect(), $names))];
        }

        $sets = $this->connection->selectResultSets($query->toSql(), $query->getBindings());

        $rows = collect($this->processor->processSelect($query, array_shift($sets)));

        return ['rows' => $rows, 'facets' => array_combine($names, array_map('collect', $sets))];
    }

    /**
     * Set a single Manticore query OPTION.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return static
     */
    public function option(string $key, mixed $value): static
    {
        $this->options[$key] = $value;

        return $this;
    }

    /**
     * Shortcut for the max_matches OPTION.
     *
     * @param  int  $value
     * @return static
     */
    public function maxMatches(int $value): static
    {
        return $this->option('max_matches', $value);
    }

    /**
     * Add a knn() predicate on a vector, inlined as floats since the server takes no quoted ones, or
     * on a document id, which is left out of the results. $k is not a limit: set one with limit().
     *
     * @param  string  $column
     * @param  array<int, int|float>|int|string  $vector
     * @param  int  $k
     * @param  int|array<string, mixed>|null  $ef
     * @param  string  $boolean
     * @return static
     */
    public function knn(string $column, array|int|string $vector, int $k = 10, int|array|null $ef = null, string $boolean = 'and'): static
    {
        if (! is_array($vector) && $this->columnType($column) === 'float_vector_array') {
            throw new LogicException("Manticore cannot run knn() by document id on the float_vector_array column [{$column}], as ServerLimitsTest shows. Pass one of the document's vectors instead.");
        }

        $this->wheres[] = [
            'type' => 'Knn',
            'column' => $column,
            'vector' => is_array($vector)
                ? array_map(static fn ($value) => (float) $value, array_values(VectorArray::requireFlatList($vector, $column)))
                : $vector,
            'k' => $k,
            'options' => is_int($ef) ? ['ef' => $ef] : (array) $ef,
            'boolean' => $boolean,
        ];

        if (! is_array($vector) && is_int($id = DocumentId::normalize($vector))) {
            $this->where('id', '!=', $id);
        }

        return $this;
    }

    /**
     * Add a knn() search by text, bound and embedded by the column's model, so the column needs
     * auto-embeddings (model_name). In knn() a string is a document id instead.
     *
     * @see https://manual.manticoresearch.com/Searching/KNN
     *
     * @param  string  $column
     * @param  string  $text
     * @param  int  $k
     * @param  int|array<string, mixed>|null  $ef
     * @param  string  $boolean
     * @return static
     */
    public function knnText(string $column, string $text, int $k = 10, int|array|null $ef = null, string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'type' => 'KnnText',
            'column' => $column,
            'k' => $k,
            'options' => is_int($ef) ? ['ef' => $ef] : (array) $ef,
            'boolean' => $boolean,
        ];

        $this->addBinding($text, 'where');

        return $this;
    }

    /**
     * Add a HIGHLIGHT() column for every field, or $field, from the statement's MATCH(). $options
     * are Manticore's highlight settings, such as ['before_match' => '<b>'].
     *
     * @param  string|null  $field
     * @param  array<string, mixed>  $options
     * @param  string  $alias
     * @return static
     */
    public function highlight(?string $field = null, array $options = [], string $alias = 'highlight'): static
    {
        if (is_null($this->columns)) {
            $this->columns = ['*'];
        }

        $this->columns[] = new Expression(
            $this->grammar->compileHighlight($field, $options).' as '.$this->grammar->wrap($alias)
        );

        return $this;
    }

    /**
     * Add a FACET clause, read with getWithFacets(). Names go out unquoted, so only plain ones and
     * JSON paths pass: give anything richer as DB::raw(), with its alias written inside.
     *
     * @param  ExpressionContract|string  $field
     * @param  string|null  $alias
     * @return static
     *
     * @throws InvalidArgumentException
     */
    public function facet(string|ExpressionContract $field, ?string $alias = null): static
    {
        if ($field instanceof ExpressionContract) {
            if ($alias !== null && $alias !== '') {
                throw new InvalidArgumentException('Write the alias of a raw facet inside it, right after the field.');
            }

            $field = (string) $field->getValue($this->grammar);
        } elseif (! preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*(\.[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/', $field)) {
            throw new InvalidArgumentException("Invalid facet field [{$field}]. Pass DB::raw() for a facet expression.");
        }

        if ($alias !== null && $alias !== '' && ! preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $alias)) {
            throw new InvalidArgumentException("Invalid facet alias [{$alias}].");
        }

        $this->options['__facets'][] = $alias ? "{$field} AS {$alias}" : $field;

        return $this;
    }

    /**
     * REPLACE whole documents, one row or a list as in insert(). It is how full-text fields change,
     * since Manticore's UPDATE only touches attributes.
     *
     * @param  array<string, mixed>|array<int, array<string, mixed>>  $values
     * @return bool
     */
    public function replace(array $values): bool
    {
        if (empty($values)) {
            return true;
        }

        $values = $this->castRows($values);

        if (! is_array(reset($values))) {
            $values = [$values];
        } else {
            foreach ($values as $key => $value) {
                ksort($value);
                $values[$key] = $value;
            }
        }

        $this->applyBeforeQueryCallbacks();

        return $this->connection->insert(
            $this->grammar->compileReplace($this, $values),
            $this->cleanBindings(Arr::flatten($values, 1))
        );
    }

    /**
     * Partial REPLACE of one document by id, creating it if missing. What Buddy cannot parse, and a
     * table with auto-embeddings (Buddy keeps the old vector), is merged here instead, not atomically.
     *
     * @param  int|string  $id
     * @param  array<string, mixed>  $values
     * @return bool
     *
     * @throws InvalidArgumentException
     */
    public function replaceWhereId(int|string $id, array $values): bool
    {
        $id = DocumentId::normalize($id);

        if (empty($values)) {
            return true;
        }

        $this->applyBeforeQueryCallbacks();

        $values = $this->castRow($values);

        if ($this->hasAutoEmbeddedColumns()) {
            return $this->replaceMergingDocument($id, $values);
        }

        $bindings = $this->cleanBindings($values);
        $bindings[] = $id;

        try {
            return $this->connection->insert(
                $this->grammar->compileReplaceSet($this, $values),
                $bindings
            );
        } catch (QueryException $e) {
            if (! str_contains($e->getMessage(), 'P01: syntax error')) {
                throw $e;
            }
        }

        return $this->replaceMergingDocument($id, $values);
    }

    /**
     * Read the document, overlay the fields and REPLACE it whole, as Buddy does. It reads SELECT *:
     * before Manticore 29.2.5 a named text column of a UUID table comes back empty.
     *
     * @param  int|string  $id
     * @param  array<string, mixed>  $values
     * @return bool
     *
     * @throws RuntimeException
     */
    protected function replaceMergingDocument(int|string $id, array $values): bool
    {
        $table = $this->connection->getTablePrefix().$this->from;

        foreach ($this->connection->select('DESC `'.$table.'`') as $field) {
            if ($field->Type === 'text' && ! str_contains($field->Properties, 'stored')) {
                throw new RuntimeException(
                    "Cannot partially replace a document in [{$table}]: text field [{$field->Field}] is not stored."
                );
            }
        }

        $document = (array) $this->newQuery()->from($this->from)->where('id', $id)->first();

        foreach ($this->autoEmbeddedColumns($table) as $column) {
            unset($document[$column]);
        }

        return $this->newQuery()->from($this->from)->replace(array_merge($document, $values, ['id' => $id]));
    }

    /**
     * Whether the server fills a vector column of the table. Only a table with a vector column
     * pays for the SHOW CREATE TABLE.
     *
     * @return bool
     */
    protected function hasAutoEmbeddedColumns(): bool
    {
        if (! is_string($this->from)) {
            return false;
        }

        $vectors = array_intersect($this->connection->columnTypes($this->from), ['float_vector', 'float_vector_array']);

        return $vectors !== [] && $this->autoEmbeddedColumns($this->connection->getTablePrefix().$this->from) !== [];
    }

    /**
     * Vector columns the server fills from another field. They must stay out of a REPLACE,
     * since Manticore refuses a value for them and regenerates them from the new text.
     *
     * @param  string  $table
     * @return array<int, string>
     */
    protected function autoEmbeddedColumns(string $table): array
    {
        $definition = (array) ($this->connection->select('SHOW CREATE TABLE `'.$table.'`')[0] ?? []);

        preg_match_all(
            '/^\s*`?([\w\x80-\xff]+)`?\s+float_vector(?:_array)?\b.*\bmodel_name\s*=/im',
            $definition['Create Table'] ?? '',
            $matches
        );

        return $matches[1];
    }

    /**
     * A list as a tuple literal. Every part is cast to a number, so inlining it is safe, and a list
     * inside it is refused rather than cast to 1.
     *
     * @param  array<int, mixed>|string  $value
     * @param  string  $type
     * @param  string  $column
     * @return Expression
     *
     * @throws InvalidArgumentException
     */
    protected function formatTuple(array|string $value, string $type, string $column): Expression
    {
        $parts = is_array($value) ? VectorArray::requireFlatList($value, $column) : array_filter(explode(',', $value), static fn (string $part) => $part !== '');

        return new Expression('('.implode(', ', array_map(
            static fn ($part) => $type === 'float_vector' ? var_export((float) $part, true) : (string) (int) $part,
            $parts
        )).')');
    }

    /**
     * Keyset paging for chunkById() and lazyById(). Recent Laravel versions start it with
     * `id is not null`, which Manticore rejects; an id is never null, so it is left out.
     *
     * @param  int  $perPage
     * @param  int|string|null  $lastId
     * @param  string  $column
     * @return static
     */
    public function forPageAfterId($perPage = 15, $lastId = 0, $column = 'id')
    {
        $this->orders = $this->removeExistingOrdersFor($column);

        if (! is_null($lastId)) {
            $this->where($column, '>', $lastId);
        }

        return $this->orderBy($column, 'asc')->limit($perPage);
    }

    /**
     * Same as forPageAfterId(), walking the ids downwards.
     *
     * @param  int  $perPage
     * @param  int|string|null  $lastId
     * @param  string  $column
     * @return static
     */
    public function forPageBeforeId($perPage = 15, $lastId = 0, $column = 'id')
    {
        $this->orders = $this->removeExistingOrdersFor($column);

        if (! is_null($lastId)) {
            $this->where($column, '<', $lastId);
        }

        return $this->orderBy($column, 'desc')->limit($perPage);
    }

    /**
     * Run the select; a knn() by id runs on a copy with that document's vector, as the server has none
     * by UUID, and Buddy, by a numeric id, gets limit and facets wrong (ServerLimitsTest).
     *
     * @return array<mixed>
     */
    protected function runSelect()
    {
        if (! $this->hasKnnById()) {
            return parent::runSelect();
        }

        $query = clone $this;

        return $query->resolveKnnDocumentIds() ? $query->runSelect() : [];
    }

    /**
     * Manticore has no SELECT EXISTS(...), so fetch a single row instead.
     *
     * @return bool
     */
    public function exists()
    {
        return (clone $this)->limit(1)->get()->isNotEmpty();
    }

    /**
     * Get a lazy collection for the given query, as runSelect() does for a knn() by document id.
     *
     * @return LazyCollection
     */
    public function cursor()
    {
        if ($this->hasKnnById()) {
            $query = clone $this;

            return $query->resolveKnnDocumentIds() ? $query->cursor() : LazyCollection::empty();
        }

        if (! empty($this->joins)) {
            return parent::cursor()->map(fn ($row) => $this->processor->processSelect($this, [$row])[0]);
        }

        return parent::cursor();
    }

    /**
     * Count the rows. Manticore's COUNT(*) on a LEFT JOIN counts the documents of the left table,
     * not the joined rows, so those are counted one by one, ignoring limit and offset.
     *
     * @param  mixed  $columns
     * @return int
     */
    public function count($columns = '*')
    {
        $countsRows = $columns === '*' ? ! is_array($this->distinct) : ! $this->distinct;

        return $this->hasLeftJoin() && $countsRows
            ? $this->everyRow($this->cloneWithout(['limit', 'offset', 'distinct']))->get()->count()
            : parent::count($columns);
    }

    /**
     * Manticore's outer select takes no aggregate, so a grouped query is counted by its rows, as
     * is a LEFT JOIN, for the reason in count().
     *
     * @see https://manual.manticoresearch.com/Searching/Sub-selects
     *
     * @param  array<int, ExpressionContract|string>  $columns
     * @return array<mixed>
     */
    protected function runPaginationCountQuery($columns = ['*'])
    {
        if (! $this->groups && ! $this->havings && ! $this->hasLeftJoin()) {
            return parent::runPaginationCountQuery($columns);
        }

        $rows = $this->everyRow($this->cloneWithout(['limit', 'offset']))->get();

        return [(object) ['aggregate' => $rows->count()]];
    }

    /**
     * The total paginate() shows, capped by a max_matches set by hand: it caps the rows a select
     * returns but not COUNT(*), so the last pages would come back empty.
     *
     * @param  array<int, ExpressionContract|string>  $columns
     * @return int
     */
    public function getCountForPagination($columns = ['*'])
    {
        $total = parent::getCountForPagination($columns);
        $cap = $this->options['max_matches'] ?? null;

        return is_int($cap) || (is_string($cap) && ctype_digit($cap)) ? min($total, (int) $cap) : $total;
    }

    /**
     * A query that counts rows one by one reads all of them, so the default_limit of the
     * connection, meant for the rows a caller reads, must not cut it short. Pass it without a limit.
     *
     * @param  self  $query
     * @return self
     */
    protected function everyRow(self $query): self
    {
        return $query->limit(ManticoreQueryGrammar::UNLIMITED);
    }

    /**
     * Whether the query has a LEFT JOIN.
     *
     * @return bool
     */
    protected function hasLeftJoin(): bool
    {
        foreach ((array) $this->joins as $join) {
            if ($join->type === 'left') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a knn() points at a document by its id.
     *
     * @return bool
     */
    protected function hasKnnById(): bool
    {
        foreach ($this->wheres as $where) {
            if ($where['type'] === 'Knn' && ! is_array($where['vector'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Swap each knn() by id for the vector of that document, and leave the document out of
     * the results, as knn() already does for a numeric id.
     *
     * @return bool False when a document does not exist or has no vector.
     */
    protected function resolveKnnDocumentIds(): bool
    {
        foreach ($this->wheres as $index => $where) {
            if ($where['type'] !== 'Knn' || is_array($where['vector'])) {
                continue;
            }

            $id = DocumentId::normalize($where['vector']);

            $vector = $this->newQuery()->from($this->from)->where('id', $id)->value($where['column']);

            if ($vector === null || $vector === '') {
                return false;
            }

            $this->wheres[$index]['vector'] = array_map('floatval', explode(',', $vector));

            if (is_string($id)) {
                $this->where('id', '!=', $id);
            }
        }

        return true;
    }
}
