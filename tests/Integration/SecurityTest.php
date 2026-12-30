<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Tests\Integration;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Polidog\Tehilim\Client\Rollback;
use Polidog\Tehilim\Driver\Drivers;
use Polidog\Tehilim\Driver\MySqlDriver;
use Polidog\Tehilim\Generator\Generator;
use Polidog\Tehilim\Migration\ColumnDef;
use Polidog\Tehilim\Migration\MigrationStore;
use Polidog\Tehilim\Migration\Migrator;
use Polidog\Tehilim\Migration\SchemaSync;
use Polidog\Tehilim\Migration\TableDef;
use Polidog\Tehilim\Schema\Introspector;
use Polidog\Tehilim\Schema\Parser;
use Polidog\Tehilim\Schema\SchemaPrinter;
use RuntimeException;

/**
 * Regression tests for the security review: each test fails on v0.1.0.
 */
final class SecurityTest extends TestCase
{
    private const SCHEMA = <<<'TXT'
model User {
  id       Int     @id @default(autoincrement())
  email    String  @unique
  password String
  token    String?
  tags     Tag[]
  posts    Post[]
}

model Tag {
  id    Int    @id @default(autoincrement())
  name  String
  users User[]
}

model Post {
  id     Int    @id @default(autoincrement())
  title  String
  userId Int
  user   User   @relation(fields: [userId], references: [id])
}

model Member {
  orgId  Int
  userId Int
  role   String

  @@id([orgId, userId])
}

model Log {
  category String
}
TXT;

    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/tehilim-sec-' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->workDir);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function unsafeUniqueWheres(): iterable
    {
        yield 'empty' => [[]];

        yield 'operator' => [['email' => ['not' => 'x']]];

        yield 'null' => [['email' => null]];

        yield 'logical operator' => [['OR' => [['email' => 'a@x']]]];

        yield 'non-unique column' => [['password' => 'secret']];
    }

    /** @param array<string,mixed> $where */
    #[DataProvider('unsafeUniqueWheres')]
    public function testSingleRowOperationsRequireAUniqueKey(array $where): void
    {
        $db = $this->seeded();
        $calls = [
            'findUnique' => ['where' => $where],
            'update' => ['where' => $where, 'data' => ['password' => 'hacked']],
            'delete' => ['where' => $where],
            'upsert' => ['where' => $where, 'update' => ['password' => 'hacked'], 'insert' => ['email' => 'z', 'password' => 'z']],
        ];
        foreach ($calls as $method => $args) {
            try {
                $db->user->{$method}($args);
                self::fail("{$method} accepted an unsafe where");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($method, $e->getMessage());
            }
        }
        self::assertSame(3, $db->user->count(['where' => ['password' => 'secret']]));
    }

    public function testUniqueKeyMayBeCompositeOrNarrowedFurther(): void
    {
        $db = $this->seeded();
        $db->member->insert(['data' => ['orgId' => 1, 'userId' => 2, 'role' => 'admin']]);

        self::assertNotNull($db->member->findUnique(['where' => ['orgId' => 1, 'userId' => 2]]));
        self::assertNull($db->user->findUnique(['where' => ['email' => 'a@x', 'password' => 'wrong']]));

        $this->expectException(InvalidArgumentException::class);
        $db->member->delete(['where' => ['orgId' => 1]]);
    }

    public function testModelWithoutUniqueKeyRejectsSingleRowOperations(): void
    {
        $db = $this->seeded();
        $db->log->insertMany(['data' => [['category' => 'x'], ['category' => 'x']]]);

        try {
            $db->log->delete(['where' => ['category' => 'x']]);
            self::fail('delete accepted a non-unique filter');
        } catch (InvalidArgumentException) {
            self::assertSame(2, $db->log->count());
        }
    }

    public function testMalformedLogicalGroupsAreRejected(): void
    {
        $db = $this->seeded();
        foreach ([['AND' => 'x'], ['OR' => 'x'], ['NOT' => 'x'], ['AND' => ['x']]] as $where) {
            try {
                $db->user->deleteMany(['where' => $where]);
                self::fail('malformed group accepted');
            } catch (InvalidArgumentException) {
                self::assertSame(3, $db->user->count());
            }
        }
    }

    public function testUnknownWhereColumnIsRejectedInsteadOfMatchingEverything(): void
    {
        $db = $this->seeded();

        try {
            $db->user->deleteMany(['where' => ['nope' => 'nope']]);
            self::fail('unknown column accepted');
        } catch (InvalidArgumentException) {
            self::assertSame(3, $db->user->count());
        }
    }

