<?php

namespace ManticoreEloquent\Concerns;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Support\Str;
use ManticoreEloquent\Database\ManticoreConnection;

trait HasManticore
{
    /**
     * Query this model through Manticore on demand, leaving its normal connection alone.
     * Honors a searchableAs() method to pick the index name.
     *
     * @return EloquentBuilder
     */
    public static function manticore(): EloquentBuilder
    {
        $connection = (string) config('manticore-eloquent.connection', 'manticore');

        $instance = new static;
        $instance->setConnection($connection);

        if (method_exists($instance, 'searchableAs')) {
            $index = $instance->searchableAs();
            $instance->setTable(is_array($index) ? implode(',', $index) : (string) $index);
        }

        return $instance->newQuery();
    }

    /**
     * A date attribute on Manticore stores the Unix integer a timestamp column holds, which
     * Eloquent already reads back as a date. Any other connection keeps its own format.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public function fromDateTime($value)
    {
        return $this->getConnection() instanceof ManticoreConnection && ! empty($value)
            ? $this->asDateTime($value)->getTimestamp()
            : parent::fromDateTime($value);
    }

    /**
     * A document without a value holds its type's empty value, which is what null means on Manticore.
     * A date would read it as 1970, and an enum or an encrypted value could not read it at all.
     *
     * @param  array|object  $attributes
     * @param  string|null  $connection
     * @return static
     */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $attributes = (array) $attributes;

        if ($this->getConnection() instanceof ManticoreConnection) {
            foreach ($attributes as $key => $value) {
                if ($this->holdsNoValue($key, $value)) {
                    $attributes[$key] = null;
                }
            }
        }

        return parent::newFromBuilder($attributes, $connection);
    }

    /**
     * Whether a value read from Manticore means this attribute has none. A 0 is a real value
     * for an int backed enum that has a case for it.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return bool
     */
    protected function holdsNoValue(string $key, mixed $value): bool
    {
        if ($value === 0 && $this->isEnumCastable($key)) {
            $enum = $this->getCasts()[$key];

            return is_subclass_of($enum, BackedEnum::class) && $enum::tryFrom(0) === null;
        }

        if (in_array($value, [0, '0'], true)) {
            return $this->isDateAttribute($key) || $this->isDateCastableWithCustomFormat($key);
        }

        return $value === '' && ($this->isEnumCastable($key) || $this->isEncryptedCastable($key) || in_array(
            Str::before((string) ($this->getCasts()[$key] ?? ''), ':'),
            [AsEncryptedCollection::class, AsEncryptedArrayObject::class],
            true
        ));
    }
}
