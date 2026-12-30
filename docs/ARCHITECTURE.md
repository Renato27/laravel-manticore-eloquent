# Architecture & decisions

## Core idea

The requirement is "use Eloquent as usual, but pointed at Manticore instead of the
database". That is, by definition, a **Laravel database driver**. Since Manticore speaks
the **MySQL protocol** (port 9306) and the whole Eloquent/Query Builder stack is built on a
`Connection` + `Grammar` abstraction, the strategy is:

> implement a thin `Connection` + `Grammar` for Manticore and **inherit all of Eloquent**,
> instead of reimplementing it method by method.

The payoff: `where`, `find`, `create`, `update`, `delete`, `paginate`, `chunk`, `cursor`,
scopes, casts, model events, simple relations and migrations all come for free. We only write code
where Manticore's SQL differs from MySQL.

## Components

```
src/
├── ManticoreEloquentServiceProvider.php   — registers the driver, connection and schema macros
├── Attributes/SearchableAs.php            — names the index manticore() queries
├── Concerns/HasManticore.php              — trait: Model::manticore() gateway
├── Eloquent/ManticoreModel.php            — base model whose default connection is Manticore
└── Database/
    ├── ManticoreConnector.php             — PDO (MySQL) without the incompatible SETs; emulated prepares
    ├── ManticoreConnection.php            — MySqlConnection + its own grammar/schema/processor/query
    ├── Query/
    │   ├── ManticoreQueryBuilder.php      — match/knn/highlight/option/maxMatches/facet/replace
    │   ├── DocumentId.php                 — validates integer and UUID document ids
    │   ├── VectorArray.php                — float_vector_array literals, [[…], […]]
    │   ├── Grammars/ManticoreQueryGrammar.php  — MATCH(?), knn(), HIGHLIGHT(), OPTION, FACET, REPLACE, no lock
    │   └── Processors/ManticoreProcessor.php
    └── Schema/
        ├── ManticoreSchemaGrammar.php     — CREATE/ALTER/DROP TABLE with Manticore types
        └── ManticoreSchemaBuilder.php     — hasTable/getColumnListing via SHOW TABLES/DESC
```

## How the gateway works

`Model::manticore()` creates the instance, switches its connection to the registered one
(`manticore`), sets the table from `#[SearchableAs]` or `searchableAs()` (or `$table`) and returns `newQuery()` —
a standard Eloquent Builder. Because `Connection::query()` returns the
`ManticoreQueryBuilder`, the full-text helpers (`match`, `option`, etc.) are available in the
chain (the Eloquent Builder forwards unknown methods to the base query builder).

`ManticoreModel` is the "100% Manticore" alternative: the model's default connection is
already Manticore, so `Model::where(...)`, `create(...)`, etc. go straight there, without
`manticore()`.

## SQL differences handled

| Feature | MySQL | Manticore (this driver) |
|---|---|---|
| Full-text | `MATCH ... AGAINST` | `MATCH('expr')` as a single predicate, bound parameter |
| Vector search | — | `knn(col, k, (vector) [, ef])` predicate via `knn()` (floats inlined) |
| Vector search by text | — | `knn(col, k, ? [, ef])` via `knnText()`, the text bound for the server to embed |
| Several vectors per document | — | a `float_vector_array` value as an inlined `[[…], […]]` literal, which the server takes in no quoted form |
| Highlighting | — | `HIGHLIGHT([opts][, field])` select column via `highlight()` |
| Tuning | — | `OPTION k=v, …` clause (with automatic `max_matches` on deep paging) |
| No `LIMIT` | every row | 20 rows, so the grammar asks for all of them |
| Value types | converted | strict, so the builder sends each value in its column's type, read with `DESC` |
| `NULL` | a value | only on JSON, so null filters and writes use the empty value of the type |
| JSON path | `json_extract(...)` | `meta.a.b` |
| `DISTINCT` | a keyword | `GROUP BY` |
| Upsert | `ON DUPLICATE KEY` | `REPLACE INTO`, when keyed by id and writing every column |
| `UPDATE`/`DELETE` | `WHERE` optional | `WHERE` required, so one matching everything is added |
| Qualified names | `` `table`.`column` `` | `table.column`, and bare for the query's own table |
| Join rows | `column` | `table.column` for the joined table, which the processor renames |
| Sub-select | `(select ...) as alias` | `(select ...)`, with `*`, order and limit outside |
| Facets | — | `FACET field` clause, read with `getWithFacets()` |
| Full-doc write | optional `REPLACE` | `REPLACE INTO` exposed via `replace()` |
| Partial write | — | `REPLACE INTO … SET … WHERE id` via `replaceWhereId()` |
| Document ids | any primary key | positive integers, or UUIDs on a table declared with `$table->uuid('id')` |
| Locks | `FOR UPDATE` | none (no-op) |
| Schema | rich `CREATE TABLE` | simple `CREATE TABLE`; implicit `id`; its own types; `text indexed/stored`; table options (`min_infix_len`, `morphology`) |
| Introspection | information_schema | `SHOW TABLES` / `DESC` |
| Prepares | native | emulated (bindings interpolated by PDO) |

