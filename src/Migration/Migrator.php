<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Migration;

use DateTimeImmutable;
use PDO;
use Polidog\Tehilim\Driver\Driver;
use Polidog\Tehilim\Schema\Ast\Schema as SchemaAst;
use Polidog\Tehilim\Schema\Parser;
use RuntimeException;
use Throwable;

final class Migrator
{
    private const TRACKING_TABLE = '_tehilim_migrations';

    public function __construct(
        public readonly Driver $driver,
        public readonly MigrationStore $store,
        public readonly string $schemaPath,
    ) {}

    /**
     * Diff schema.tehilim against the last snapshot, write a new migration
     * file, apply it, record it, and snapshot.
     *
     * @return array{id:string, path:string, statements:int, skipped:bool}
     */
    public function dev(string $slug, ?DateTimeImmutable $now = null): array
    {
        $newSchemaSrc = $this->readSchemaSource();
        $newSchema = Parser::parseString($newSchemaSrc);
        $oldSchemaSrc = $this->store->snapshotSchema();
        $oldSchema = $oldSchemaSrc === '' ? new SchemaAst() : Parser::parseString($oldSchemaSrc);

        $statements = (new SchemaDiff())->diff($oldSchema, $newSchema, $this->driver);
        $statements = array_values(array_filter($statements, static fn (string $s): bool => trim($s) !== ''));

        if ($statements === []) {
            return ['id' => '', 'path' => '', 'statements' => 0, 'skipped' => true];
        }

        $id = MigrationStore::newId($slug, $now);
        $path = $this->store->writeMigration($id, $statements);

        $this->ensureTracking();
        // Same path as deploy(), so `-- MANUAL:` notes never reach the server.
        $sql = implode("\n", $statements);
        $this->applyStatements($this->splitSql($sql));
        $this->record($id, $sql);

        $this->store->writeSnapshot($newSchemaSrc);

        return ['id' => $id, 'path' => $path, 'statements' => count($statements), 'skipped' => false];
    }

    /**
     * Apply every migration file not yet recorded in the tracking table.
     *
     * @return list<string> ids that were applied
     */
    public function deploy(): array
    {
        $this->ensureTracking();
        $applied = $this->appliedChecksums();
        $ids = $this->store->listMigrations();

        // Check everything before applying anything.
        foreach ($ids as $id) {
            if (isset($applied[$id]) && !$this->checksumMatches($applied[$id], $this->store->readMigrationSql($id))) {
                throw new RuntimeException(
                    "Migration {$id} was modified after it was applied to this database. Restore the file or add a new migration; "
                    . "on a development database you can also run 'migrate reset'.",
                );
            }
        }

        $done = [];
        foreach ($ids as $id) {
            if (isset($applied[$id])) {
                continue;
            }
            $sql = $this->store->readMigrationSql($id);
            $statements = $this->splitSql($sql);
            $this->applyStatements($statements);
            $this->record($id, $sql);
            $done[] = $id;
        }

        return $done;
    }

    /**
     * @return list<array{id:string, applied:bool}>
     */
    public function status(): array
    {
        $this->ensureTracking();
        $applied = $this->appliedChecksums();
        $out = [];
        foreach ($this->store->listMigrations() as $id) {
            $out[] = ['id' => $id, 'applied' => isset($applied[$id])];
        }

        return $out;
    }

    /**
     * Drop every table tracked by the snapshot (plus the tracking table) and
     * re-apply all migrations.
     */
    public function reset(): void
    {
        $snap = $this->store->snapshotSchema();
        if ($snap !== '') {
            $schema = Parser::parseString($snap);
            foreach (array_reverse(TableBuilder::fromSchema($schema)) as $t) {
                $this->run($this->driver->dropTableIfExistsSql($t->name));
            }
        }
        $this->run($this->driver->dropTableIfExistsSql(self::TRACKING_TABLE));
        $this->deploy();
    }

