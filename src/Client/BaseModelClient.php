<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Client;

use InvalidArgumentException;
use LogicException;
use Polidog\Tehilim\Cache\RequestCache;
use Polidog\Tehilim\Driver\Driver;
use Polidog\Tehilim\Query\RawQuery;
use Polidog\Tehilim\Query\WhereCompiler;
use RuntimeException;

/**
 * Runtime base for generated per-model clients. Generated subclasses provide
 * the model metadata via the abstract accessors and add PHPStan-friendly
 * array-shape PHPDocs on the public API.
 */
abstract class BaseModelClient
{
    /**
     * Single-column primary key name, declared by generated subclasses so the
     * PHPStan extension can narrow find* return types when `select` is used.
     * Composite primary keys leave this null and skip PK auto-inclusion.
     */
    public const ?string PK = null;
    protected ?BaseClient $root = null;

    private readonly WhereCompiler $whereCompiler;
    private readonly RawQuery $raw;
    private bool $useCache = false;

    public function __construct(protected readonly Driver $driver)
    {
        $this->whereCompiler = new WhereCompiler();
        $this->raw = new RawQuery($driver);
    }

    public function bindRoot(BaseClient $root): void
    {
        $this->root = $root;
    }

    /**
     * Return a shallow clone of this model client whose `findUnique` /
     * `findFirst` / `findMany` / `count` calls read from and write to the
     * root client's RequestCache. The original instance is unaffected, so
     * `cached()` is safe to chain inline:
     *
     *     $db->user->cached()->findUnique(['where' => ['id' => 1]]);
     *
     * The cache is shared across every clone (it lives on the root client),
     * so any write through the root flushes entries created here too.
     * Relations loaded via `include` are not cached automatically — call
     * `cached()` on the target model client explicitly if you need that.
     */
    public function cached(): static
    {
        $clone = clone $this;
        $clone->useCache = true;

        return $clone;
    }

    abstract protected function table(): string;

    abstract protected function primaryKey(): ?string;

    /** @return list<string> */
    abstract protected function columns(): array;

    /** @return array<string,string> */
    abstract protected function columnTypes(): array;

    /**
     * Column groups that identify at most one row (primary key, @unique,
     * composite @@id / @@unique). Empty when the model declares none; null when
     * the client was generated before this method existed.
     *
     * @return null|list<list<string>>
     */
    protected function uniqueKeys(): ?array
    {
        return null;
    }

    /** @return array<string, Relation> */
    protected function relations(): array
    {
        return [];
    }

    /**
     * @param array{where: array<string,mixed>, include?: array<string,mixed>, select?: array<string,bool>|list<string>} $args
     *
     * @return null|array<string,mixed>
     */
    protected function doFindUnique(array $args): ?array
    {
        $this->assertUniqueWhere('findUnique', $args['where']);

        return $this->findOneCached('findUnique', $args);
    }

    /**
     * @param array{where?: array<string,mixed>, orderBy?: array<string,string>|list<array<string,string>>, take?: int, skip?: int, include?: array<string,mixed>, select?: array<string,bool>|list<string>} $args
     *
     * @return null|array<string,mixed>
     */
    protected function doFindFirst(array $args): ?array
    {
        return $this->findOneCached('findFirst', $args);
    }

    /**
     * @param array{where?: array<string,mixed>, orderBy?: array<string,string>|list<array<string,string>>, take?: int, skip?: int, include?: array<string,mixed>, select?: array<string,bool>|list<string>} $args
     *
     * @return list<array<string,mixed>>
     */
    protected function doFindMany(array $args = []): array
    {
        $cache = $this->activeCache();
        $cacheKey = $cache !== null ? $this->cacheKey('findMany', $args) : null;
        if ($cache !== null && $cache->has($cacheKey)) {
            /** @var list<array<string,mixed>> $hit */
            $hit = $cache->get($cacheKey);

            return $hit;
        }

        return $this->profile('findMany', function () use ($args, $cache, $cacheKey): array {
            $out = $this->execFindMany($args);
            if ($cache !== null) {
                $cache->set($cacheKey, $out);
            }

            return $out;
        });
    }

