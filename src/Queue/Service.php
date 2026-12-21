<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Queue;

use Horat1us\Yii\Queue\Dispatcher;
use Wearesho\Delivery as D;
use Wearesho\Delivery\Request;
use Wearesho\Delivery\Yii2\Registry;
use Wearesho\Delivery\Yii2\Repository;

final readonly class Service
{
    public function __construct(
        private Repository $repository,
        private Registry $registry,
        private Dispatcher $dispatcher,
    ) {
    }

    /** Return the durable work ID. The worker records actual provider outcomes. */
    public function enqueue(Request $request): int
    {
        $this->registry->get($request->scope)->validate($request);
        $id = $this->repository->reserve($request);
        $this->dispatcher->push(new Job($id), $this->repository->db);
        return $id;
    }

    /** @return list<D\DispatchResult> Admission snapshots in input order. */
    public function dispatch(D\Scope $scope, iterable $messages): array
    {
        $adapter = $this->registry->get($scope);
        if (!$adapter instanceof D\RequestPlannerInterface) {
            throw new \LogicException('This adapter requires explicit wire requests');
        }
        $plan = D\Plan::prepare($adapter, $messages);
        if (!$plan->requests) {
            return [];
        }
        $db = $this->repository->db;
        $db->transaction(function () use ($db, $plan) {
            $ids = [];
            foreach ($plan->requests as $request) {
                $ids[] = $this->repository->reserve($request);
            }
            foreach ($ids as $id) {
                $this->dispatcher->push(new Job($id), $db);
            }
        });
        return array_map(
            static fn(string $id) => new D\DispatchResult($id, D\Status::Queued),
            $plan->attemptIds,
        );
    }

    public function run(int $id): void
    {
        $this->repository->submitReady($id, $this->registry);
    }

    /** Publish one page of ready work again. Resume with the last returned ID. */
    public function republish(int $after = 0, int $limit = 100): array
    {
        $ids = $this->repository->ready($after, $limit);
        foreach ($ids as $id) {
            $this->dispatcher->push(new Job($id), $this->repository->db);
        }
        return $ids;
    }
}
