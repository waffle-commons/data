<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Fixture;

use PDO;
use PDOException;

use function getenv;
use function is_string;

/**
 * A database of its own on the dev stack's MySQL or MariaDB server, for the tests that need the real engine. It uses
 * the root account of the stack's fixtures. Hosts come from WAFFLE_TEST_MYSQL_HOST and WAFFLE_TEST_MARIADB_HOST,
 * defaulting to the stack's services.
 */
final class MySqlSandbox
{
    public static function mySqlHost(): string
    {
        return self::host('WAFFLE_TEST_MYSQL_HOST', 'waffle-mysql');
    }

    public static function mariaDbHost(): string
    {
        return self::host('WAFFLE_TEST_MARIADB_HOST', 'waffle-mariadb');
    }

    /**
     * Creates the database afresh, with one table, and returns a connection to it.
     *
     * @throws PDOException When no server answers.
     */
    public static function create(string $host, string $database, string $table): PDO
    {
        $connection = new PDO("mysql:host={$host}", 'root', 'waffle', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection->exec("DROP DATABASE IF EXISTS {$database}");
        $connection->exec("CREATE DATABASE {$database}");
        $connection->exec("USE {$database}");
        $connection->exec($table);

        return $connection;
    }

    /**
     * A connection as an application opens one, with two changes: a lock another transaction holds fails after five
     * seconds instead of fifty, and MariaDB behaves as from 11.6.2 on, where a transaction that has read may no
     * longer write a record another one changed since (innodb_snapshot_isolation).
     *
     * @param array<int, bool|int> $options
     *
     * @throws PDOException When no server answers.
     */
    public static function connect(string $host, string $database, array $options = []): PDO
    {
        $connection = new PDO("mysql:host={$host};dbname={$database}", 'root', 'waffle', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ] + $options);
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 5');
        $setting = $connection->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");
        if ($setting !== false && $setting->fetchAll() !== []) {
            $connection->exec('SET SESSION innodb_snapshot_isolation = ON');
        }

        return $connection;
    }

    private static function host(string $variable, string $default): string
    {
        $host = getenv($variable);

        return is_string($host) && $host !== '' ? $host : $default;
    }
}
