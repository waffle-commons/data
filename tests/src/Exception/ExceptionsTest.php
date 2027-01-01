<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Exception;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Contracts\Data\Exception\SecurityPathViolationExceptionInterface;
use Waffle\Commons\Contracts\Data\Exception\UnauthenticatedAccessExceptionInterface;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Exception\SecurityPathViolationException;
use Waffle\Commons\Data\Exception\UnauthenticatedAccessException;
use Waffle\Commons\Data\Exception\ValidationException;
use WaffleTests\Commons\Data\AbstractTestCase;

#[CoversClass(DatabaseException::class)]
#[CoversClass(ValidationException::class)]
#[CoversClass(SecurityPathViolationException::class)]
#[CoversClass(UnauthenticatedAccessException::class)]
final class ExceptionsTest extends AbstractTestCase
{
    public function testDatabaseExceptionExposesSqlState(): void
    {
        $exception = new DatabaseException('boom', 'HY000');

        self::assertInstanceOf(DatabaseExceptionInterface::class, $exception);
        self::assertSame('boom', $exception->getMessage());
        self::assertSame('HY000', $exception->getSqlState());
    }

    public function testDatabaseExceptionSqlStateDefaultsToNull(): void
    {
        self::assertNull(new DatabaseException('boom')->getSqlState());
    }

    /**
     * @throws PDOException When the in-memory connection cannot be opened.
     */
    public function testFromThrowableLiftsSqlStateFromPdoFailure(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        try {
            $pdo->query('SELECT * FROM missing_table');
            self::fail('Expected a PDOException for the missing table.');
        } catch (PDOException $error) {
            $wrapped = DatabaseException::fromThrowable($error);

            self::assertNotNull($wrapped->getSqlState());
            self::assertSame($error, $wrapped->getPrevious());
            self::assertSame($error->getMessage(), $wrapped->getMessage());
        }
    }

    public function testFromThrowableWithNonPdoErrorHasNoSqlState(): void
    {
        $origin = new RuntimeException('driver said no');

        $wrapped = DatabaseException::fromThrowable($origin, 'wrapped');

        self::assertNull($wrapped->getSqlState());
        self::assertSame('wrapped', $wrapped->getMessage());
        self::assertSame($origin, $wrapped->getPrevious());
    }

    /**
     * Leak containment (RFC-022 / RFC 7807): every driver call-site wraps its
     * backend failure with an EXPLICIT sanitized message, so credentials, DSNs
     * and driver internals never reach a rendered error body. The raw driver
     * error must survive only as `previous`, for logging.
     */
    public function testSanitizedWrappingNeverLeaksDriverDetailIntoTheMessage(): void
    {
        $poisoned = new RuntimeException(
            'SQLSTATE[HY000] [1045] Access denied for user \'waffle\'@\'10.0.0.7\' '
            . '(using password: YES) — dsn mysql:host=db.internal;dbname=prod secret=hunter2',
        );

        $wrapped = DatabaseException::fromThrowable($poisoned, 'Failed to open the connection.');

        self::assertSame('Failed to open the connection.', $wrapped->getMessage());
        self::assertStringNotContainsString('hunter2', $wrapped->getMessage());
        self::assertStringNotContainsString('db.internal', $wrapped->getMessage());
        self::assertStringNotContainsString('password', $wrapped->getMessage());
        self::assertSame($poisoned, $wrapped->getPrevious(), 'The raw driver error must survive for logging.');
    }

    public function testValidationExceptionExposesField(): void
    {
        $exception = new ValidationException('bad', 'email');

        self::assertInstanceOf(ValidationExceptionInterface::class, $exception);
        self::assertSame('email', $exception->getField());
    }

    public function testValidationExceptionFieldDefaultsToNull(): void
    {
        self::assertNull(new ValidationException('bad')->getField());
    }

    /**
     * D-101 (M-kernel-23): data keeps its own class (decision 8.5 of 2026-12-05) and passes 422, the
     * status the error renderer answers, as utils' ValidationException does; it passed 0.
     */
    public function testValidationExceptionCarriesTheCode422OfEveryValidationFailure(): void
    {
        $cause = new RuntimeException('hook failed');
        $exception = new ValidationException('bad', 'email', $cause);

        self::assertSame(422, $exception->getCode());
        self::assertSame(422, new ValidationException('bad')->getCode());
        self::assertSame($cause, $exception->getPrevious());
    }

    public function testSecurityPathViolationIsADatabaseException(): void
    {
        $exception = new SecurityPathViolationException('root collection forbidden');

        self::assertInstanceOf(SecurityPathViolationExceptionInterface::class, $exception);
        self::assertInstanceOf(DatabaseExceptionInterface::class, $exception);
        self::assertNull($exception->getSqlState());
    }

    public function testUnauthenticatedAccessIsADatabaseException(): void
    {
        $exception = new UnauthenticatedAccessException('auth required');

        self::assertInstanceOf(UnauthenticatedAccessExceptionInterface::class, $exception);
        self::assertInstanceOf(DatabaseExceptionInterface::class, $exception);
        self::assertNull($exception->getSqlState());
    }
}
