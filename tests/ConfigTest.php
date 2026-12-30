<?php

declare(strict_types=1);

namespace Polidog\Tehilim\Tests;

use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Polidog\Tehilim\Config;

final class ConfigTest extends TestCase
{
    #[DataProvider('rejectedUrls')]
    public function testRejectsUrlWithoutLeakingCredentials(string $url): void
    {
        try {
            Config::pdo($url);
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString('cret', $e->getMessage());
        }
    }

    /** @return iterable<string,array{string}> */
    public static function rejectedUrls(): iterable
    {
        yield 'unescaped slash in password' => ['postgres://u:se/cret@h/db'];

        yield 'scheme with punctuation' => ['postgresql+psycopg2://u:secret@h/db'];

        yield 'unknown scheme' => ['oracle://u:secret@h/db'];

        yield 'unsupported option' => ['postgres://u:secret@h/db?sslmod=require'];

        yield 'mysql option' => ['mysql://u:secret@h/db?ssl=1'];

        yield 'dsn injection' => ['postgres://u:secret@h/db;host=evil'];

        yield 'encoded dsn injection' => ['mysql://u:secret@h/db%3Bunix_socket=evil'];
    }

    public function testRedact(): void
    {
        self::assertSame('mysql://***@h/db', Config::redact('mysql://u:p/a@ss@h/db'));
        self::assertSame('pgsql:host=h;password=***;dbname=d', Config::redact('pgsql:host=h;password=x;dbname=d'));
        self::assertSame('pgsql:host=h;password=***;dbname=d', Config::redact('pgsql:host=h;password=se&cret;dbname=d'));
        self::assertSame('sqlite:./dev.sqlite', Config::redact('sqlite:./dev.sqlite'));
    }

    public function testMysqlUrlConnectsToTheGivenHost(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_mysql not installed');
        }

        // Port 1 refuses the connection; the point is that TCP is attempted
        // there, not a default local socket (error 2002 "No such file").
        try {
            Config::pdo('mysql://u:p@127.0.0.1:1/db');
            self::fail('connected');
        } catch (PDOException $e) {
            self::assertStringContainsString('refused', $e->getMessage());
        }
    }
}