    /**
     * Run a hand-written SELECT and cast the result like model rows: every
     * column the model knows is cast to its schema type, anything else is
     * passed through untouched. Nothing checks that the SELECT actually
     * returns all (or only) model columns — the generated `queryRaw()` types
     * the result as a full model row, so that is the caller's responsibility.
     * Bypasses the request cache and does not resolve `include`.
     *
     * @param array<string,mixed>|list<mixed> $params
     *
     * @return list<array<string,mixed>>
     */
    protected function doQueryRaw(string $sql, array $params = []): array
    {
        return $this->profile('queryRaw', function () use ($sql, $params): array {
            $types = $this->columnTypes();
            $out = [];
            foreach ($this->raw->fetchAll($sql, $params) as $row) {
                $cast = [];
                foreach ($row as $col => $val) {
                    $cast[$col] = isset($types[$col]) ? $this->driver->cast($types[$col], $val) : $val;
                }
                $out[] = $cast;
            }

            return $out;
        });
    }

    /**
     * @param array{data: array<string,mixed>} $args
     *
     * @return array<string,mixed>
     */
    protected function doInsert(array $args): array
    {
        $this->root?->flushCache();

        return $this->profile('insert', function () use ($args): array {
            [$scalars, $relMutations] = $this->partitionRelationData($args['data']);
            $types = $this->columnTypes();
            $bound = [];
            foreach ($scalars as $col => $val) {
                $type = $types[$col] ?? 'string';
                $bound[$col] = $this->driver->bind($type, $val);
            }

            $row = $this->driver->insertReturning(
                $this->table(),
                $this->primaryKey(),
                $bound,
                $this->columns(),
            );
            $row = $this->castRow($row);

            if ($relMutations !== []) {
                $this->applyRelationMutations($relMutations, $row, mode: 'insert');
            }

            return $row;
        });
    }

    /**
     * @param array{where: array<string,mixed>, data: array<string,mixed>} $args
     *
     * @return array<string,mixed>
     */
    protected function doUpdate(array $args): array
    {
        $this->assertUniqueWhere('update', $args['where']);
        $this->root?->flushCache();

        return $this->profile('update', function () use ($args): array {
            $where = $args['where'];
            [$scalars, $relMutations] = $this->partitionRelationData($args['data']);
            $types = $this->columnTypes();

            if ($scalars !== []) {
                $setParts = [];
                $params = [];
                foreach ($scalars as $col => $val) {
                    $type = $types[$col] ?? 'string';
                    $setParts[] = $this->driver->quoteIdent($col) . ' = ?';
                    $params[] = $this->driver->bind($type, $val);
                }

                [$whereSql, $whereParams] = $this->compileWhere($where);
                $params = [...$params, ...$whereParams];

                $sql = sprintf(
                    'UPDATE %s SET %s WHERE %s',
                    $this->driver->quoteIdent($this->table()),
                    implode(', ', $setParts),
                    $whereSql,
                );

                $stmt = $this->driver->pdo()->prepare($sql);
                $stmt->execute($params);
            }

            $row = $this->doFindFirst(['where' => $where]);
            if ($row === null) {
                throw new RuntimeException('Updated row not found');
            }

            if ($relMutations !== []) {
                $this->applyRelationMutations($relMutations, $row, mode: 'update');
            }

            return $row;
        });
    }

    /**
     * @param array{where: array<string,mixed>} $args
     *
     * @return array<string,mixed>
     */
    protected function doDelete(array $args): array
    {
        $this->assertUniqueWhere('delete', $args['where']);
        $this->root?->flushCache();

        return $this->profile('delete', function () use ($args): array {
            $row = $this->doFindFirst(['where' => $args['where']]);
            if ($row === null) {
                throw new RuntimeException('Row to delete not found');
            }

            [$whereSql, $params] = $this->compileWhere($args['where']);
            $sql = sprintf(
                'DELETE FROM %s WHERE %s',
                $this->driver->quoteIdent($this->table()),
                $whereSql,
            );
            $stmt = $this->driver->pdo()->prepare($sql);
            $stmt->execute($params);

            return $row;
        });
    }

    /**
     * @param array{where: array<string,mixed>, update: array<string,mixed>, insert: array<string,mixed>} $args
     *
     * @return array<string,mixed>
     */
    protected function doUpsert(array $args): array
    {
        $this->assertUniqueWhere('upsert', $args['where']);
        $this->root?->flushCache();

        return $this->profile('upsert', function () use ($args): array {
            $existing = $this->doFindFirst(['where' => $args['where']]);
            if ($existing !== null) {
                return $this->doUpdate(['where' => $args['where'], 'data' => $args['update']]);
            }

            return $this->doInsert(['data' => $args['insert']]);
        });
    }

