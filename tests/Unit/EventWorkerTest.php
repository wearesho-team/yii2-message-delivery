<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit;

use Horat1us\Yii\Queue\Dispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\ReceiptOutcome as Outcome;
use Wearesho\Delivery\Yii2 as Y;
use yii\db\Connection;
use yii\queue\Queue;

final class EventWorkerTest extends Y\Tests\TestCase
{
    private Y\Repository $repo;
    private D\Request $request;
    private Dispatcher $dispatcher;
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $queue = $this->createStub(Queue::class);
        $queue->method('delay')->willReturnSelf();
        $queue->method('push')->willReturnCallback(function ($job) {
            $this->jobs[] = $job;
            return count($this->jobs);
        });
        $this->dispatcher = new Dispatcher(['queue' => $queue]);
        $this->repo = new Y\Repository(\Yii::$app->db, $this->dispatcher);
        $this->request = new D\Request(
            new D\Scope('example', 'primary'),
            'request',
            new D\Attempt('a', new D\Message('Hi', 'recipient'), '123'),
        );
    }

    private function worker(callable $handle, ?Connection $db = null): Y\EventWorker
    {
        $listeners = $this->createStub(EventDispatcherInterface::class);
        $listeners->method('dispatch')->willReturnCallback(static function ($event) use ($handle) {
            $handle($event);
            return $event;
        });
        return new Y\EventWorker($db ?? $this->repo->db, $listeners);
    }

    private function report(string $id, D\DeliveryStatus $status, ?\DateTimeImmutable $at = null): D\DeliveryReceipt
    {
        return new D\DeliveryReceipt(
            new D\Reference($this->request->scope, 'g', '123'),
            $id,
            $status,
            $status->value,
            $at,
        );
    }

    public function testQueuedHistoryThroughEarlyReportReplayAndRead(): void
    {
        $tx = $this->repo->db->beginTransaction();
        $this->repo->reserve($this->request);
        $tx->rollBack();
        self::assertNull($this->repo->get('a'));
        self::assertSame([], $this->jobs);
        $tx = $this->repo->db->beginTransaction();
        $id = $this->repo->reserve($this->request);
        self::assertSame([], $this->jobs);
        $tx->commit();
        self::assertCount(1, $this->jobs);
        $delivery = $this->report('hook', D\DeliveryStatus::Delivered);
        self::assertSame(Outcome::Unmatched, $this->repo->apply($delivery));
        $adapter = $this->createMock(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->request->scope);
        $adapter->expects(self::once())->method('submit')->willReturnCallback(function () {
            self::assertSame(D\Status::Processing, $this->repo->get('a')->status());
            self::assertSame(Outcome::Unmatched, $this->repo->replay($this->request->scope, 'hook'));
            return [];
        });
        $this->repo->submitReady($id, new Y\Registry($adapter));
        self::assertSame(D\Status::Unknown, $this->repo->get('a')->status());
        self::assertSame(Outcome::Applied, $this->repo->replay($this->request->scope, 'hook'));
        self::assertSame(Outcome::Duplicate, $this->repo->apply($delivery));
        $timed = $this->report('later', D\DeliveryStatus::Delivered, new \DateTimeImmutable());
        self::assertSame(Outcome::Applied, $this->repo->apply($timed));
        self::assertSame(Outcome::Ignored, $this->repo->apply($this->report('old', D\DeliveryStatus::Sent)));
        self::assertSame(Outcome::Conflict, $this->repo->apply($this->report('bad', D\DeliveryStatus::Failed)));
        $this->repo->apply($this->report('poll', D\DeliveryStatus::Read));
        self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('a')->result->status);
        self::assertCount(5, $this->jobs);
        $events = [];
        $worker = $this->worker(static function ($event) use (&$events) {
            $events[] = $event;
        });
        \Yii::$container->setSingleton(Y\EventWorker::class, $worker);
        foreach (array_reverse($this->jobs) as $job) {
            self::assertSame(['attemptId' => 'a'], (array)$job);
            $job->execute(null);
        }
        $stages = [D\Status::Queued, D\Status::Processing, D\Status::Unknown, D\Status::Delivered, D\Status::Read];
        self::assertSame($stages, array_column($events, 'current'));
        self::assertSame([null, ...array_slice($stages, 0, -1)], array_column($events, 'previous'));
        self::assertCount(5, array_unique(array_column($events, 'eventId')));
        self::assertSame([], $worker->republish($this->dispatcher));
    }

    public function testHeadLockAndPartialListenerFailureAreRetryableWithoutResubmission(): void
    {
        $db = $this->repo->db;
        $other = new Connection(['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password]);
        $other->createCommand("SET lock_timeout = '150ms'")->execute();
        $second = $this->worker(fn() => self::fail('Skipped a busy head'), $other);
        (new D\History\Service(new D\StubService($this->request->scope), $this->repo))->submit($this->request);
        $calls = $effects = [];
        $worker = $this->worker(function (D\StatusChanged $event) use (&$calls, &$effects, $second) {
            $calls[] = $event->eventId;
            $effects[$event->eventId] = $event->current;
            if (count($calls) === 1) {
                $second->run('a');
                throw new \RuntimeException('Second listener failed');
            }
        });
        try {
            $worker->run('a');
            self::fail('Listener failure was swallowed');
        } catch (\RuntimeException $error) {
            self::assertSame('Second listener failed', $error->getMessage());
        }
        self::assertCount(1, $worker->republish($this->dispatcher));
        $worker->run('a');
        $worker->run('a');
        self::assertCount(3, $calls);
        self::assertSame($calls[0], $calls[1]);
        self::assertSame([D\Status::Processing, D\Status::Accepted], array_values($effects));
        self::assertSame([], $worker->republish($this->dispatcher));
        self::assertSame([], $this->repo->ready());
        $other->close();
    }

    public function testSweepUnpublishedChangesAndRejectNestedWorker(): void
    {
        $db = $this->repo->db;
        $offline = new Y\Repository($db);
        $offline->claim($this->request);
        $offline->record(new D\SubmissionResult('a', D\SubmissionStatus::NotSent));
        self::assertSame([], $this->jobs);
        $events = [];
        $worker = $this->worker(static function ($event) use (&$events) {
            $events[] = $event->current;
        });
        self::assertCount(1, $worker->republish($this->dispatcher));
        self::assertCount(1, $this->jobs);
        $tx = $db->beginTransaction();
        try {
            $worker->run('a');
            self::fail('Nested worker started');
        } catch (\LogicException) {
            self::assertSame([], $events);
        } finally {
            $tx->rollBack();
        }
        $worker->run('a');
        self::assertSame([D\Status::Processing, D\Status::NotSent], $events);
    }

    public function testRollbackUndoesBothProjectionAndEvent(): void
    {
        $this->repo->claim($this->request);
        $this->repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'g'));
        $tx = $this->repo->db->beginTransaction();
        $this->repo->apply($this->report('hook', D\DeliveryStatus::Delivered));
        self::assertSame(D\Status::Delivered, $this->repo->get('a')->status());
        $tx->rollBack();
        self::assertSame(D\Status::Accepted, $this->repo->get('a')->status());
        self::assertCount(2, $this->jobs);
        $count = $this->repo->db->createCommand('SELECT count(*) FROM delivery_status_event')->queryScalar();
        self::assertSame(2, (int)$count);
    }
}
