<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Queue;

use yii\queue\JobInterface;

final readonly class Job implements JobInterface
{
    public function __construct(public int $id)
    {
    }

    public function execute($queue): void
    {
        \Yii::$container->get(Service::class)->run($this->id);
    }
}
