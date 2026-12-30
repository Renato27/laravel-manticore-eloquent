# Changelog

This file starts at 4.2.0. Earlier versions are listed under the
[tags](https://github.com/Renato27/laravel-manticore-eloquent/tags). The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org).

## [4.3.0] - 2026-12-30

### Added

- `#[SearchableAs]` attribute, an alternative to the `searchableAs()` method of `HasManticore`.

### Fixed

- `getConnectionName()` of a `ManticoreModel` returned the enum, not its value, for
  `#[Connection]` with an enum.

## [4.2.0] - 2026-12-29

### Check before upgrading

These used to give a wrong result without an error, and now throw:

- `orderBy()` on a name with non-ASCII letters, which the server sorts wrong. Order by an
  [ASCII alias](docs/known-limits.md).
- Writing a float that no integer can hold to an integer column.
- A list inside a list in `MvaCast`, whose parts were stored as `1`.

These results change:

- `count('column')` on a left join counts the joined rows, not the documents of the left table.
- A bool written to a string column is stored as `1` or `0`, as in MySQL. `false` was stored as an
  empty string.
- An int enum without a case for `0` reads as `null` from a document without a value, instead of
  failing.
- `knn()` by a numeric document id runs one more query, to read the vector of that document.

### Added

- Names of tables, columns and JSON keys in
  [any alphabet](docs/migrations.md#names-in-other-alphabets), on servers that take them.
- `change()` on a `floatVector` or `floatVectorArray` column, for the
  [model options](docs/migrations.md#changing-columns) in its `knnOptions`.
- `whereNotBetween()` on a `float` column, which the server has no `NOT BETWEEN` for.

### Fixed

Search:

- `match()` with an `orWhere()` and a scope, a global one included, returned the wrong rows or
  failed with a syntax error.
- `matchText()` and `whereFullText()` read words such as `MAYBE` and `ZONE:` as operators.
- An empty search combined with another one matched nothing.
- `knn()` by a numeric document id returned one row past the limit, and no facets when it had one.
- `getWithFacets()` on a model ignored `with()`, and on a join `getWithFacets(['table.*'])` also
  returned the columns of the other table.
- `highlight()` wrote the names of its options into the SQL unchecked. They must now be plain names.

Filters and aggregates:

- `having()` and `havingBetween()` failed with a float.
- `whereIn()` and `whereBetween()` did not convert the values of a Collection to the type of the
  column.
- `whereNullSafeEquals()` did not convert its value to the type of the column.
- `distinct()->count('table.column')` was `0` on a join, and a syntax error on a left join.
- `sum()` and the other aggregates failed on a `table.column` without a join.
- `count()` on a left join stopped at the limit of the query.

Values:

- `replaceWhereId()` failed on a value the server cannot parse there, such as one with a
  backslash or both kinds of quotes.
- A whole float such as `7.0` was stored as garbage in an integer column by `update()`.
- The Unix epoch written as a date string was refused.
- `AsEncryptedCollection` and `AsEncryptedArrayObject` threw on a document without a value, and now
  read as `null`.
- Column types are read again after `unprepared()` and `pretend()`.

Tables:

- A table whose name needs backticks, such as one that starts with a digit, failed in
  `replaceWhereId()`, `Schema` and `db:wipe`.
- A backslash in a table option, a `knnOptions` value or a `highlight()` field or option was not
  escaped.
- `db:table` failed with an undefined array key.

[4.3.0]: https://github.com/Renato27/laravel-manticore-eloquent/compare/v4.2.0...v4.3.0
[4.2.0]: https://github.com/Renato27/laravel-manticore-eloquent/compare/v4.1.0...v4.2.0