    /**
     * @param array{data: list<array<string,mixed>>, skipDuplicates?: bool} $args
     *
     * @return array{count: int}
     */
    protected function doInsertMany(array $args): array
    {
        $this->root?->flushCache();

        return $this->profile('insertMany', function () use ($args): array {
            $rows = $args['data'];
            if ($rows === []) {
                return ['count' => 0];
            }
            $skipDup = (bool) ($args['skipDuplicates'] ?? false);
            $types = $this->columnTypes();

            $columnSet = [];
            foreach ($rows as $r) {
                foreach (array_keys($r) as $k) {
                    $columnSet[$k] = true;
                }
            }
            $columns = array_keys($columnSet);

            $params = [];
            foreach ($rows as $r) {
                foreach ($columns as $c) {
                    $v = $r[$c] ?? null;
                    $type = $types[$c] ?? 'string';
                    $params[] = $v === null ? null : $this->driver->bind($type, $v);
                }
            }

            $sql = $this->driver->multiInsertSql($this->table(), $columns, count($rows), $skipDup);
            $stmt = $this->driver->pdo()->prepare($sql);
            $stmt->execute($params);

            return ['count' => $stmt->rowCount()];
        });
    }

    /**
     * @param array{where?: array<string,mixed>, data: array<string,mixed>} $args
     *
     * @return array{count: int}
     */
    protected function doUpdateMany(array $args): array
    {
        $this->root?->flushCache();

        return $this->profile('updateMany', function () use ($args): array {
            $where = $args['where'] ?? [];
            $data = $args['data'];
            if ($data === []) {
                return ['count' => 0];
            }
            $types = $this->columnTypes();

            $setParts = [];
            $params = [];
            foreach ($data as $col => $val) {
                $type = $types[$col] ?? 'string';
                $setParts[] = $this->driver->quoteIdent($col) . ' = ?';
                $params[] = $this->driver->bind($type, $val);
            }

            [$whereSql, $whereParams] = $this->compileWhere($where);
            $params = [...$params, ...$whereParams];

            $sql = sprintf(
                'UPDATE %s SET %s WHERE %s',
                $this->driver->quoteIdent($this->table()),
                implode(', ', $setParts),
                $whereSql,
            );
            $stmt = $this->driver->pdo()->prepare($sql);
            $stmt->execute($params);

            return ['count' => $stmt->rowCount()];
        });
    }

    /**
     * @param array{where?: array<string,mixed>} $args
     *
     * @return array{count: int}
     */
    protected function doDeleteMany(array $args = []): array
    {
        $this->root?->flushCache();

        return $this->profile('deleteMany', function () use ($args): array {
            [$whereSql, $params] = $this->compileWhere($args['where'] ?? []);
            $sql = sprintf(
                'DELETE FROM %s WHERE %s',
                $this->driver->quoteIdent($this->table()),
                $whereSql,
            );
            $stmt = $this->driver->pdo()->prepare($sql);
            $stmt->execute($params);

            return ['count' => $stmt->rowCount()];
        });
    }

    /**
     * @param array{where?: array<string,mixed>} $args
     */
    protected function doCount(array $args = []): int
    {
        $cache = $this->activeCache();
        $cacheKey = $cache !== null ? $this->cacheKey('count', $args) : null;
        if ($cache !== null && $cache->has($cacheKey)) {
            return (int) $cache->get($cacheKey);
        }

        return $this->profile('count', function () use ($args, $cache, $cacheKey): int {
            [$whereSql, $params] = $this->compileWhere($args['where'] ?? []);
            $sql = sprintf(
                'SELECT COUNT(*) AS c FROM %s WHERE %s',
                $this->driver->quoteIdent($this->table()),
                $whereSql,
            );
            $stmt = $this->driver->pdo()->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch();
            $count = (int) ($row['c'] ?? 0);

            if ($cache !== null) {
                $cache->set($cacheKey, $count);
            }

            return $count;
        });
    }

    private function activeCache(): ?RequestCache
    {
        if (!$this->useCache) {
            return null;
        }

        return $this->root?->cache();
    }

