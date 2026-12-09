<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Migration;

use Closure;
use InvalidArgumentException;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Config\Exception\InvalidConfigurationExceptionInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Contracts\Data\Migration\Enum\MigrationStatus;
use Waffle\Commons\Contracts\Data\Migration\MigrationRunnerInterface;
use Waffle\Commons\Contracts\Data\Migration\MigrationState;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Exception\DatabaseException;

use function array_key_exists;
use function array_keys;
use function array_slice;
use function array_unique;
use function rsort;
use function sort;
use function sprintf;

use const SORT_STRING;

/**
 * Lightweight SQL migration runner (RFC-022, [OPS-03]).
 *
 * The runner borrows a single connection from the {@see RelationalConnectionPoolInterface},
 * provisions a `waffle_migrations` log table on first use, then applies every
 * `*.sql` script found in the configured directory whose version is not yet
 * recorded — in lexicographic version order. Each script runs inside its own
 * transaction: on failure the transaction is rolled back, the run aborts, and a
 * {@see DatabaseException} carrying the offending version is thrown.
 *
 * A version `V` is the file `V.sql`; `V.down.sql`, when present, is its down
 * script. {@see self::rollback()} reverts the most recent versions through those
 * scripts, and {@see self::status()} reports applied, pending and missing versions.
 *
 * A script holding only comments and blank lines is refused, never recorded: on
 * PostgreSQL and SQLite it would run as a no-op, so a scaffolded file left unedited
 * (`make:migration`) would be logged as applied, or as reverted, with no schema change.
 *
 * Discovery and reading of the scripts live in {@see MigrationScriptLocator}, the
 * ledger reads and the transactional execution in {@see MigrationLedgerSession};
 * the runner only decides what to apply, revert or report.
 *
 * There is no identity map, no schema diffing and no filesystem scan during a
 * request: discovery happens only when the CLI calls the runner.
 *
 * Engine note: per-migration transactions make a run fully atomic on databases
 * with transactional DDL (SQLite, PostgreSQL, SQL Server). On MySQL, MariaDB and
 * Oracle, DDL statements (`CREATE TABLE`, `ALTER TABLE`, …) trigger an implicit
 * commit, so a half-applied DDL step cannot be undone there — keep one schema
 * change per migration file on those engines so a failure stays recoverable by
 * writing a compensating migration.
 */
final class MigrationRunner implements MigrationRunnerInterface
{
    private const string PATH_KEY = 'waffle.database.migrations_path';
    private const string DEFAULT_PATH = 'migrations';

    /**
     * @param SQLDialect|null $dialect The ledger dialect; null reads it from the
     *        leased connection's PDO driver name.
     */
    public function __construct(
        private readonly RelationalConnectionPoolInterface $pool,
        private readonly ConfigInterface $config,
        private readonly ?SQLDialect $dialect = null,
    ) {}

    /**
     * @param (Closure(string): void)|null $onApplied
     *
     * @return list<string>
     *
     * @throws DatabaseExceptionInterface
     */
    #[\Override]
    public function run(?Closure $onApplied = null): array
    {
        $lease = $this->pool->acquire();

        try {
            $ledger = MigrationLedgerSession::open($lease->pdo(), $this->dialect);
            $applied = $ledger->appliedVersions();
            $scripts = $this->scripts();

            $performed = [];
            foreach ($scripts->discover() as $version => $paths) {
                if (array_key_exists($version, $applied)) {
                    continue;
                }

                $ledger->apply($version, $scripts->scriptOf($paths['up']));
                $performed[] = $version;

                if ($onApplied !== null) {
                    $onApplied($version);
                }
            }

            return $performed;
        } finally {
            // Return the borrowed handle to the pool; the CLI command then calls
            // reset() to clear worker-scoped state before the process exits.
            $this->pool->release($lease);
        }
    }

    /**
     * @param (Closure(string): void)|null $onReverted
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     * @throws DatabaseExceptionInterface
     */
    #[\Override]
    public function rollback(int $steps = 1, ?Closure $onReverted = null): array
    {
        if ($steps < 1) {
            throw new InvalidArgumentException(sprintf('Rollback steps must be at least 1, got %d.', $steps));
        }

        $lease = $this->pool->acquire();

        try {
            $ledger = MigrationLedgerSession::open($lease->pdo(), $this->dialect);

            $versions = array_keys($ledger->appliedVersions());
            rsort($versions, SORT_STRING);
            $targets = array_slice($versions, 0, $steps);

            // Read every target's down script before reverting any, so a missing or
            // empty one never leaves the schema half rolled back.
            $scripts = $this->scripts();
            $discovered = $scripts->discover();
            $downScripts = [];
            foreach ($targets as $version) {
                $downScripts[$version] = $scripts->scriptOf($scripts->downScriptOf($version, $discovered));
            }

            $reverted = [];
            foreach ($downScripts as $version => $sql) {
                $ledger->revert($version, $sql);
                $reverted[] = $version;

                if ($onReverted !== null) {
                    $onReverted($version);
                }
            }

            return $reverted;
        } finally {
            $this->pool->release($lease);
        }
    }

    /**
     * @return list<MigrationState>
     *
     * @throws DatabaseExceptionInterface
     */
    #[\Override]
    public function status(): array
    {
        $lease = $this->pool->acquire();

        try {
            $applied = MigrationLedgerSession::open($lease->pdo(), $this->dialect)->appliedVersions();
            $discovered = $this->scripts()->discover();

            $versions = array_unique([...array_keys($discovered), ...array_keys($applied)]);
            sort($versions, SORT_STRING);

            $states = [];
            foreach ($versions as $version) {
                $onDisk = $discovered[$version] ?? null;
                $status = match (true) {
                    !array_key_exists($version, $applied) => MigrationStatus::Pending,
                    $onDisk === null => MigrationStatus::Missing,
                    default => MigrationStatus::Applied,
                };

                $states[] = new MigrationState(
                    version: $version,
                    status: $status,
                    reversible: $onDisk !== null && $onDisk['down'] !== null,
                    appliedAt: $applied[$version] ?? null,
                );
            }

            return $states;
        } finally {
            $this->pool->release($lease);
        }
    }

    /**
     * @throws DatabaseException When the configured migrations path is not a string: the runner reports it as its
     *                           own failure, the one its contract declares.
     */
    private function scripts(): MigrationScriptLocator
    {
        try {
            $path = $this->config->getString(self::PATH_KEY, self::DEFAULT_PATH) ?? self::DEFAULT_PATH;
        } catch (InvalidConfigurationExceptionInterface $failure) {
            throw DatabaseException::fromThrowable($failure, sprintf(
                'Cannot read the migrations path "%s": %s',
                self::PATH_KEY,
                $failure->getMessage(),
            ));
        }

        return new MigrationScriptLocator($path);
    }
}
