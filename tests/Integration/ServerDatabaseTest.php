<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Tests\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Polidog\Tehilim\Config;
use Polidog\Tehilim\Driver\Driver;
use Polidog\Tehilim\Driver\Drivers;
use Polidog\Tehilim\Generator\Generator;
use Polidog\Tehilim\Migration\MigrationStore;
use Polidog\Tehilim\Migration\Migrator;
use Polidog\Tehilim\Migration\SchemaSync;
use Polidog\Tehilim\Schema\Parser;

/**
 * Runs the dialect-sensitive security checks against a real server. Set
 * TEHILIM_TEST_URL (mysql://... or postgres://...) to a database whose tables
 * may all be dropped; skipped otherwise. CI runs it for MySQL and PostgreSQL.
 */
final class ServerDatabaseTest extends TestCase
{
    private const SCHEMA = <<<'TXT'
model User {
  id      Int    @id @default(autoincrement())
  email   String @unique
  note    String @default("a\\' b")
  profile Json?
  posts   Post[]
}

model Post {
  id     Int    @id @default(autoincrement())
  title  String
  userId Int
  user   User   @relation(fields: [userId], references: [id])
}
TXT;

    private string $workDir;
    private Driver $driver;

    protected function setUp(): void
    {
        $url = getenv('TEHILIM_TEST_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('TEHILIM_TEST_URL is not set');
        }
        $this->workDir = sys_get_temp_dir() . '/tehilim-server-' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0755, true);
        $this->driver = Drivers::forPdo(Config::pdo($url));
        (new SchemaSync($this->driver, Parser::parseString(self::SCHEMA)))->push();
    }

    protected function tearDown(): void
    {
        if (isset($this->workDir)) {
            $this->removeDir($this->workDir);
        }
    }

    public function testPushCanBeRepeated(): void
    {
        (new SchemaSync($this->driver, Parser::parseString(self::SCHEMA)))->push();
        self::assertContains('Post', $this->driver->listTables());
    }

    public function testHostileValuesStayValues(): void
    {
        $db = $this->client();
        $values = ["'", '"', '\\', "\\' OR 1=1 -- ", '%', '_', '`', '?', ':x'];
        foreach ($values as $v) {
            $db->user->insert(['data' => ['email' => $v]]);
        }
        foreach ($values as $v) {
            self::assertSame($v, $db->user->findUnique(['where' => ['email' => $v]])['email'] ?? null);
        }
        foreach (['%', '_', '\\'] as $v) {
            self::assertSame(
                array_values(array_filter($values, static fn (string $e): bool => str_contains($e, $v))),
                array_column($db->user->findMany(['where' => ['email' => ['contains' => $v]], 'orderBy' => ['id' => 'asc']]), 'email'),
            );
        }
    }

    public function testStringDefaultSurvivesQuotesAndBackslashes(): void
    {
        self::assertSame("a\\' b", $this->client()->user->insert(['data' => ['email' => 'a']])['note']);
    }

    public function testJsonPathKeysStayKeys(): void
    {
        $db = $this->client();
        $keys = ["it's", 'q"."z', 'back\\', "\\' OR 1=1 -- "];
        $db->user->insert(['data' => ['email' => 'a', 'profile' => array_fill_keys($keys, 'hit') + ['q' => ['z' => 'miss']]]]);
        foreach ($keys as $key) {
            self::assertSame(1, $db->user->count(['where' => ['profile' => ['path' => [$key], 'equals' => 'hit']]]), $key);
        }
    }

    public function testLooseIntegerIsRejected(): void
    {
        $db = $this->client();
        $id = $db->user->insert(['data' => ['email' => 'a']])['id'];

        $this->expectException(InvalidArgumentException::class);
        $db->user->delete(['where' => ['id' => $id . 'abc']]);
    }

    public function testMigrationWithOnlyAManualNote(): void
    {
        $pdo = $this->driver->pdo();
        foreach (['_tehilim_migrations', 'Item'] as $table) {
            $pdo->exec($this->driver->dropTableIfExistsSql($table));
        }
        $schema = $this->workDir . '/schema.tehilim';
        $migrator = new Migrator($this->driver, new MigrationStore($this->workDir . '/migrations'), $schema);

        file_put_contents($schema, 'model Item { id Int @id a Int }');
        $migrator->dev('one');
        file_put_contents($schema, 'model Item { id Int @id a String }');
        self::assertFalse($migrator->dev('two')['skipped']);
        self::assertSame([], $migrator->deploy());
    }

    private function client(): mixed
    {
        $ns = 'TehilimServer' . bin2hex(random_bytes(4));
        $out = $this->workDir . '/' . $ns;
        (new Generator(Parser::parseString(self::SCHEMA), $out, $ns))->generate();
        foreach (glob($out . '/Model/*.php') ?: [] as $file) {
            require_once $file;
        }

        require_once $out . '/TehilimClient.php';
        $class = $ns . '\TehilimClient';

        return new $class($this->driver);
    }

    private function removeDir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