    public function testEmptyFiltersNeverWiden(): void
    {
        $db = $this->seeded();
        self::assertSame(0, $db->user->count(['where' => ['OR' => []]]));
        self::assertSame(3, $db->user->count(['where' => ['AND' => []]]));

        $this->expectException(InvalidArgumentException::class);
        $db->user->count(['where' => ['email' => []]]);
    }

    /** @return iterable<string,array{array<mixed>}> */
    public static function badReads(): iterable
    {
        yield 'mistyped select' => [['select' => ['emial']]];

        yield 'mistyped select map' => [['select' => ['id' => true, 'emial' => true]]];

        yield 'select that excludes everything' => [['select' => ['password' => false]]];

        yield 'unknown orderBy' => [['orderBy' => ['nope' => 'asc']]];

        yield 'negative take' => [['take' => -1]];

        yield 'non-numeric take' => [['take' => 'all']];

        yield 'negative skip' => [['take' => 1, 'skip' => -1]];

        yield 'non-integer id' => [['where' => ['id' => '1abc']]];
    }

    /** @param array<mixed> $args */
    #[DataProvider('badReads')]
    public function testInvalidReadArgumentsAreRejected(array $args): void
    {
        $db = $this->seeded();
        $this->expectException(InvalidArgumentException::class);
        $db->user->findMany($args);
    }

    public function testIncludeKeepsCallerFilterOnTheRelationKey(): void
    {
        $db = $this->seeded();
        $public = $db->tag->insert(['data' => ['name' => 'public']]);
        $secret = $db->tag->insert(['data' => ['name' => 'secret']]);
        $user = $db->user->insert(['data' => [
            'email' => 'd@x',
            'password' => 'p',
            'tags' => ['connect' => [['id' => $public['id']], ['id' => $secret['id']]]],
        ]]);
        $db->post->insert(['data' => ['title' => 't', 'userId' => $user['id']]]);

        $row = $db->user->findUnique([
            'where' => ['id' => $user['id']],
            'include' => [
                'tags' => ['where' => ['id' => $public['id']]],
                'posts' => ['where' => ['userId' => 9999]],
            ],
        ]);
        self::assertSame(['public'], array_column($row['tags'], 'name'));
        self::assertSame([], $row['posts']);
    }

    public function testRollbackDiscardsReadsCachedInsideTheTransaction(): void
    {
        $db = $this->seeded();
        $where = ['where' => ['email' => 'a@x']];
        $elevate = static function ($db) use ($where): never {
            $db->user->update($where + ['data' => ['token' => 'admin']]);
            $db->user->cached()->findUnique($where);

            throw new Rollback();
        };

        $db->transaction($elevate);
        self::assertNull($db->user->cached()->findUnique($where)['token']);

        $db->transaction(static function ($db) use ($elevate, $where): void {
            $db->transaction($elevate);
            self::assertNull($db->user->cached()->findUnique($where)['token']);
        });
    }

    public function testPullRejectsTableNamesHoldingSchemaSyntax(): void
    {
        $driver = Drivers::forPdo($pdo = new PDO('sqlite::memory:'));
        $evil = "Zed {\n id Int @id\n @@map(\"x'.print('PWNED').'\")\n}\nmodel Rest";
        $pdo->exec('CREATE TABLE ' . $driver->quoteIdent($evil) . ' (id INTEGER PRIMARY KEY)');

        $this->expectException(RuntimeException::class);
        (new SchemaPrinter())->print((new Introspector($driver))->introspect());
    }

    public function testMappedTableNameIsEscapedInGeneratedCode(): void
    {
        $name = "x'.print('PWNED').'";
        $ns = 'TehilimSecMap' . bin2hex(random_bytes(4));
        $this->generate('model Zed { id Int @id @@map("' . $name . '") }', $ns);

        $driver = Drivers::forPdo($pdo = new PDO('sqlite::memory:'));
        $pdo->exec('CREATE TABLE ' . $driver->quoteIdent($name) . ' (id INTEGER PRIMARY KEY)');
        $class = $ns . '\TehilimClient';

        $this->expectOutputString('');
        self::assertSame(0, (new $class($driver))->zed->count());
    }

    /** @return iterable<string,array{string,string}> */
    public static function unsafeGeneratorInput(): iterable
    {
        yield 'docblock breakout' => ['model Q { id Int @id a String @map("a*/ evil(); /*") }', 'App'];

        yield 'quote in column' => ['model Q { id Int @id a String @map("a\'") }', 'App'];

        yield 'namespace' => ['model Q { id Int @id }', 'App; evil();'];
    }

