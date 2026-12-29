<?php

namespace ManticoreEloquent\Concerns;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use ManticoreEloquent\Database\ManticoreConnection;

trait HasManticore
{
    /**
     * Query this model through Manticore on demand, leaving its normal connection alone.
     * Honors a searchableAs() method to pick the index name.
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
     * A timestamp column holds a Unix integer, so that is what a date attribute stores while
     * the model is on Manticore. Reading it back needs nothing extra, since Eloquent already
     * takes an integer as a date. Any other connection keeps its own format.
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
     * Whether a value read from Manticore means there is none for this attribute.
     */
    protected function holdsNoValue(string $key, mixed $value): bool
    {
        // An int backed enum with no case for 0 could not read it.
        if ($value === 0 && $this->isEnumCastable($key)) {
            $enum = $this->getCasts()[$key];

            return is_subclass_of($enum, BackedEnum::class) && $enum::tryFrom(0) === null;
        }

        if (in_array($value, [0, '0'], true)) {
            return $this->isDateAttribute($key) || $this->isDateCastableWithCustomFormat($key);
        }

        return $value === '' && ($this->isEnumCastable($key) || $this->isEncryptedCastable($key));
    }
}