    /**
     * Wrap $fn with the root client's profiler (Relayer-compatible
     * Profiler::measure shape). Zero overhead when no profiler is set.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function profile(string $op, callable $fn): mixed
    {
        $profiler = $this->root?->profiler();
        if ($profiler === null) {
            return $fn();
        }

        return $profiler('tehilim.' . $op, $this->table(), $fn);
    }

    /**
     * Shared core for doFindUnique / doFindFirst: cache lookup, then a
     * single profile frame for $op, then take=1 + execFindMany. Avoids the
     * nested findUnique → findFirst → findMany frame stack the previous
     * implementation produced.
     *
     * @param array<string,mixed> $args
     *
     * @return null|array<string,mixed>
     */
    private function findOneCached(string $op, array $args): ?array
    {
        $cache = $this->activeCache();
        $cacheKey = $cache !== null ? $this->cacheKey($op, $args) : null;
        if ($cache !== null && $cache->has($cacheKey)) {
            /** @var null|array<string,mixed> $hit */
            $hit = $cache->get($cacheKey);

            return $hit;
        }

        return $this->profile($op, function () use ($args, $cache, $cacheKey): ?array {
            $args['take'] = 1;
            $rows = $this->execFindMany($args);
            $row = $rows[0] ?? null;
            if ($cache !== null) {
                $cache->set($cacheKey, $row);
            }

            return $row;
        });
    }

    /**
     * @param array{where?: array<string,mixed>, orderBy?: array<string,string>|list<array<string,string>>, take?: int, skip?: int, include?: array<string,mixed>, select?: array<string,bool>|list<string>} $args
     *
     * @return list<array<string,mixed>>
     */
    private function execFindMany(array $args): array
    {
        $select = $this->resolveSelect($args['select'] ?? null);

        [$whereSql, $params] = $this->compileWhere($args['where'] ?? []);

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s',
            $this->selectColumns($select),
            $this->driver->quoteIdent($this->table()),
            $whereSql,
        );

        $sql .= $this->orderByClause($args['orderBy'] ?? null);

        if (isset($args['take'])) {
            $sql .= ' LIMIT ' . $this->rowLimit('take', $args['take']);
        }
        if (isset($args['skip'])) {
            $sql .= ' OFFSET ' . $this->rowLimit('skip', $args['skip']);
        }

