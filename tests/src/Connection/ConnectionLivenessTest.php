<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Connection;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Connection\ConnectionLiveness;
use WaffleTests\Commons\Data\AbstractTestCase;

#[CoversClass(ConnectionLiveness::class)]
final class ConnectionLivenessTest extends AbstractTestCase
{
    public function testAProofInsideTheWindowSkipsTheProbeUntilReset(): void
    {
        // A probe that always fails, so only a fresh proof can make the connection live.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $liveness = new ConnectionLiveness('SELECT * FROM missing_table', 60_000);

        $liveness->prove(1);
        self::assertTrue($liveness->isLive(1, $pdo));

        $liveness->reset();
        self::assertFalse($liveness->isLive(1, $pdo));
    }

    public function testAConnectionStillInsideATransactionIsNeverLiveAndLosesItsProof(): void
    {
        // A fresh proof inside the window: only the open transaction turns the connection away.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $liveness = new ConnectionLiveness('SELECT * FROM missing_table', 60_000);

        $liveness->prove(1);
        $pdo->beginTransaction();
        self::assertFalse($liveness->isLive(1, $pdo));

        // Its proof went with it: out of the transaction, only the probe, which fails, could make it live.
        $pdo->rollBack();
        self::assertFalse($liveness->isLive(1, $pdo));
    }

    public function testRetainKeepsOnlyTheGivenConnectionsProofs(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $liveness = new ConnectionLiveness('SELECT * FROM missing_table', 60_000);

        $liveness->prove(1);
        $liveness->prove(2);
        $liveness->retain([2 => $pdo]);

        self::assertFalse($liveness->isLive(1, $pdo));
        self::assertTrue($liveness->isLive(2, $pdo));
    }
}
