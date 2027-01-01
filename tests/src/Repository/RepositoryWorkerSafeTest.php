<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Repository;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Waffle\Commons\Data\Repository\CassandraRepository;
use Waffle\Commons\Data\Repository\FirestoreRepository;
use Waffle\Commons\Data\Repository\GraphQLRepository;
use Waffle\Commons\Data\Repository\JsonFileRepository;
use Waffle\Commons\Data\Repository\KeyValueRepository;
use Waffle\Commons\Data\Repository\MongoRepository;
use Waffle\Commons\Data\Repository\SQLRepository;

/**
 * An application registers a repository as a shared container instance. A container locks on every
 * boot (D-076), and its dev-mode compliance scan (DIAG-02) refuses a shared service's mutable
 * property unless it carries #[WorkerSafe]. Each repository's query tracer is set once: by the
 * constructor, or on the fresh clone withTracer() returns.
 */
final class RepositoryWorkerSafeTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function repositories(): iterable
    {
        yield 'cassandra' => [CassandraRepository::class];
        yield 'firestore' => [FirestoreRepository::class];
        yield 'graphql' => [GraphQLRepository::class];
        yield 'json file' => [JsonFileRepository::class];
        yield 'key-value' => [KeyValueRepository::class];
        yield 'mongo' => [MongoRepository::class];
        yield 'sql' => [SQLRepository::class];
    }

    /**
     * @param class-string $repository
     */
    #[DataProvider('repositories')]
    public function testTheQueryTracerIsWorkerSafeSoAContainerMayShareTheRepository(string $repository): void
    {
        $property = new ReflectionProperty($repository, 'queryTracer');

        static::assertCount(1, $property->getAttributes(WorkerSafe::class));
    }
}