        $stmt = $this->driver->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            /** @var array<string,mixed> $row */
            $out[] = $this->castRow($row);
        }

        $include = $args['include'] ?? null;
        if (is_array($include) && $out !== []) {
            $out = $this->attachIncludes($out, $include);
        }

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed>       $include
     *
     * @return list<array<string,mixed>>
     */
    private function attachIncludes(array $rows, array $include): array
    {
        $relations = $this->relations();
        foreach ($include as $name => $spec) {
            if ($spec === false) {
                continue;
            }
            $relation = $relations[$name]
                ?? throw new InvalidArgumentException("Unknown relation '{$name}' on " . $this->table());

            /** @var array<string,mixed> $subArgs */
            $subArgs = $spec === true ? [] : (array) $spec;
            $rows = $this->loadRelation($rows, $name, $relation, $subArgs);
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed>       $subArgs
     *
     * @return list<array<string,mixed>>
     */
    private function loadRelation(array $rows, string $name, Relation $relation, array $subArgs): array
    {
        if ($relation->isManyToMany()) {
            return $this->loadManyToMany($rows, $name, $relation, $subArgs);
        }

        if (count($relation->localFields) !== 1 || count($relation->foreignFields) !== 1) {
            throw new LogicException("Composite-key relations are not supported in v1 (relation '{$name}')");
        }
        $localField = $relation->localFields[0];
        $foreignField = $relation->foreignFields[0];

        $ids = [];
        foreach ($rows as $row) {
            $v = $row[$localField] ?? null;
            if ($v !== null) {
                $ids[] = $v;
            }
        }
        $ids = array_values(array_unique($ids, SORT_REGULAR));

        if ($ids === []) {
            return $this->emptyRelationFill($rows, $name, $relation);
        }

        if ($this->root === null) {
            throw new LogicException('include requires root client; was the model registered?');
        }

        $targetClient = $this->root->modelClient($relation->target);

        $subArgs['where'] = $this->andWhere($subArgs['where'] ?? [], [$foreignField => ['in' => $ids]]);

        $related = $targetClient->doFindMany($subArgs);

        $byKey = [];
        foreach ($related as $r) {
            $k = $r[$foreignField] ?? null;
            if ($k === null) {
                continue;
            }
            $byKey[(string) $k][] = $r;
        }

        foreach ($rows as $i => $row) {
            $k = $row[$localField] ?? null;
            $matches = $k === null ? [] : ($byKey[(string) $k] ?? []);
            $rows[$i][$name] = $relation->isList() ? $matches : ($matches[0] ?? null);
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     *
     * @return list<array<string,mixed>>
     */
    private function emptyRelationFill(array $rows, string $name, Relation $relation): array
    {
        foreach ($rows as $i => $_) {
            $rows[$i][$name] = $relation->isList() ? [] : null;
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed>       $subArgs
     *
     * @return list<array<string,mixed>>
     */
    private function loadManyToMany(array $rows, string $name, Relation $relation, array $subArgs): array
    {
        if ($this->root === null) {
            throw new LogicException('include requires root client; was the model registered?');
        }
        if ($relation->joinTable === null || $relation->joinLocalColumn === null || $relation->joinForeignColumn === null) {
            throw new LogicException("M2M relation '{$name}' is missing join metadata");
        }

        $localPk = $relation->localFields[0];
        $foreignPk = $relation->foreignFields[0];

        $localIds = [];
        foreach ($rows as $row) {
            $v = $row[$localPk] ?? null;
            if ($v !== null) {
                $localIds[] = $v;
            }
        }
        $localIds = array_values(array_unique($localIds, SORT_REGULAR));
        if ($localIds === []) {
            return $this->emptyRelationFill($rows, $name, $relation);
        }

        $marks = implode(', ', array_fill(0, count($localIds), '?'));
        $sql = sprintf(
            'SELECT %s, %s FROM %s WHERE %s IN (%s)',
            $this->driver->quoteIdent($relation->joinLocalColumn),
            $this->driver->quoteIdent($relation->joinForeignColumn),
            $this->driver->quoteIdent($relation->joinTable),
            $this->driver->quoteIdent($relation->joinLocalColumn),
            $marks,
        );
        $stmt = $this->driver->pdo()->prepare($sql);
        $stmt->execute($localIds);
        $joinRows = $stmt->fetchAll();

        $foreignIdsByLocal = [];
        $foreignIdSet = [];
        foreach ($joinRows as $jr) {
            $localId = $jr[$relation->joinLocalColumn] ?? null;
            $foreignId = $jr[$relation->joinForeignColumn] ?? null;
            if ($localId === null || $foreignId === null) {
                continue;
            }
            $foreignIdsByLocal[(string) $localId][] = $foreignId;
            $foreignIdSet[(string) $foreignId] = $foreignId;
        }

        if ($foreignIdSet === []) {
            return $this->emptyRelationFill($rows, $name, $relation);
        }

        $targetClient = $this->root->modelClient($relation->target);
        $subArgs['where'] = $this->andWhere(
            $subArgs['where'] ?? [],
            [$foreignPk => ['in' => array_values($foreignIdSet)]],
        );
        $targets = $targetClient->doFindMany($subArgs);

        $targetsByPk = [];
        foreach ($targets as $t) {
            $k = $t[$foreignPk] ?? null;
            if ($k !== null) {
                $targetsByPk[(string) $k] = $t;
            }
        }

        foreach ($rows as $i => $row) {
            $localId = $row[$localPk] ?? null;
            if ($localId === null) {
                $rows[$i][$name] = [];

                continue;
            }
            $matched = [];
            foreach ($foreignIdsByLocal[(string) $localId] ?? [] as $fid) {
                $hit = $targetsByPk[(string) $fid] ?? null;
                if ($hit !== null) {
                    $matched[] = $hit;
                }
            }
            $rows[$i][$name] = $matched;
        }

        return $rows;
    }

    /**
     * Apply connect/disconnect/set for an M2M relation. The local PK value
     * must already be known (use after the parent INSERT or in UPDATE).
     *
     * @param array{connect?: list<array<string,mixed>>, disconnect?: list<array<string,mixed>>, set?: list<array<string,mixed>>} $spec
     */
    private function applyManyToManyMutation(Relation $relation, mixed $localId, array $spec): void
    {
        if ($relation->joinTable === null || $relation->joinLocalColumn === null || $relation->joinForeignColumn === null) {
            throw new LogicException('M2M mutation requires join metadata');
        }
        $foreignPk = $relation->foreignFields[0];
        $localCol = $this->driver->quoteIdent($relation->joinLocalColumn);
        $foreignCol = $this->driver->quoteIdent($relation->joinForeignColumn);
        $table = $this->driver->quoteIdent($relation->joinTable);

        if (array_key_exists('set', $spec)) {
            $del = $this->driver->pdo()->prepare("DELETE FROM {$table} WHERE {$localCol} = ?");
            $del->execute([$localId]);
            $this->connectMany($table, $localCol, $foreignCol, $localId, $spec['set'], $foreignPk);
        }

        if (!empty($spec['disconnect'])) {
            $del = $this->driver->pdo()->prepare(
                "DELETE FROM {$table} WHERE {$localCol} = ? AND {$foreignCol} = ?"
            );
            foreach ($spec['disconnect'] as $where) {
                if (!array_key_exists($foreignPk, $where)) {
                    throw new InvalidArgumentException(
                        "disconnect requires the foreign PK '{$foreignPk}' to be present"
                    );
                }
                $del->execute([$localId, $where[$foreignPk]]);
            }
        }

        if (!empty($spec['connect'])) {
            $this->connectMany($table, $localCol, $foreignCol, $localId, $spec['connect'], $foreignPk);
        }
    }

    /**
     * @param list<array<string,mixed>> $wheres
     */
    private function connectMany(string $table, string $localCol, string $foreignCol, mixed $localId, array $wheres, string $foreignPk): void
    {
        if ($wheres === []) {
            return;
        }
        $ins = $this->driver->pdo()->prepare(
            "INSERT INTO {$table} ({$localCol}, {$foreignCol}) VALUES (?, ?)"
        );
        foreach ($wheres as $where) {
            if (!array_key_exists($foreignPk, $where)) {
                throw new InvalidArgumentException(
                    "connect/set requires the foreign PK '{$foreignPk}' to be present"
                );
            }
            $ins->execute([$localId, $where[$foreignPk]]);
        }
    }

    /**
     * Combine a caller-supplied filter with a relation's own key filter. Both
     * must hold even when they target the same column, so they are ANDed
     * rather than merged by key.
     *
     * @param array<string,mixed> $where
     * @param array<string,mixed> $keyFilter
     *
     * @return array<string,mixed>
     */
    private function andWhere(array $where, array $keyFilter): array
    {
        return $where === [] ? $keyFilter : ['AND' => [$where, $keyFilter]];
    }

    /**
     * Single-row operations must be given a filter that identifies one row.
     * The generated PHPDoc says so, but nothing enforces it at runtime: an
     * empty `where` would match the whole table, and an operator array
     * (`['token' => ['not' => 'x']]`, easily produced by a query string) would
     * match rows the caller never named.
     *
     * @param array<string,mixed> $where
     */
    private function assertUniqueWhere(string $op, array $where): void
    {
        if ($where === []) {
            throw new InvalidArgumentException("{$op} requires a non-empty 'where' on " . $this->table());
        }
        foreach ($where as $col => $value) {
            if ($value === null || is_array($value)) {
                throw new InvalidArgumentException(
                    "{$op} 'where' accepts only plain non-null values ('{$col}' on {$this->table()}); "
                    . 'use findFirst / updateMany / deleteMany for operators',
                );
            }
        }
        $keys = $this->uniqueKeys();
        if ($keys === null) {
            return;
        }
        foreach ($keys as $key) {
            if (array_diff($key, array_keys($where)) === []) {
                return;
            }
        }

        throw new InvalidArgumentException("{$op} 'where' must include a complete unique key of " . $this->table()
            . ($keys === [] ? ', which declares none; use findFirst / updateMany / deleteMany' : ''));
    }

    private function rowLimit(string $name, mixed $value): int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);
        // SQLite reads a negative LIMIT as "no limit".
        if ($n === false || $n < 0) {
            throw new InvalidArgumentException("'{$name}' must be a non-negative integer");
        }

        return $n;
    }

    /**
     * Split `data` into (scalar columns to write, relation manipulations).
     *
     * @param array<string,mixed> $data
     *
     * @return array{0: array<string,mixed>, 1: array<string, array<string,mixed>>}
     */
    private function partitionRelationData(array $data): array
    {
        $relations = $this->relations();
        $scalars = [];
        $rels = [];
        foreach ($data as $k => $v) {
            if (isset($relations[$k]) && is_array($v)) {
                $rels[$k] = $v;
            } else {
                $scalars[$k] = $v;
            }
        }

        return [$scalars, $rels];
    }

    /**
     * @param array<string, array<string,mixed>> $mutations
     * @param array<string,mixed>                $parentRow
     */
    private function applyRelationMutations(array $mutations, array $parentRow, string $mode): void
    {
        $relations = $this->relations();
        foreach ($mutations as $name => $spec) {
            $rel = $relations[$name] ?? null;
            if ($rel === null) {
                throw new InvalidArgumentException("Unknown relation '{$name}' on " . $this->table());
            }
            if (!$rel->isManyToMany()) {
                throw new InvalidArgumentException(
                    "Relation manipulation is currently only supported for many-to-many ('{$name}' is {$rel->kind})"
                );
            }
            $localPk = $rel->localFields[0];
            $localId = $parentRow[$localPk] ?? null;
            if ($localId === null) {
                throw new LogicException("Cannot manipulate '{$name}': parent row has no value for '{$localPk}'");
            }
            if ($mode === 'insert' && (isset($spec['disconnect']) || array_key_exists('set', $spec))) {
                throw new InvalidArgumentException(
                    "insert only supports 'connect' on M2M relations (got '{$name}')"
                );
            }
            $this->applyManyToManyMutation($rel, $localId, $spec);
        }
    }

    /**
     * @param array<string,mixed> $where
     *
     * @return array{0:string,1:list<mixed>}
     */
    private function compileWhere(array $where): array
    {
        return $this->whereCompiler->compile($where, $this->driver, $this->columnTypes());
    }

    /**
     * @param array<string,mixed> $args
     */
    private function cacheKey(string $op, array $args): string
    {
        $hash = $args |> serialize(...) |> md5(...);

        return static::class . ":{$this->table()}:{$op}:{$hash}";
    }

    /**
     * Accepts both shorthand list form (`['id', 'email']`) and map form
     * (`['id' => true, 'email' => true]`). PK is auto-included.
     *
     * @param null|array<string,bool>|list<string> $select
     *
     * @return list<string>
     */
    private function resolveSelect(?array $select): array
    {
        if ($select === null) {
            return $this->columns();
        }
        $valid = array_flip($this->columns());
        $picked = [];

        if (array_is_list($select)) {
            foreach ($select as $col) {
                $picked[] = $this->knownColumn($col, $valid);
            }
        } else {
            foreach ($select as $col => $on) {
                $known = $this->knownColumn($col, $valid);
                if ($on) {
                    $picked[] = $known;
                }
            }
        }

        // Falling back to every column here would hand back exactly the
        // columns the caller tried to leave out.
        if ($picked === []) {
            throw new InvalidArgumentException("'select' picks no column of " . $this->table());
        }
        $pk = $this->primaryKey();
        if ($pk !== null && !in_array($pk, $picked, true)) {
            $picked[] = $pk;
        }

        return $picked;
    }

    /**
     * @param array<string,int> $valid
     */
    private function knownColumn(mixed $col, array $valid): string
    {
        if (!is_string($col) || !isset($valid[$col])) {
            $label = is_scalar($col) ? (string) $col : get_debug_type($col);

            throw new InvalidArgumentException("Unknown column '{$label}' on " . $this->table());
        }

        return $col;
    }

    /**
     * @param list<string> $columns
     */
    private function selectColumns(array $columns): string
    {
        if ($columns === []) {
            return '*';
        }

        return implode(', ', array_map($this->driver->quoteIdent(...), $columns));
    }

    /**
     * @param null|array<string,string>|list<array<string,string>> $orderBy
     */
    private function orderByClause(mixed $orderBy): string
    {
        if (!is_array($orderBy) || $orderBy === []) {
            return '';
        }
        $list = array_is_list($orderBy) ? $orderBy : [$orderBy];
        $valid = array_flip($this->columns());

        $parts = [];
        foreach ($list as $entry) {
            /** @var array<string,string> $entry */
            foreach ($entry as $col => $dir) {
                $dirUp = strtoupper((string) $dir);
                if (!in_array($dirUp, ['ASC', 'DESC'], true)) {
                    throw new InvalidArgumentException("orderBy direction must be 'asc' or 'desc'");
                }
                $parts[] = $this->driver->quoteIdent($this->knownColumn($col, $valid)) . ' ' . $dirUp;
            }
        }

        return $parts === [] ? '' : ' ORDER BY ' . implode(', ', $parts);
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function castRow(array $row): array
    {
        $types = $this->columnTypes();
        $out = [];
        foreach ($row as $col => $val) {
            $type = $types[$col] ?? 'string';
            $out[$col] = $this->driver->cast($type, $val);
        }

        return $out;
    }
}
