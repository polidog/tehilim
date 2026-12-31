# Security Policy

## Supported versions

Security fixes are released for the latest major version only. 0.x is no longer
supported; see [CHANGELOG.md](CHANGELOG.md) for how to upgrade.

## Reporting a vulnerability

Please do not open a public issue. Report it privately through
[GitHub security advisories](https://github.com/polidog/tehilim/security/advisories/new),
with the affected version, the database, and a way to reproduce it.

脆弱性は公開の Issue ではなく、上記のフォームから非公開で報告してください。日本語でも構いません。

## What Tehilim protects, and what it does not

Tehilim binds values, checks column names against the schema and escapes
identifiers. Your application still has to:

- cast request values before using them in `where` of `findFirst`, `findMany`,
  `count`, `updateMany` and `deleteMany`, which accept operator arrays;
- choose which request fields go into `data`;
- never build the SQL string of `queryRaw` / `executeRaw` from user input;
- treat schema and migration files as code.
