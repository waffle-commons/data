<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Driver\Mongo;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query as MongoQuery;
use Waffle\Commons\Data\Compiler\CompiledMongoQuery;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Hydrator\RowNormaliser;

/**
 * Live document adapter over the MongoDB extension (`ext-mongodb`).
 *
 * Holds only an immutable {@see Manager} (the extension manages its own
 * connection pool across worker requests) and translates a
 * {@see CompiledMongoQuery} into a native driver query. Documents are read with
 * an array type map and validated into flat scalar rows; `_id` is excluded by
 * default because the SQR row model is flat scalars and a BSON `ObjectId` would
 * (rightly) be rejected as a poisoned value — store an explicit scalar id field
 * instead. Every driver failure is rethrown as a {@see DatabaseException}
 * (RFC-022 §7.3).
 *
 * Every find carries a server time limit (`maxTimeMS`), so a query the server
 * cannot answer quickly, a costly `$regex` on a large collection for one, is
 * stopped by the server rather than holding its CPU and the worker.
 */
final class MongoDriverSession implements MongoSessionInterface
{
    /** The default server time limit of a find, in milliseconds. */
    public const int DEFAULT_MAX_TIME_MS = 30_000;

    /**
     * @param int $maxTimeMs Server time limit of each find, in milliseconds
     *                       (`maxTimeMS`); 0 sets none.
     *
     * @throws DatabaseException When $maxTimeMs is negative.
     */
    public function __construct(
        private readonly Manager $manager,
        private readonly string $database,
        private readonly RowNormaliser $normaliser = new RowNormaliser(),
        private readonly int $maxTimeMs = self::DEFAULT_MAX_TIME_MS,
    ) {
        if ($maxTimeMs < 0) {
            throw new DatabaseException('The Mongo find time limit cannot be negative.');
        }
    }

    /**
     * @return list<array<string, int|float|string|bool|null>>
     *
     * @throws DatabaseException When the query fails, runs past the time limit,
     *         or a document is not a flat scalar row.
     */
    #[\Override]
    #[WorkerSafe(
        reason: 'the cursor is created by this call for this query only; setTypeMap() configures that local cursor',
    )]
    public function find(CompiledMongoQuery $query): array
    {
        $options = $this->options($query);

        try {
            $cursor = $this->manager->executeQuery(
                $this->database . '.' . $query->collection,
                new MongoQuery($query->filter, $options),
            );
            $cursor->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
            $documents = $cursor->toArray();
        } catch (MongoDriverException $error) {
            throw DatabaseException::fromThrowable($error, 'MongoDB query failed.');
        }

        return $this->normaliser->normaliseAll($documents);
    }

    /**
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws DatabaseException When the write fails.
     */
    #[\Override]
    public function insert(string $collection, array $row): void
    {
        $bulk = new BulkWrite();
        $bulk->insert($row);

        $this->commit($collection, $bulk, 'MongoDB insert failed.');
    }

    /**
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws DatabaseException When the write fails.
     */
    #[\Override]
    public function upsert(string $collection, string $idField, int|string $id, array $row): void
    {
        $bulk = new BulkWrite();
        $bulk->update([$idField => $id], ['$set' => $row], ['upsert' => true]);

        $this->commit($collection, $bulk, 'MongoDB upsert failed.');
    }

    /**
     * @throws DatabaseException When the write fails.
     */
    #[\Override]
    public function deleteOne(string $collection, string $idField, int|string $id): void
    {
        $bulk = new BulkWrite();
        $bulk->delete([$idField => $id], ['limit' => 1]);

        $this->commit($collection, $bulk, 'MongoDB delete failed.');
    }

    /**
     * @throws DatabaseException When the bulk write fails.
     */
    private function commit(string $collection, BulkWrite $bulk, string $message): void
    {
        try {
            $this->manager->executeBulkWrite($this->database . '.' . $collection, $bulk);
        } catch (MongoDriverException $error) {
            throw DatabaseException::fromThrowable($error, $message);
        }
    }

    /**
     * Build the native find options, always excluding the BSON `_id` (allowed
     * alongside field inclusions) so the result is a flat scalar row.
     *
     * @return array<string, array<string, int>|int>
     */
    private function options(CompiledMongoQuery $query): array
    {
        $options = ['projection' => [...$query->options->projection, '_id' => 0]];

        if ($query->options->sort !== []) {
            $options['sort'] = $query->options->sort;
        }

        if ($query->options->limit !== null) {
            $options['limit'] = $query->options->limit;
        }

        if ($query->options->skip !== null) {
            $options['skip'] = $query->options->skip;
        }

        if ($this->maxTimeMs > 0) {
            $options['maxTimeMS'] = $this->maxTimeMs;
        }

        return $options;
    }
}