## What comes "for free" from Eloquent

Reads (`find`, `firstOrFail`, `value`, `exists`, `latest/oldest`, `count/sum/avg/min/max`
aggregates, `cursor/lazy/chunk`, local/global scopes), two-way casts, mutators/accessors,
`$appends`, events/observers, mass assignment (`fillable`/`guarded`), pagination and eager
loading. A few things need a conversion: `fromDateTime()` and `prepareBindings()` send dates as
Unix integers, the grammar takes the query's own table out of filters and updated columns, and a
date without a value reads as `null`. [Compatibility](compatibility.md) has the whole picture.

## Known limitations

- Transactions cover inserts, replaces and deletes on one table. There are no row locks.
- `UPDATE` only changes attributes; use `replace()` to rewrite a full document.
- Joins are `INNER` or `LEFT`, one per query, and sub-selects only exist in `FROM`, so `whereHas()`
  and `withCount()` do not work. See [Compatibility](compatibility.md).
- An empty `MATCH()` matches everything, but `() ()` matches nothing, so `match()` leaves an empty search
  out when it combines several calls.
- Manticore Buddy runs a partial `REPLACE` and a `knn()` by document id, and only takes numeric
  ids, so the builder handles UUIDs itself. `replaceWhereId()` tries the native
  statement and, when the server cannot parse it (a UUID, a value with a backslash, a table name
  that needs backticks), falls back to read, merge and full `REPLACE`, which is not atomic. The refused
  statement wrote nothing, so the fallback starts from an untouched document. A table with
  an auto-embeddings column goes straight to that merge, leaving the column out, since the native
  statement keeps the old vector. `knn()` by any id reads the document's vector when the select runs, since
  Buddy returns a row past the `LIMIT` and, with one, no facets, which `ServerLimitsTest` shows. Its
  compiled form keeps the UUID unquoted because a quoted string there means text to embed and can
  return wrong rows silently. By a numeric id it adds `id != ?`, since the server only leaves the
  source document out when the select lists `id`.
- `ManticoreSchemaBuilder` covers the common cases (create/add/drop/hasTable/columns);
  advanced operations (column rename, secondary indexes) may need `DB::statement`.

## Not yet implemented

These are deliberately out of scope for now — not blocked by the design, just unbuilt:

1. **Suggest / autocomplete** (`CALL SUGGEST`) and **percolate queries** as helpers. These
   aren't `SELECT`s, so they don't ride the Builder → Grammar → SELECT path the rest of the
   library inherits for free; they'd need their own statement-running helpers.
2. **Optional sync** database → Manticore. Shipped as a separate package:
   `renatomaldonado/laravel-manticore-sync`.
3. **`ALTER … RENAME`** of a column. This one *is* an engine limitation: Manticore's `ALTER`
   only adds, drops and modifies columns, so a rename has no compilable form — use
   `DB::statement` (see *Known limitations*).

Already shipped from earlier iterations of this list: KNN vector search (`knn()`),
`HIGHLIGHT()` (`highlight()`), and the advanced `text indexed/stored` + table-option
(`min_infix_len`, `morphology`) schema support.

## Verification

Tests are split into three suites:

- `tests/Unit` — validate SQL/DDL compilation **offline** (no server), plus the DSN builder
  and the `dropAllTables` loop (mocked connection).
- `tests/Feature` — boot a Testbench app (no live server) to check the `HasManticore`
  gateway, the `ManticoreModel` connection defaults and the Blueprint macro registration.
- `tests/Integration` — require a real Manticore on the configured MySQL port (defaults to
  9306; override with `MANTICORE_HOST`/`MANTICORE_PORT`) and cover the full cycle
  (create index → insert → search → update/replace → delete), `replace()`, deep pagination,
  KNN/`HIGHLIGHT()`, table options, schema introspection (`hasTable`/`getColumnListing`) and
  UUID document ids.

The README's tests badge comes from that same full run: see
[CONTRIBUTING.md](../CONTRIBUTING.md#the-tests-badge).

### Coverage

Coverage needs a driver (PCOV recommended, or Xdebug). With the integration suite running
against a real server, line coverage is **~99%**:

```
composer test:coverage          # full report
composer test:coverage-min      # fails under 95%
```

The only uncovered line is the `withTablePrefix()` branch in `ManticoreConnection`, which
only exists on Laravel 10/11 and is unreachable on Laravel 12.
