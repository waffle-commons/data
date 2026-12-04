<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Driver\Mongo;

use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use MongoDB\Driver\Manager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Waffle\Commons\Data\Compiler\CompiledMongoQuery;
use Waffle\Commons\Data\Compiler\LikeRegex;
use Waffle\Commons\Data\Compiler\MongoCompiler;
use Waffle\Commons\Data\Compiler\MongoFindOptions;
use Waffle\Commons\Data\Compiler\MongoLikePattern;
use Waffle\Commons\Data\Driver\Mongo\MongoDriverSession;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Query\Criteria;
use Waffle\Commons\Data\Query\Query;
use WaffleTests\Commons\Data\AbstractTestCase;

use function getenv;
use function hrtime;
use function is_string;
use function sprintf;
use function str_repeat;

/**
 * The server-side cost of a `LIKE` on the real `waffle-mongo` (S-A05-02): the
 * wildcard-heavy patterns the bound still allows must stay cheap per scanned
 * document, and the server time limit must stop a query that is not.
 *
 * Writes only to its own throw-away database, dropped after each test.
 */
#[CoversClass(MongoDriverSession::class)]
#[CoversClass(MongoCompiler::class)]
#[CoversClass(MongoLikePattern::class)]
#[CoversClass(LikeRegex::class)]
#[RequiresPhpExtension('mongodb')]
final class MongoLikeCostTest extends AbstractTestCase
{
    private const string DATABASE = 'waffle_it_like_cost';

    private const int DOCUMENTS = 200;

    /**
     * The greedy `^.*a.*a.*a.*a$` took about 1.5 to 2 s on these 200 documents;
     * the atomic form a few milliseconds. The bound leaves room for a slow host.
     */
    private const int BUDGET_MS = 250;

    private ?Manager $manager = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->manager instanceof Manager) {
            $this->manager->executeCommand(self::DATABASE, new Command(['dropDatabase' => 1]));
        }

        parent::tearDown();
    }

    public function testTheWildcardHeavyLikeTheBoundAllowsStaysCheapOnTheServer(): void
    {
        $session = new MongoDriverSession($this->seededManager(), self::DATABASE);
        $compiled = new MongoCompiler()->compile(
            Query::select('name')->from('docs')->where(Criteria::like('name', '%a%a%a%a')),
        );

        $started = hrtime(true);
        $rows = $session->find($compiled);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        self::assertSame([], $rows, 'No value ends with "a".');
        self::assertLessThan(self::BUDGET_MS, $elapsedMs, sprintf('The LIKE took %.1f ms.', $elapsedMs));
    }

    public function testTheCompiledLikeStillMatchesOnTheServer(): void
    {
        $session = new MongoDriverSession($this->seededManager(), self::DATABASE);
        $compiled = new MongoCompiler()->compile(
            Query::select('name')->from('docs')->where(Criteria::like('name', '%a%a%a%c'))->limit(1),
        );

        self::assertCount(1, $session->find($compiled));
    }

    public function testTheServerTimeLimitStopsACostlyFind(): void
    {
        $session = new MongoDriverSession($this->seededManager(), self::DATABASE, maxTimeMs: 50);

        $this->expectException(DatabaseException::class);

        // The greedy form the compiler no longer emits: the server spends seconds
        // on it unless the time limit stops it.
        $session->find(
            new CompiledMongoQuery(
                'docs',
                ['name' => ['$regex' => '^.*a.*a.*a.*a$']],
                new MongoFindOptions([], [], null, null),
            ),
        );
    }

    public function testANegativeTimeLimitIsRefused(): void
    {
        $this->expectException(DatabaseException::class);

        new MongoDriverSession($this->connectedManager(), self::DATABASE, maxTimeMs: -1);
    }

    private function connectedManager(): Manager
    {
        $host = getenv('WAFFLE_TEST_MONGO_HOST');
        $manager = new Manager(sprintf(
            'mongodb://%s:27017/?serverSelectionTimeoutMS=1500&connectTimeoutMS=1500',
            is_string($host) && $host !== '' ? $host : 'waffle-mongo',
        ));

        try {
            $manager->executeCommand('admin', new Command(['ping' => 1]));
        } catch (MongoDriverException) {
            self::markTestSkipped('No reachable MongoDB instance for the integration test.');
        }

        return $manager;
    }

    /**
     * @throws MongoDriverException
     */
    private function seededManager(): Manager
    {
        $manager = $this->connectedManager();
        $this->manager = $manager;
        $manager->executeCommand(self::DATABASE, new Command(['dropDatabase' => 1]));

        $bulk = new BulkWrite();
        for ($i = 0; $i < self::DOCUMENTS; $i++) {
            $bulk->insert(['id' => $i, 'name' => str_repeat('a', 200) . 'c']);
        }
        $manager->executeBulkWrite(self::DATABASE . '.docs', $bulk);

        return $manager;
    }
}
