<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Fixture;

use PDOException;
use PDOStatement;

/**
 * A statement class (`PDO::ATTR_STATEMENT_CLASS`) whose cursor cannot be
 * closed, as when the server drops the connection while a result set is still
 * open. Executing and fetching are the real driver's.
 */
final class UnclosableCursorStatement extends PDOStatement
{
    #[\Override]
    public function closeCursor(): bool
    {
        throw new PDOException('SQLSTATE[HY000]: General error: 2013 Lost connection to server during query');
    }
}
