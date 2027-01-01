<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Crud;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Repository\SQLRepository;
use Waffle\Commons\Data\Repository\SQLStatementExecutor;
use WaffleTests\Commons\Data\AbstractTestCase;
use WaffleTests\Commons\Data\Fixture\MySqlSandbox;
use WaffleTests\Commons\Data\Fixture\SaveWorker;

/**
 * Several PHP processes make the first save of the same identities at the same instant, each inside an open
 * transaction, on real MySQL and MariaDB servers: every save succeeds, and each identity has one record.
 *
 * Two ways to write this save pass every single-process test and fail here: a refused insert keeps a shared lock, so
 * the losers of the race deadlock; and a look-up before the write makes MariaDB 11.6.2 and later refuse the write.
 */
#[CoversClass(SQLRepository::class)]
#[CoversClass(SQLStatementExecutor::class)]
final class MySqlSaveConcurrencyTest extends AbstractTestCase
{
    private const string DATABASE = 'waffle_save_race';

    private const int WORKERS = 5;

    private const int SAVES = 40;

    /** @var array<string, PDO> By host. */
    private array $observers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([MySqlSandbox::mySqlHost(), MySqlSandbox::mariaDbHost()] as $host) {
            try {
                $this->observers[$host] = MySqlSandbox::create(
                    $host,
                    self::DATABASE,
                    'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE, score DOUBLE)',
                );
            } catch (PDOException $failure) {
                self::markTestSkipped("No server answers at {$host}: {$failure->getMessage()}");
            }
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->observers as $observer) {
            $observer->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
        $this->observers = [];

        parent::tearDown();
    }

    public function testRacingFirstSavesOfOneIdentityAllSucceed(): void
    {
        // Far enough ahead for every process to boot and connect, so all of them wait for it.
        $startAt = microtime(true) + 3.0;
        $workers = [];
        foreach ($this->observers as $host => $observer) {
            for ($worker = 0; $worker < self::WORKERS; $worker++) {
                $workers[] = $this->spawn($host, $worker, $startAt);
            }
        }

        foreach ($workers as [$process, $stdout, $stderr]) {
            $output = (string) stream_get_contents($stdout);
            $errors = (string) stream_get_contents($stderr);
            fclose($stdout);
            fclose($stderr);

            self::assertSame(0, proc_close($process), $errors . $output);
            self::assertSame(self::SAVES . ' 1', $output, 'A worker started after the shared instant, or saved less.');
        }

        foreach ($this->observers as $host => $observer) {
            $statement = $observer->query('SELECT COUNT(*) FROM people');
            self::assertInstanceOf(\PDOStatement::class, $statement);
            self::assertSame(self::SAVES, (int) $statement->fetchColumn(), $host);
        }
    }

    /**
     * @return array{0: resource, 1: resource, 2: resource} The process, its standard output and its errors.
     */
    private function spawn(string $host, int $worker, float $startAt): array
    {
        $code = sprintf(
            'require %s; echo \\%s::run(%s, %s, %d, %d, %s);',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            SaveWorker::class,
            var_export($host, true),
            var_export(self::DATABASE, true),
            $worker,
            self::SAVES,
            var_export($startAt, true),
        );
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'XDEBUG_MODE' => 'off',
        ] + getenv());
        self::assertIsResource($process);
        $stdout = $pipes[1] ?? null;
        $stderr = $pipes[2] ?? null;
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        return [$process, $stdout, $stderr];
    }
}
