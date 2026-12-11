<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use PDO;
use PDOException;
use PDOStatement;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use Waffle\Commons\Data\Exception\DatabaseException;

use function spl_object_id;

/**
 * The {@see PDOConnectionPool}'s prepared-statement cache: connection id → (SQL →
 * handle). Repeated calls with the same SQL on the same connection return the
 * same compiled handle, sparing the round trip. The pool clears it on
 * {@see PDOConnectionPool::reset()} and forgets a connection it discards, so a
 * handle never crosses a request boundary or outlives its connection.
 *
 * @internal A collaborator of {@see PDOConnectionPool}; not part of the component's
 *           public API.
 */
final class PreparedStatementCache implements ResettableInterface
{
    /** @var array<int, array<string, PDOStatement>> */
    private array $statements = [];

    /**
     * @throws DatabaseException When the statement cannot be prepared.
     */
    public function prepare(PDO $pdo, string $sql): PDOStatement
    {
        $id = spl_object_id($pdo);
        $cached = $this->statements[$id][$sql] ?? null;
        if ($cached instanceof PDOStatement) {
            return $cached;
        }

        try {
            $statement = $pdo->prepare($sql);
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to prepare statement.');
        }

        if ($statement === false) {
            throw new DatabaseException('Failed to prepare statement.');
        }

        $cache = $this->statements[$id] ?? [];
        $cache[$sql] = $statement;
        $this->statements[$id] = $cache;

        return $statement;
    }

    /** Drop every statement bound to a discarded connection. */
    public function forget(int $connectionId): void
    {
        unset($this->statements[$connectionId]);
    }

    #[\Override]
    public function reset(): void
    {
        $this->statements = [];
    }
}
