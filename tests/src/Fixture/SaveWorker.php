<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Fixture;

use PDO;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Data\Compiler\SQLCompiler;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Compiler\SQLWriteCompiler;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Data\Repository\SQLRepository;

/**
 * One process of MySqlSaveConcurrencyTest: it connects first, waits for the instant every worker shares, then saves the
 * same identities as the others, each inside a transaction that stays open a little, as a request's does.
 */
final class SaveWorker
{
    /**
     * @return string "<saves done> <1 when the worker was waiting before the shared instant, else 0>"
     *
     * @throws DatabaseExceptionInterface When a save fails: none may.
     */
    public static function run(string $host, string $database, int $worker, int $saves, float $startAt): string
    {
        $connection = MySqlSandbox::connect($host, $database);
        $pool = new PDOConnectionPool(static fn(): PDO => $connection);
        $pool->beginRequestScope();
        $repository = new SQLRepository(
            $pool,
            PersonRow::class,
            new SQLCompiler(SQLDialect::MySQL),
            new PersonMapper(),
            new SQLWriteCompiler(SQLDialect::MySQL),
        );

        $waited = microtime(true) < $startAt;
        while (microtime(true) < $startAt) {
            usleep(100);
        }

        for ($id = 1; $id <= $saves; $id++) {
            $connection->beginTransaction();
            $repository->save(new PersonRow($id, "worker {$worker}, save {$id}", (float) $worker));
            usleep(1_000);
            $connection->commit();
        }

        return sprintf('%d %d', $saves, $waited ? 1 : 0);
    }
}
