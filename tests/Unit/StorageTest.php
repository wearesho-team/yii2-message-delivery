<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit;

use Wearesho\Delivery as D;
use Wearesho\Delivery\History\ReceiptOutcome as Outcome;
use Wearesho\Delivery\Yii2 as Y;
use yii\db;

final class StorageTest extends Y\Tests\TestCase
{
    private Y\Repository $writer;
    private Y\Repository $other;
    private D\Scope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Yii::$app->db;
        $this->writer = new Y\Repository($db);
        $second = new db\Connection(['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password]);
        $second->createCommand("SET lock_timeout = '150ms'")->execute();
        $this->other = new Y\Repository($second);
        $this->scope = new D\Scope('example', 'primary');
    }

    protected function tearDown(): void
    {
        $this->other->db->close();
        parent::tearDown();
    }

    private function request(): D\Request
    {
        $message = new D\Message('Hi', 'recipient');
        return new D\Request($this->scope, 'op', new D\Attempt('a', $message, '001'));
    }

    private function report(): D\DeliveryReceipt
    {
        return new D\DeliveryReceipt(
            new D\Reference($this->scope, 'gateway', '001'),
            'event',
            D\DeliveryStatus::Delivered,
            'DELIVRD',
            new \DateTimeImmutable('2026-02-01T10:00:00.123456+02:00'),
            'sms',
        );
    }

    private function blocked(callable $operation): void
    {
        try {
            $operation();
            self::fail('Concurrent write bypassed the scope lock');
        } catch (db\Exception $error) {
            self::assertSame('55P03', $error->errorInfo[0]);
        }
    }

    public function testRecordWaitsForEarlyCallbackThenRecoversUnknown(): void
    {
        $this->writer->claim($this->request());
        $report = $this->report();
        $unknown = new D\SubmissionResult('a', D\SubmissionStatus::Unknown);
        $tx = $this->writer->db->beginTransaction();
        try {
            self::assertSame(Outcome::Unmatched, $this->writer->apply($report));
            $this->blocked(fn() => $this->other->record($unknown));
            $this->blocked(fn() => $this->other->apply($report));
            self::assertNull($this->other->get('a')->result);
        } finally {
            $tx->commit();
        }
        $this->other->record($unknown);
        self::assertSame(Outcome::Applied, $this->writer->replay($this->scope, 'event'));
        self::assertSame(Outcome::Duplicate, $this->other->replay($this->scope, 'event'));
        $item = $this->other->get('a');
        self::assertSame('gateway', $item->gatewayId);
        self::assertNull($item->result->gatewayId);
        self::assertSame(D\SubmissionStatus::Unknown, $item->result->status);
        self::assertEquals($report->occurredAt, $item->deliveredAt);
        self::assertTrue($report->equals($item->receipt));
    }

    public function testUncommittedClaimAndRollbackAreInvisible(): void
    {
        $tx = $this->writer->db->beginTransaction();
        try {
            $request = $this->request();
            $id = $this->writer->reserve($request);
            self::assertSame([], $this->other->ready());
            $this->blocked(fn() => $this->other->claim($request));
            $this->other->submitReady($id, new Y\Registry());
        } finally {
            $tx->rollBack();
        }
        $this->other->claim($request);
        self::assertNotNull($this->writer->get('a'));
        $this->expectException(D\DuplicateClaimException::class);
        $this->writer->claim($request);
    }

    public function testConflictDoesNotOverwriteOriginalAndRollbackIsAtomic(): void
    {
        $this->writer->claim($this->request());
        $this->writer->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'gateway'));
        $report = $this->report();
        $tx = $this->writer->db->beginTransaction();
        try {
            self::assertSame(Outcome::Applied, $this->writer->apply($report));
            self::assertNull($this->other->get('a')->receipt);
        } finally {
            $tx->rollBack();
        }
        self::assertSame(Outcome::Unmatched, $this->other->replay($this->scope, 'event'));
        self::assertSame(Outcome::Applied, $this->other->apply($report));
        $changed = new D\DeliveryReceipt($report->reference, 'event', D\DeliveryStatus::Read, 'READ');
        self::assertSame(Outcome::Conflict, $this->writer->apply($changed));
        self::assertSame(Outcome::Duplicate, $this->other->apply($report));
        self::assertTrue($report->equals($this->writer->get('a')->receipt));
    }

    public function testLegacyRowsStayReadableWithoutInventingAnAccount(): void
    {
        $this->writer->db->createCommand(
            "INSERT INTO message_delivery_history (sender, recipient, text, status, created_at, updated_at)
             VALUES ('legacy', 'recipient', 'Hi', 'Queued', now(), now())",
        )->execute();
        $legacy = Y\HistoryItem::find()->andWhereMessage(new D\Message('Hi', 'recipient'))->one();
        self::assertSame('Queued', $legacy->status);
        self::assertNull($legacy->external_id);
        self::assertSame(Outcome::Unmatched, $this->writer->apply($this->report()));
        self::assertNull($this->writer->get((string)$legacy->id));
    }

    public function testWriterRequiredForLocksAndReports(): void
    {
        $db = $this->writer->db;
        $config = ['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password];
        $connection = new class ($config) extends db\Connection {
            public function getSlave($fallbackToMaster = true)
            {
                if ($this->enableSlaves) {
                    throw new \LogicException('Tried to use a replica');
                }
                return parent::getSlave($fallbackToMaster);
            }
        };
        $repo = new Y\Repository($connection);
        $repo->claim($this->request());
        self::assertSame(Outcome::Unmatched, $repo->apply($this->report()));
        $repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'gateway'));
        self::assertSame(Outcome::Applied, $repo->replay($this->scope, 'event'));
        self::assertSame(Outcome::Duplicate, $repo->apply($this->report()));
        self::assertTrue($connection->enableSlaves);
        $connection->close();
    }

    public function testAnUnknownSiblingCannotBorrowAnAlreadyBoundId(): void
    {
        $message = new D\Message('Hi', 'recipient');
        $this->writer->claim(new D\Request(
            $this->scope,
            'multi',
            new D\Attempt('a', $message, '001', 'one'),
            new D\Attempt('b', $message, '002', 'two'),
        ));
        $this->writer->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'gateway'));
        $this->writer->record(new D\SubmissionResult('b', D\SubmissionStatus::Unknown));
        $report = new D\DeliveryReceipt(
            new D\Reference($this->scope, 'gateway', '002', 'two'),
            'event',
            D\DeliveryStatus::Delivered,
            'DELIVRD',
        );
        self::assertSame(Outcome::Conflict, $this->writer->apply($report));
        self::assertNull($this->writer->get('b')->gatewayId);
        self::assertNull($this->writer->get('a')->receipt);
    }

    public function testDefaultRepositoryUsesApplicationWriter(): void
    {
        (new Y\Bootstrap())->configureContainer(\Yii::$container);
        $repository = \Yii::$container->get(D\History\RepositoryInterface::class);
        self::assertSame(\Yii::$app->db, $repository->db);
        self::assertSame($repository, \Yii::$container->get(Y\Repository::class));
    }
}
