<?php

namespace ManticoreEloquent\Database\Query;

use Illuminate\Database\Query\Expression;
use InvalidArgumentException;

final class VectorArray
{
    /**
     * The inlined literal of a list of vectors, or of its read-back form. The server refuses it
     * quoted, and inlining is safe since every component is cast to a float.
     *
     * @see https://manual.manticoresearch.com/Creating_a_table/Data_types#Float-vector-array
     *
     * @param  array<int, mixed>|string  $value
     * @param  string  $column
     * @return Expression
     *
     * @throws InvalidArgumentException
     */
    public static function literal(array|string $value, string $column): Expression
    {
        $vectors = is_string($value) ? self::parse($value) : $value;

        if ($vectors === null || ! self::isListOfVectors($vectors)) {
            throw new InvalidArgumentException("Column [{$column}] is of type float_vector_array, so it takes a list of vectors, such as [[0.1, 0.2], [0.3, 0.4]].");
        }

        return new Expression('['.implode(', ', array_map(
            static fn (array $vector) => '['.implode(', ', array_map(static fn ($component) => var_export((float) $component, true), $vector)).']',
            $vectors
        )).']');
    }

    /**
     * Whether a value is an array of scalars, as a vector or a multi-value attribute is. A nested
     * array or object would be cast to 1, so it is not one.
     *
     * @param  mixed  $value
     * @return bool
     */
    public static function isFlatList(mixed $value): bool
    {
        return is_array($value) && array_filter($value, static fn ($part) => is_array($part) || is_object($part)) === [];
    }

    /**
     * Whether every value of an array is a vector.
     *
     * @param  array<int|string, mixed>  $value
     * @return bool
     */
    public static function isListOfVectors(array $value): bool
    {
        return array_filter($value, static fn ($vector) => ! self::isFlatList($vector)) === [];
    }

    /**
     * The list, when it is a flat one.
     *
     * @param  array<int|string, mixed>  $list
     * @param  string  $column
     * @return array<int|string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function requireFlatList(array $list, string $column): array
    {
        if (! self::isFlatList($list)) {
            throw new InvalidArgumentException("Column [{$column}] takes a list of numbers, such as [0.1, 0.2], not a list inside it.");
        }

        return $list;
    }

    /**
     * Decode the JSON array the server reads back, or null when it is not one. A JSON object stays
     * an object, so literal() rejects it rather than dropping its keys.
     *
     * @param  string  $value
     * @return array<int, mixed>|null
     */
    public static function parse(string $value): ?array
    {
        if (trim($value) === '') {
            return [];
        }

        $vectors = json_decode($value);

        return is_array($vectors) ? $vectors : null;
    }
}
