<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Queue;

use Wearesho\Delivery as D;

final readonly class Sender implements D\SenderInterface
{
    public function __construct(private Service $queue, private D\Scope $scope)
    {
    }

    public function send(D\MessageInterface $message): D\DispatchResult
    {
        return $this->batch([$message])[0];
    }

    public function batch(iterable $messages): array
    {
        return $this->queue->dispatch($this->scope, $messages);
    }
}
