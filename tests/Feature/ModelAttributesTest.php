<?php

use Illuminate\Database\Eloquent\Attributes\Connection;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use ManticoreEloquent\Attributes\SearchableAs;
use ManticoreEloquent\Concerns\HasManticore;
use ManticoreEloquent\Eloquent\ManticoreModel;

#[SearchableAs('companies_attribute')]
class AttributeCompany extends Model
{
    use HasManticore;

    protected $table = 'companies';
}

#[SearchableAs(['companies_one', 'companies_two'])]
class AttributeListCompany extends Model
{
    use HasManticore;
}

class AttributeInheritingCompany extends AttributeCompany {}

class AttributeMethodChildCompany extends AttributeCompany
{
    public function searchableAs(): string
    {
        return 'child_method';
    }
}

/**
 * Stands in for Laravel Scout's Searchable trait, which always brings a searchableAs().
 */
trait FakeScoutSearchable
{
    public function searchableAs(): string
    {
        return 'from_scout';
    }
}

#[SearchableAs('from_attribute')]
class AttributeScoutCompany extends Model
{
    use FakeScoutSearchable, HasManticore;
}

class MethodParentCompany extends Model
{
    use HasManticore;

    public function searchableAs(): string
    {
        return 'parent_method';
    }
}

#[SearchableAs('child_attribute')]
class AttributeChildOfMethodCompany extends MethodParentCompany {}

class PrefixedTableCompany extends Model
{
    use HasManticore;

    protected $table = 'companies';

    public function getTable()
    {
        return 'tenant_'.parent::getTable();
    }
}

enum AttributeConnectionName: string
{
    case Search = 'search_from_enum';
}

#[Table('attribute_articles_rt', keyType: 'string', incrementing: false)]
class TableAttributeArticle extends ManticoreModel {}

#[Connection('search_from_string')]
class StringConnectionArticle extends ManticoreModel {}

#[Connection(AttributeConnectionName::Search)]
class EnumConnectionArticle extends ManticoreModel {}

it('picks the index from the SearchableAs attribute', function (string $model, string $index) {
    expect($model::manticore()->getModel()->getTable())->toBe($index);
})->with([
    'one index' => [AttributeCompany::class, 'companies_attribute'],
    'a list of indexes' => [AttributeListCompany::class, 'companies_one,companies_two'],
    'inherited from the parent' => [AttributeInheritingCompany::class, 'companies_attribute'],
    'over a trait method on the same class' => [AttributeScoutCompany::class, 'from_attribute'],
    'child method over the parent attribute' => [AttributeMethodChildCompany::class, 'child_method'],
    'child attribute over the parent method' => [AttributeChildOfMethodCompany::class, 'child_attribute'],
]);

it('leaves the table alone when no index is named', function () {
    expect(PrefixedTableCompany::manticore()->toBase()->from)->toBe('tenant_companies');
});

it('reads the Table attribute on a ManticoreModel', function () {
    $model = new TableAttributeArticle;

    expect($model->getTable())->toBe('attribute_articles_rt')
        ->and($model->getKeyType())->toBe('string')
        ->and($model->getIncrementing())->toBeFalse();
})->skip(fn () => ! class_exists(Table::class), 'Model attributes need Laravel 13.');

it('reads the Connection attribute on a ManticoreModel as a string', function (string $model, string $connection) {
    expect((new $model)->getConnectionName())->toBe($connection);
})->with([
    'a string' => [StringConnectionArticle::class, 'search_from_string'],
    'an enum' => [EnumConnectionArticle::class, 'search_from_enum'],
])->skip(fn () => ! class_exists(Connection::class), 'Model attributes need Laravel 13.');
