# Migrations

Manticore real-time indexes are created with standard Laravel migrations. The schema
grammar maps Laravel column types to Manticore types and adds helpers for Manticore-only
types (`mva`, `mva64`, `floatVector`, `floatVectorArray`).

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::connection('manticore')->create('articles_rt', function (Blueprint $table) {
            // `id` is implicit in Manticore — no need to declare it.
            $table->text('body');                       // text  (full-text indexed)
            $table->string('title');                    // string attribute
            $table->integer('views');                   // integer
            $table->bigInteger('author_id');            // bigint
            $table->float('score');                     // float
            $table->boolean('published');               // bool
            $table->json('meta');                       // json
            $table->timestamps();                       // created_at, updated_at (timestamp)
            $table->mva('tag_ids');                     // multi  (uint set)
            $table->mva64('big_ids');                   // multi64
            $table->floatVector('embedding', dims: 384); // float_vector for KNN
            $table->text('summary')->indexed()->stored();// spell out text options

            // Table-level Manticore options (trailing key='value' on CREATE TABLE)
            $table->minInfixLen(2);                       // infix search
            $table->morphology('stem_en');                // or ->manticoreOptions([...])
            // $table->engine = 'columnar';
        });
    }

    public function down(): void
    {
        Schema::connection('manticore')->dropIfExists('articles_rt');
    }
};
```

To use UUIDs as document ids, declare the id with `$table->uuid('id')`. See
[UUID document ids](uuid-document-ids.md).

## Type mapping

| Laravel | Manticore |
|---|---|
| `string`, `char`, `ulid`, `enum`, `set`, `ipAddress`, `macAddress`, `time`, `timeTz` | `string` |
| `text`, `tinyText`, `mediumText`, `longText` | `text` |
| `integer`, `tinyInteger`, `smallInteger`, `mediumInteger`, `year`, and their unsigned forms | `integer` |
| `bigInteger`, `unsignedBigInteger`, `foreignId` | `bigint` |
| `float`, `double`, `decimal` | `float` |
| `boolean` | `bool` |
| `json`, `jsonb` | `json` |
| `timestamp`, `timestampTz`, `dateTime`, `dateTimeTz`, `date`, `softDeletes` | `timestamp` |
| `mva` | `multi` |
| `mva64` | `multi64` |
| `floatVector` | `float_vector` |
| `floatVectorArray` | `float_vector_array` |
| `uuid` (only on `id`) | `uuid` |

A `timestamp` column holds a Unix integer. See [Known limits](known-limits.md) for what that
means when you write one. A type with no equivalent, such as `binary`, throws a `LogicException`
naming the column. Manticore's [`float` is 32-bit](https://manual.manticoresearch.com/Creating_a_table/Data_types),
so `double` and `decimal` lose precision. For exact values the manual recommends scaled integers in a
`bigint`.

[`ALTER`](https://manual.manticoresearch.com/Updating_table_schema_and_settings) adds and drops columns,
and renames tables with `Schema::rename()`. `renameColumn()` fails with the server's error.

Text columns accept `->indexed()`/`->stored()`, and tables accept `minInfixLen()`,
`morphology()` and the generic `manticoreOptions([...])`.

## Changing columns

`change()` widens `integer` to `bigInteger`, and changes the model options of a column with
[auto embeddings](vector-search.md#changing-the-model-options). Any other `change()` throws a
`LogicException`.

On a `floatVector` or `floatVectorArray`, pass only `knnOptions`. Leave `dims`, `knnType` and
`similarity` out, even if the column was created with them: they cannot change, so any value
but the defaults throws.

```php
Schema::connection('manticore')->table('articles_rt', function (Blueprint $table) {
    $table->floatVector('embedding', knnOptions: ['max_input_tokens' => 512])->change();
});
// → alter table `articles_rt` modify column `embedding` max_input_tokens='512'
```

Each option is its own statement, since the server takes one at a time, so a failure leaves the ones
before it applied. An option the server cannot change fails with its error.

## Names in other alphabets

On Manticore 29.9.0 or later, names of tables, columns and JSON keys can hold
[non-ASCII letters](https://manual.manticoresearch.com/Creating_a_table/Data_types#Table-and-field-name-syntax),
such as `цена` or `商品`. Manticore 28.6.6 refuses them. [Known limits](known-limits.md) lists what
does not work with them: ordering, and `update()` at a path in such a JSON column.

## Vector columns

`floatVector()` takes `dims`, `knnType` (default `hnsw`) and `similarity` (default `L2`,
e.g. `cosine`); any further column option goes in a trailing array, rendered as `key='value'`
— `hnsw_m`, `hnsw_ef_construction`, `quantization` (`8bit`, `1bit`, `1bitsimple`), and
anything else Manticore accepts there:

```php
$table->floatVector('content_vector', dims: 768, similarity: 'cosine', knnOptions: [
    'hnsw_m' => 16,
    'hnsw_ef_construction' => 200,
    'quantization' => '8bit',
]);
// → `content_vector` float_vector knn_type='hnsw' knn_dims='768' hnsw_similarity='cosine' hnsw_m='16' hnsw_ef_construction='200' quantization='8bit'
```

`floatVectorArray()` takes the same arguments, for a column of
[several vectors per document](vector-search.md#several-vectors-per-document) on Manticore 29.9.0
or later. With `knnType: null` the vectors are stored but not searchable, so the column takes no
options and `update()` works on it. Passing `dims`, `similarity` or `knnOptions` there throws an
`InvalidArgumentException`: the server would take them and drop them, a `model_name` too, so the column
would never embed, which the manual does not cover and `ServerLimitsTest` shows.

```php
$table->floatVectorArray('chunks', dims: 3);       // → `chunks` float_vector_array knn_type='hnsw' knn_dims='3' hnsw_similarity='L2'
$table->floatVectorArray('frames', knnType: null); // → `frames` float_vector_array
```
