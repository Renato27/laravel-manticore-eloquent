<?php

namespace ManticoreEloquent\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class SearchableAs
{
    /**
     * Names the index, or indexes, that manticore() queries for the model.
     *
     * @param  string|array<int, string>  $index
     */
    public function __construct(public readonly string|array $index) {}
}