    #[DataProvider('unsafeGeneratorInput')]
    public function testGeneratorRejectsUnsafeNames(string $schema, string $namespace): void
    {
        $this->expectException(RuntimeException::class);
        (new Generator(Parser::parseString($schema), $this->workDir . '/out', $namespace))->generate();
    }

    public function testMysqlLiteralsDoNotDependOnBackslashEscapes(): void
    {
        $d = new MySqlDriver(new PDO('sqlite::memory:'));
        $sql = $d->createTableSql(new TableDef('T', [
            new ColumnDef(name: 'v', phpType: 'string', nullable: false, default: '\\'),
        ]));
        self::assertStringContainsString("DEFAULT _utf8mb4 X'5c'", $sql);

        // The JSON path keeps the quotes inside the key.
        self::assertStringContainsString(
            "_utf8mb4 X'" . bin2hex('$."a\".\"b"') . "'",
            $d->jsonExtractText('`p`', ['a"."b']),
        );
    }

    public function testMigrationRunsStatementsThatFollowAComment(): void
    {
        [$migrator, $pdo] = $this->migrator("CREATE TABLE a(id int);\n-- it's; a note\nCREATE TABLE b(id int);\nCREATE TABLE `c--d`(id int);\n-- end\n");
        $migrator->deploy();
        self::assertContains('b', Drivers::forPdo($pdo)->listTables());
        self::assertContains('c--d', Drivers::forPdo($pdo)->listTables());
        self::assertSame([], $migrator->deploy());
    }

    public function testDeployRefusesMigrationsEditedAfterBeingApplied(): void
    {
        [$migrator] = $this->migrator("CREATE TABLE a(id int);\n");
        $migrator->deploy();
        $file = $this->workDir . '/migrations/20200101_a/migration.sql';

        file_put_contents($file, "CREATE TABLE a(id int);\r\n");
        self::assertSame([], $migrator->deploy(), 'line endings alone are not an edit');

        // The other direction: applied from a CRLF checkout, then LF.
        file_put_contents($file, "CREATE TABLE a(id int);\n");
        [$crlf] = $this->migrator("CREATE TABLE a(id int);\r\n");
        $crlf->deploy();
        file_put_contents($file, "CREATE TABLE a(id int);\n");
        self::assertSame([], $crlf->deploy());

        file_put_contents($file, "DROP TABLE a;\n");
        $this->expectException(RuntimeException::class);
        $migrator->deploy();
    }

    public function testDeployAcceptsMigrationsAppliedByDev(): void
    {
        file_put_contents($this->workDir . '/schema.tehilim', self::SCHEMA);
        $driver = Drivers::forPdo(new PDO('sqlite::memory:'));
        $migrator = new Migrator($driver, new MigrationStore($this->workDir . '/migrations'), $this->workDir . '/schema.tehilim');
        $migrator->dev('init');
        self::assertSame([], $migrator->deploy());
    }

    /** @return array{Migrator,PDO} */
    private function migrator(string $sql): array
    {
        if (!is_dir($this->workDir . '/migrations/20200101_a')) {
            mkdir($this->workDir . '/migrations/20200101_a', 0755, true);
        }
        file_put_contents($this->workDir . '/migrations/20200101_a/migration.sql', $sql);
        $pdo = new PDO('sqlite::memory:');

        return [
            new Migrator(Drivers::forPdo($pdo), new MigrationStore($this->workDir . '/migrations'), $this->workDir . '/s'),
            $pdo,
        ];
    }

    private function seeded(): mixed
    {
        $ns = 'TehilimSec' . bin2hex(random_bytes(4));
        $schema = $this->generate(self::SCHEMA, $ns);
        $driver = Drivers::forPdo(new PDO('sqlite::memory:'));
        (new SchemaSync($driver, $schema))->push();
        $class = $ns . '\TehilimClient';
        $db = new $class($driver);
        foreach (['a@x', 'b@x', 'c@x'] as $email) {
            $db->user->insert(['data' => ['email' => $email, 'password' => 'secret']]);
        }

        return $db;
    }

    private function generate(string $source, string $namespace): \Polidog\Tehilim\Schema\Ast\Schema
    {
        $schema = Parser::parseString($source);
        $out = $this->workDir . '/' . $namespace;
        (new Generator($schema, $out, $namespace))->generate();
        foreach (glob($out . '/Model/*.php') ?: [] as $file) {
            require_once $file;
        }

        require_once $out . '/TehilimClient.php';

        return $schema;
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
