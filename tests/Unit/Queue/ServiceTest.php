<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit\Queue;

use Horat1us\Yii\Queue\Dispatcher;
use Wearesho\Delivery as D;
use Wearesho\Delivery\Yii2 as Y;
use yii\queue\Queue;

final class ServiceTest extends Y\Tests\TestCase
{
    private Y\Repository $repo;
    private D\Scope $scope;
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->scope = new D\Scope('example', 'primary');
        $this->repo = new Y\Repository(\Yii::$app->db);
    }

    private function queue(D\ServiceInterface ...$adapters): Y\Queue\Service
    {
        $queue = $this->createStub(Queue::class);
        $queue->method('delay')->willReturnSelf();
        $queue->method('push')->willReturnCallback(function ($job) {
            $this->jobs[] = $job;
            return count($this->jobs);
        });
        $registry = $adapters ? new Y\Registry(...$adapters) : new Y\Registry(new D\StubService($this->scope));
        $service = new Y\Queue\Service($this->repo, $registry, new Dispatcher(['queue' => $queue]));
        \Yii::$container->setSingleton(Y\Queue\Service::class, $service);
        return $service;
    }

    private function request(string $id = 'a', ?D\Scope $scope = null): D\Request
    {
        $options = [D\Options::CHANNEL => ['viber', 'sms'], 'nested' => [1.0, null, false]];
        $message = new D\Message('private text', 'recipient', $options);
        return new D\Request($scope ?? $this->scope, 'op-' . $id, new D\Attempt($id, $message, 'client-' . $id));
    }

    public function testBothSendersAndQueuedHistoryBeforeAndAfterClaim(): void
    {
        $message = new D\Message('Hello', '+12025550101');
        $adapter = new D\StubService($this->scope);
        $queue = $this->queue($adapter);
        $queued = new Y\Queue\Sender($queue, $this->scope);
        $sync = new D\Sender($adapter, $this->repo);
        $call = static fn(D\SenderInterface $sender) => $sender->send($message);
        self::assertSame(D\Status::Accepted, $call($sync)->status);
        self::assertSame([], $queued->batch([]));
        $outer = $this->repo->db->beginTransaction();
        $result = $call($queued);
        self::assertSame(D\Status::Queued, $result->status);
        self::assertNull($result->submission);
        self::assertSame([], $this->jobs);
        $id = $result->attemptId;
        self::assertEquals($result, $this->repo->get($id)->dispatch());
        self::assertNull($this->repo->get($id)->claimedAt);
        $outer->rollBack();
        self::assertNull($this->repo->get($id));
        self::assertSame([], $this->jobs);
        $outer = $this->repo->db->beginTransaction();
        $result = $call($queued);
        $id = $result->attemptId;
        $outer->commit();
        self::assertCount(1, $this->jobs);
        try {
            $this->repo->record(new D\SubmissionResult($id, D\SubmissionStatus::Accepted));
            self::fail('Premature submission recorded');
        } catch (\LogicException) {
            self::assertNull($this->repo->get($id)->result);
        }
        $this->jobs[0]->execute(null);
        $this->jobs[0]->execute(null);
        self::assertSame(D\Status::Queued, $result->status);
        self::assertSame(D\Status::Accepted, $this->repo->get($id)->dispatch()->status);
        self::assertSame('stub-' . $id, $this->repo->get($id)->gatewayId);
    }

    public function testSplitPlanIsPersistedAndNeverReplannedByWorkers(): void
    {
        $adapter = $this->createMock(D\RequestPlannerInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->expects(self::once())->method('planRequests')->willReturnCallback(fn($a) => [
            new D\Request($this->scope, 'first', $a[2], $a[0]),
            new D\Request($this->scope, 'second', $a[1]),
        ]);
        $adapter->expects(self::exactly(2))->method('submit')->willReturnCallback(function ($request) {
            $results = [];
            foreach ($request->attempts as $a) {
                self::assertSame(D\Status::Processing, $this->repo->get($a->id)->status());
                $results[] = new D\SubmissionResult($a->id, D\SubmissionStatus::Accepted, $request->id);
            }
            return $results;
        });
        $sender = new Y\Queue\Sender($this->queue($adapter), $this->scope);
        $messages = array_map(fn($i) => new D\Message("Text $i", 'recipient'), [1, 2, 3]);
        $results = $sender->batch($messages);
        self::assertCount(2, $this->jobs);
        self::assertCount(3, $results);
        foreach (array_reverse($this->jobs) as $job) {
            $job->execute(null);
            $job->execute(null);
        }
        foreach (['first', 'second', 'first'] as $i => $requestId) {
            $item = $this->repo->get($results[$i]->attemptId);
            self::assertSame($messages[$i]->getText(), $item->attempt->message->getText());
            self::assertSame($requestId, $item->requestId);
            self::assertSame($requestId, $item->gatewayId);
        }
    }

    public function testLaterReservationFailureRollsBackAllEarlierChunks(): void
    {
        $this->repo->claim($this->request());
        $adapter = $this->createStub(D\RequestPlannerInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->method('planRequests')->willReturnCallback(fn($a) => [
            new D\Request($this->scope, 'fresh', $a[0]),
            new D\Request($this->scope, 'op-a', $a[1]),
        ]);
        $sender = new Y\Queue\Sender($this->queue($adapter), $this->scope);
        $outer = $this->repo->db->beginTransaction();
        try {
            $sender->batch([new D\Message('A', 'one'), new D\Message('B', 'two')]);
            self::fail('Ready work conflict missed');
        } catch (D\DuplicateClaimException) {
            self::assertSame([], $this->repo->ready());
        }
        $outer->commit();
        self::assertSame([], $this->jobs);
        self::assertSame(1, (int)$this->repo->db->createCommand('SELECT count(*) FROM delivery_status_event')
            ->queryScalar());
    }

    public function testCommitPublishesOnlyIdAndDuplicateJobsDoNotSendTwice(): void
    {
        $request = $this->request();
        $adapter = $this->createMock(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->expects(self::once())->method('submit')->willReturnCallback(function ($actual) use ($request) {
            self::assertEquals($request, $actual);
            self::assertNull($this->repo->db->getTransaction());
            self::assertNull($this->repo->get('a')->result);
            return [new D\SubmissionResult('a', D\SubmissionStatus::Accepted, '001')];
        });
        $queue = $this->queue($adapter);
        $transaction = $this->repo->db->beginTransaction();
        $id = $queue->enqueue($request);
        self::assertSame([], $this->jobs);
        self::assertSame(D\Status::Queued, $this->repo->get('a')->status());
        $transaction->commit();
        self::assertCount(1, $this->jobs);
        self::assertSame(['id' => $id], (array)$this->jobs[0]);
        $this->jobs[0]->execute(null);
        $this->jobs[0]->execute(null);
        self::assertSame([], $this->repo->ready());
        self::assertSame('001', $this->repo->get('a')->gatewayId);
        self::assertSame(
            $request->attempts[0]->message->getOptions(),
            $this->repo->get('a')->attempt->message->getOptions(),
        );
    }

    public function testRollbackAndSavepointRecheck(): void
    {
        $queue = $this->queue();
        $db = $this->repo->db;
        $outer = $db->beginTransaction();
        $queue->enqueue($this->request());
        $outer->rollBack();
        self::assertSame([], $this->jobs);
        self::assertSame([], $this->repo->ready());

        $outer = $db->beginTransaction();
        $savepoint = $db->beginTransaction();
        $id = $queue->enqueue($this->request());
        $savepoint->rollBack();
        $outer->commit();
        $queue->run($id);
        self::assertNull($this->repo->get('a'));
        self::assertSame([], $this->repo->ready());
    }

    public function testRepublishStrandedWorkAndNeverRecoverClaimedJobs(): void
    {
        $queue = $this->queue();
        $first = $this->repo->reserve($this->request());
        $second = $this->repo->reserve($this->request('b'));
        self::assertSame([$first], $queue->republish(limit: 1));
        self::assertSame([$second], $queue->republish($first));
        self::assertCount(2, $this->jobs);
        $queue->run($first);
        self::assertSame([$second], $this->repo->ready());
        $this->repo->claim($this->request('crashed'));
        self::assertSame([$second], $this->repo->ready());
        self::assertNull($this->repo->get('crashed')->result);
    }

    public function testRejectDuplicatesAndUnknownAccountsAtAdmission(): void
    {
        $other = new D\Scope('example', 'other');
        $queue = $this->queue(new D\StubService($this->scope), new D\StubService($other));
        $work = $queue->enqueue($this->request());
        $this->repo->claim($this->request('b'));
        $outer = $this->repo->db->beginTransaction();
        $conflicts = [
            $this->request(), $this->request('b'), $this->request('a', $other),
            new D\Request($this->scope, 'unique', new D\Attempt('c', new D\Message('x', 'y'), 'client-a')),
        ];
        foreach ($conflicts as $conflict) {
            try {
                $queue->enqueue($conflict);
                self::fail('Duplicate admitted');
            } catch (D\DuplicateClaimException) {
                self::assertSame([$work], $this->repo->ready());
            }
        }
        $outer->commit();
        $this->expectException(\InvalidArgumentException::class);
        $queue->enqueue($this->request('z', new D\Scope('other', 'account')));
    }

    public function testOuterTransactionGuards(): void
    {
        $queue = $this->queue();
        $id = $queue->enqueue($this->request());
        $outer = $this->repo->db->beginTransaction();
        try {
            foreach ([fn() => $queue->run($id), fn() => $this->repo->claim($this->request('b'))] as $send) {
                try {
                    $send();
                    self::fail('Uncommitted claim permitted');
                } catch (\LogicException) {
                    self::assertSame([$id], $this->repo->ready());
                }
            }
        } finally {
            $outer->rollBack();
        }
    }

    public function testPartialWorkerFailureRemainsClaimed(): void
    {
        $adapter = $this->createMock(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->expects(self::once())->method('submit')->willReturnCallback(static function () {
            yield new D\SubmissionResult('a', D\SubmissionStatus::Accepted, '009');
            throw new D\Exception('timeout');
        });
        $queue = $this->queue($adapter);
        $id = $queue->enqueue(new D\Request(
            $this->scope,
            'op',
            $this->request()->attempts[0],
            $this->request('b')->attempts[0],
        ));
        try {
            $queue->run($id);
            self::fail('Adapter error swallowed');
        } catch (D\Exception $error) {
            self::assertSame('timeout', $error->getMessage());
        }
        $queue->run($id);
        self::assertSame('009', $this->repo->get('a')->gatewayId);
        self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('b')->result->status);
        self::assertSame([], $this->repo->ready());
    }
}
