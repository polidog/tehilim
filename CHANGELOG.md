# Changelog

## 1.0.0

Security release. Re-run `tehilim generate` after upgrading: the unique-key
check below needs the regenerated client.

### Breaking changes

- `findUnique`, `update`, `delete` and `upsert` throw unless `where` holds plain
  non-null values that include a complete unique key. An empty `where` used to
  update or delete every row. Models without any unique key must use
  `findFirst`, `updateMany` or `deleteMany` instead.
- Unknown columns in `where`, `select` and `orderBy` throw. On SQLite an unknown
  `where` column could match every row, and an unknown `select` column returned
  all columns. A `select` that picks nothing also throws.
- Negative or non-integer `take` / `skip`, and non-integer strings for integer
  columns, throw. An empty operator array throws; an empty `OR` matches nothing;
  a malformed `AND` / `OR` / `NOT` throws.
- Unsupported options in a database URL throw. `sslmode` used to be dropped, so
  `?sslmode=require` could connect without TLS. User name and password are now
  percent-decoded.
- `migrate deploy` stops if an applied migration file was edited afterwards.
- `generate` and `pull` reject names they cannot write safely.

### Fixed

- `pull` followed by `generate` could write PHP code taken from a table name.
- `include` dropped a caller's filter on the relation's own key column.
- Reads cached inside a transaction survived its rollback.
- `mysql://` URLs were not parsed and connected to the default local server.
- `push` output and URL errors no longer show the password.
- `push` failed on MySQL after creating the tables.
- Backslashes in MySQL string defaults and JSON paths are escaped.
- A migration statement preceded by a `--` comment was skipped but recorded as
  applied.
