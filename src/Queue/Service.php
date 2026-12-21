<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Queue;

use Horat1us\Yii\Queue\Dispatcher;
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
