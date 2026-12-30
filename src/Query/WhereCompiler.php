<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Query;

use InvalidArgumentException;
use Polidog\Tehilim\Driver\Driver;

/**
 * Compiles Prisma-style where arrays into a SQL fragment + bound parameter list.
 *
 * Supported per-field operators:
 *   ['equals' => v], ['not' => v], ['in' => [...]], ['notIn' => [...]],
 *   ['lt'|'lte'|'gt'|'gte' => v], ['contains' => 'x'],
 *   ['startsWith' => 'x'], ['endsWith' => 'x']
 *
 * JSON path filters (when the field value carries a 'path' key):
 *   ['path' => ['a','b'], 'equals' => v], ['not' => v],
 *   ['string_contains'|'string_starts_with'|'string_ends_with' => 'x'],
 *   ['array_contains' => v]
 *
 * Top-level operators: AND, OR, NOT.
 *
 * Scalar field values are short-hand for ['equals' => value].
 */
final class WhereCompiler
{
    /**
     * @param array<string,mixed>  $where
     * @param array<string,string> $columnTypes field => php type; a field that is
     *                                          not listed here is rejected
     *
     * @return array{0:string,1:list<mixed>}
     */
    public function compile(array $where, Driver $driver, array $columnTypes): array
    {
        $params = [];
        $sql = $this->compileGroup($where, $driver, $columnTypes, $params);

        return [$sql, $params];
    }

    /**
     * @param array<string,mixed>  $where
     * @param array<string,string> $columnTypes
     * @param list<mixed>          $params
     */
    private function compileGroup(array $where, Driver $driver, array $columnTypes, array &$params): string
    {
        if ($where === []) {
            return '1=1';
        }

        $parts = [];
        foreach ($where as $key => $value) {
            if ($key === 'AND' || $key === 'OR') {
                if (!is_array($value)) {
                    throw new InvalidArgumentException("'{$key}' in where must be a list of filters");
                }
                $sub = [];
                foreach ($value as $g) {
                    if (!is_array($g)) {
                        throw new InvalidArgumentException("'{$key}' in where must be a list of filters");
                    }

                    /** @var array<string,mixed> $g */
                    $sub[] = '(' . $this->compileGroup($g, $driver, $columnTypes, $params) . ')';
                }
                if ($sub === []) {
                    // Neutral element: "all of nothing" holds, "any of nothing" does not.
                    $parts[] = $key === 'AND' ? '1=1' : '1=0';

                    continue;
                }
                $parts[] = '(' . implode($key === 'AND' ? ' AND ' : ' OR ', $sub) . ')';

                continue;
            }
            if ($key === 'NOT') {
                if (!is_array($value)) {
                    throw new InvalidArgumentException("'NOT' in where must be a filter");
                }

                /** @var array<string,mixed> $value */
                $parts[] = 'NOT (' . $this->compileGroup($value, $driver, $columnTypes, $params) . ')';

                continue;
            }

            $parts[] = $this->compileField((string) $key, $value, $driver, $columnTypes, $params);
        }

        return implode(' AND ', $parts);
    }

