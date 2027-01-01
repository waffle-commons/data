<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Fixture;

use PDO;
use PDOException;

/**
 * An in-memory SQLite connection whose rollback fails, as on a handle whose
 * socket dropped mid-transaction. Every other call is the real driver's; the
 * rollback attempts are counted so a test can assert that one was made.
 */
final class SeveredRollbackPdo extends PDO
{
    public int $rollBackAttempts = 0;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    #[\Override]
    public function rollBack(): bool
    {
        ++$this->rollBackAttempts;

        throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    }
}
