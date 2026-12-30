<?php

declare(strict_types=1);

namespace Polidog\Tehilim;

use InvalidArgumentException;
use PDO;
use SensitiveParameter;

/**
 * URL → PDO convenience. Accepts:
 *   - sqlite:./file.sqlite, sqlite::memory:, sqlite:/abs/path.sqlite
 *   - mysql://user:pass@host[:port]/db
 *   - postgres://user:pass@host[:port]/db, postgresql://..., pgsql://...
 *     (PostgreSQL URLs accept libpq options such as ?sslmode=verify-full;
 *     any other option is rejected rather than ignored)
 *   - Native PDO DSNs (mysql:host=...;dbname=..., pgsql:host=...;dbname=...)
 *
 * Bring your own PDO with TehilimClient::fromPdo() if you need finer control
 * over attributes (charset, timezone, persistent connections, etc.).
 */
final class Config
{
    private const PGSQL_OPTIONS = [
        'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl', 'connect_timeout', 'application_name',
    ];

    public static function pdo(
        #[SensitiveParameter]
        string $url,
        ?string $user = null,
        #[SensitiveParameter]
        ?string $password = null,
    ): PDO {
        // Checked before the native DSNs: "mysql://" also starts with "mysql:".
        if (preg_match('#^(mysql|postgres|postgresql|pgsql)://#', $url) === 1) {
            return self::fromServerUrl($url, $user, $password);
        }
        if (preg_match('#^(sqlite|mysql|pgsql):#', $url) === 1) {
            return new PDO($url, $user, $password);
        }

        throw new InvalidArgumentException('Unsupported database URL: ' . self::redact($url));
    }

    /**
     * The URL without its credentials, safe for logs and error messages.
     */
    public static function redact(#[SensitiveParameter] string $url): string
    {
        if (preg_match('#^[^:/]*://#', $url) !== 1) {
            // Native DSN: only ";" separates parameters.
            return preg_replace('/\b(password|pwd)=[^;]*/i', '$1=***', $url) ?? '***';
        }

        // Greedy up to the last "@" so a password with an unescaped "/" or "@"
        // is covered as well. Any scheme: unsupported URLs are reported too.
        $url = preg_replace('#^([^:/]*)://.*@#s', '$1://***@', $url) ?? '***';

        return preg_replace('/\b(password|pwd)=[^&]*/i', '$1=***', $url) ?? '***';
    }

    private static function fromServerUrl(
        #[SensitiveParameter]
        string $url,
        ?string $user,
        #[SensitiveParameter]
        ?string $password,
    ): PDO {
        $pattern = '#^(\w+)://(?:([^:@/]+)(?::([^@/]*))?@)?([^:/?@]+)(?::(\d+))?/([^/?\#]+)(?:\?([^\#]*))?$#D';
        if (preg_match($pattern, $url, $m) !== 1) {
            throw new InvalidArgumentException(
                'Cannot parse database URL: ' . self::redact($url)
                . ' (percent-encode special characters in the user name and password)',
            );
        }
        $driver = $m[1] === 'mysql' ? 'mysql' : 'pgsql';
        $dsn = [
            'host' => rawurldecode($m[4]),
            'dbname' => rawurldecode($m[6]),
        ];
        if ($m[5] !== '') {
            $dsn['port'] = $m[5];
        }
        if ($driver === 'mysql') {
            $dsn['charset'] = 'utf8mb4';
        }

        parse_str($m[7] ?? '', $options);
        foreach ($options as $name => $value) {
            // Never drop an option silently: ignoring "sslmode=require" would
            // quietly connect without TLS.
            if ($driver !== 'pgsql' || !in_array($name, self::PGSQL_OPTIONS, true) || !is_string($value)) {
                throw new InvalidArgumentException(
                    "Unsupported option '{$name}' in the database URL; build the PDO yourself and use fromPdo() instead",
                );
            }
            $dsn[$name] = $value;
        }

        $parts = [];
        foreach ($dsn as $key => $value) {
            // These would start another DSN parameter.
            if (preg_match('/[;\s\'"\\\\\x00]/', $value) === 1) {
                throw new InvalidArgumentException("Invalid character in the '{$key}' part of the database URL");
            }
            $parts[] = "{$key}={$value}";
        }

        return new PDO(
            $driver . ':' . implode(';', $parts),
            $user ?? ($m[2] !== '' ? rawurldecode($m[2]) : null),
            $password ?? ($m[3] !== '' ? rawurldecode($m[3]) : null),
        );
    }
}