    /**
     * @param array<string,string> $columnTypes
     * @param list<mixed>          $params
     */
    private function compileField(string $field, mixed $value, Driver $driver, array $columnTypes, array &$params): string
    {
        // SQLite silently reads an unknown double-quoted identifier as a string
        // literal, so a mistyped or attacker-chosen key could turn the condition
        // into a constant that matches every row.
        $type = $columnTypes[$field]
            ?? throw new InvalidArgumentException("Unknown column '{$field}' in where");
        $col = $driver->quoteIdent($field);

        if (!is_array($value)) {
            if ($value === null) {
                return "{$col} IS NULL";
            }
            $params[] = $driver->bind($type, $value);

            return "{$col} = ?";
        }

        if (array_key_exists('path', $value)) {
            if ($type !== 'json') {
                throw new InvalidArgumentException(
                    "JSON 'path' filter is only valid on Json columns ('{$field}' is {$type})",
                );
            }

            return $this->compileJsonPath($col, $value, $driver, $params);
        }

        if ($value === []) {
            throw new InvalidArgumentException("Empty where filter on field '{$field}'");
        }

        $clauses = [];
        foreach ($value as $op => $v) {
            switch ($op) {
                case 'equals':
                    if ($v === null) {
                        $clauses[] = "{$col} IS NULL";
                    } else {
                        $params[] = $driver->bind($type, $v);
                        $clauses[] = "{$col} = ?";
                    }

                    break;

                case 'not':
                    if ($v === null) {
                        $clauses[] = "{$col} IS NOT NULL";
                    } else {
                        $params[] = $driver->bind($type, $v);
                        $clauses[] = "{$col} <> ?";
                    }

                    break;

                case 'in':
                case 'notIn':
                    /** @var list<mixed> $list */
                    $list = $v;
                    if ($list === []) {
                        $clauses[] = $op === 'in' ? '1=0' : '1=1';

                        break;
                    }
                    $marks = implode(', ', array_fill(0, count($list), '?'));
                    foreach ($list as $item) {
                        $params[] = $driver->bind($type, $item);
                    }
                    $clauses[] = $col . ($op === 'in' ? ' IN ' : ' NOT IN ') . "({$marks})";

                    break;

                case 'lt': case 'lte': case 'gt': case 'gte':
                    $opSql = ['lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='][$op];
                    $params[] = $driver->bind($type, $v);
                    $clauses[] = "{$col} {$opSql} ?";

                    break;

                case 'contains':
                    $params[] = '%' . $this->escapeLike((string) $v) . '%';
                    $clauses[] = "{$col} LIKE ?" . $driver->likeEscapeClause();

                    break;

                case 'startsWith':
                    $params[] = $this->escapeLike((string) $v) . '%';
                    $clauses[] = "{$col} LIKE ?" . $driver->likeEscapeClause();

                    break;

                case 'endsWith':
                    $params[] = '%' . $this->escapeLike((string) $v);
                    $clauses[] = "{$col} LIKE ?" . $driver->likeEscapeClause();

                    break;

                default:
                    throw new InvalidArgumentException("Unknown where operator '{$op}' on field '{$field}'");
            }
        }

        return '(' . implode(' AND ', $clauses) . ')';
    }

    /**
     * Compile a JSON path filter. $col is already quoted. The value carries a
     * 'path' (list of keys) plus one or more operators applied to the value at
     * that path. Comparisons run against the extracted value as text.
     *
     * @param array<string,mixed> $value
     * @param list<mixed>         $params
     */
    private function compileJsonPath(string $col, array $value, Driver $driver, array &$params): string
    {
        $rawPath = $value['path'];
        if (!is_array($rawPath) || !array_is_list($rawPath)) {
            throw new InvalidArgumentException("JSON 'path' must be a list of keys");
        }
        $path = [];
        foreach ($rawPath as $seg) {
            // Segments are embedded into the SQL path literal, so reject
            // anything that isn't a plain key — an array/object would stringify
            // to "Array"/garbage and land in the query.
            if (!is_string($seg) && !is_int($seg)) {
                throw new InvalidArgumentException("JSON 'path' segments must be string or int");
            }
            $path[] = (string) $seg;
        }

        $clauses = [];
        $textExpr = null;
        foreach ($value as $op => $v) {
            if ($op === 'path') {
                continue;
            }

            switch ($op) {
                case 'equals':
                    if ($v === null) {
                        $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' IS NULL';
                    } else {
                        $params[] = $driver->jsonComparisonText($v);
                        $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' = ?';
                    }

                    break;

                case 'not':
                    if ($v === null) {
                        $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' IS NOT NULL';
                    } else {
                        $params[] = $driver->jsonComparisonText($v);
                        $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' <> ?';
                    }

                    break;

                case 'string_contains':
                    $params[] = '%' . $this->escapeLike((string) $v) . '%';
                    $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' LIKE ?' . $driver->likeEscapeClause();

                    break;

                case 'string_starts_with':
                    $params[] = $this->escapeLike((string) $v) . '%';
                    $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' LIKE ?' . $driver->likeEscapeClause();

                    break;

                case 'string_ends_with':
                    $params[] = '%' . $this->escapeLike((string) $v);
                    $clauses[] = ($textExpr ??= $driver->jsonExtractText($col, $path)) . ' LIKE ?' . $driver->likeEscapeClause();

                    break;

                case 'array_contains':
                    [$sql, $bind] = $driver->jsonContains($col, $path, $v);
                    $params[] = $bind;
                    $clauses[] = $sql;

                    break;

                default:
                    throw new InvalidArgumentException("Unknown JSON path operator '{$op}'");
            }
        }

        if ($clauses === []) {
            throw new InvalidArgumentException("JSON 'path' filter requires at least one operator");
        }

        return '(' . implode(' AND ', $clauses) . ')';
    }

    private function escapeLike(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $s);
    }
}