    private function readSchemaSource(): string
    {
        $src = @file_get_contents($this->schemaPath);
        if ($src === false) {
            throw new RuntimeException("Cannot read schema: {$this->schemaPath}");
        }

        return $src;
    }

    /**
     * dev() records the checksum without the file's trailing newline while
     * deploy() records the whole file; line endings may change on checkout.
     */
    private function checksumMatches(string $recorded, string $sql): bool
    {
        $lf = str_replace("\r\n", "\n", $sql);

        return array_any(
            [$sql, $lf, rtrim($lf, "\n"), str_replace("\n", "\r\n", $lf)],
            static fn (string $s): bool => hash_equals($recorded, hash('sha256', $s)),
        );
    }

    /** @return array<string,string> migration id => recorded checksum */
    private function appliedChecksums(): array
    {
        $pdo = $this->driver->pdo();
        $sql = sprintf(
            'SELECT %s, %s FROM %s ORDER BY %s',
            $this->driver->quoteIdent('id'),
            $this->driver->quoteIdent('checksum'),
            $this->driver->quoteIdent(self::TRACKING_TABLE),
            $this->driver->quoteIdent('id'),
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        /** @var array<string,string> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        return $rows;
    }

    private function ensureTracking(): void
    {
        $table = new TableDef(
            name: self::TRACKING_TABLE,
            columns: [
                new ColumnDef(name: 'id', phpType: 'string', nullable: false),
                new ColumnDef(name: 'applied_at', phpType: 'string', nullable: false),
                new ColumnDef(name: 'checksum', phpType: 'string', nullable: false),
            ],
            primaryKey: 'id',
        );
        $this->run($this->driver->createTableIfNotExistsSql($table));
    }

    /** @param list<string> $statements */
    private function applyStatements(array $statements): void
    {
        // MySQL auto-commits each DDL statement, so a wrapping transaction
        // cannot roll a half-applied migration back. Run statements directly
        // there rather than pretend the apply is atomic.
        if (!$this->driver->supportsTransactionalDdl()) {
            $this->runStatements($statements);

            return;
        }

        $pdo = $this->driver->pdo();
        $pdo->beginTransaction();

        try {
            $this->runStatements($statements);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }

    /** @param list<string> $statements */
    private function runStatements(array $statements): void
    {
        foreach ($statements as $sql) {
            $sql = trim($sql);
            if ($sql !== '' && $sql !== ';') {
                $this->run($sql);
            }
        }
    }

    private function record(string $id, string $sql): void
    {
        $pdo = $this->driver->pdo();
        $sqlInsert = sprintf(
            'INSERT INTO %s (%s, %s, %s) VALUES (?, ?, ?)',
            $this->driver->quoteIdent(self::TRACKING_TABLE),
            $this->driver->quoteIdent('id'),
            $this->driver->quoteIdent('applied_at'),
            $this->driver->quoteIdent('checksum'),
        );
        $stmt = $pdo->prepare($sqlInsert);
        $stmt->execute([
            $id,
            (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            hash('sha256', $sql),
        ]);
    }

    private function run(string $sql): void
    {
        $stmt = $this->driver->pdo()->prepare($sql);
        $stmt->execute();
    }

    /**
     * Split a SQL file into individual statements at top-level semicolons,
     * dropping `--` line comments. Naive but sufficient for our generated DDL.
     *
     * @return list<string>
     */
    private function splitSql(string $sql): array
    {
        $statements = [];
        $buf = '';
        $inString = false;
        $stringChar = '';
        $len = strlen($sql);

        for ($i = 0; $i < $len; ++$i) {
            $c = $sql[$i];
            if (!$inString && $c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $i += strcspn($sql, "\n", $i) - 1;

                continue;
            }
            $buf .= $c;
            if ($inString) {
                if ($c === $stringChar) {
                    $inString = false;
                }

                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $inString = true;
                $stringChar = $c;

                continue;
            }
            if ($c === ';') {
                $statements[] = $buf;
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            $statements[] = $buf;
        }

        return $statements;
    }
}
