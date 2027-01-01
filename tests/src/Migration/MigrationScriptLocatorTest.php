<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Migration\MigrationScriptLocator;
use WaffleTests\Commons\Data\AbstractTestCase;

use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_repeat;

/**
 * The script locator's filesystem failures. PHP reports them with a warning
 * as well; each test mutes it locally so only the locator's answer is judged
 * (the production code never suppresses errors).
 */
#[CoversClass(MigrationScriptLocator::class)]
final class MigrationScriptLocatorTest extends AbstractTestCase
{
    public function testADirectoryTheFilesystemCannotListReadsAsNoMigrations(): void
    {
        // A path past the platform's maximum length makes glob() itself fail
        // (false, and a warning) instead of matching nothing.
        $locator = new MigrationScriptLocator(str_repeat('migrations/', 1_000));
        $warnings = [];

        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $discovered = $locator->discover();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $discovered);
        self::assertCount(1, $warnings);
    }

    public function testAScriptThatVanishedBeforeItIsReadFailsWithADatabaseException(): void
    {
        $directory = __DIR__ . '/no-such-directory';
        $path = $directory . '/001_vanished.sql';
        $locator = new MigrationScriptLocator($directory);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage(sprintf('Unable to read migration file "%s".', $path));

        set_error_handler(static fn(): bool => true);

        try {
            $locator->scriptOf($path);
        } finally {
            restore_error_handler();
        }
    }
}
