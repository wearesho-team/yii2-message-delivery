<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Queue;

use Wearesho\Delivery\Yii2\EventWorker;
use yii\queue\JobInterface;

/** A wakeup only. Never resolves the outbound queue service. */
final readonly class EventJob implements JobInterface
{
    public function __construct(public string $attemptId)
    {
    }

    public function execute($queue): void
    {
        \Yii::$container->get(EventWorker::class)->run($this->attemptId);
    }
}
