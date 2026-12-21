<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit\Console;

use Wearesho\Delivery as D;
use Wearesho\Delivery\Yii2 as Y;

final class ControllerTest extends Y\Tests\TestCase
{
    public function testSend(): void
    {
        $service = new D\StubService();
        $repository = new Y\Repository(\Yii::$app->db);
        \Yii::$container->setSingleton(D\History\RepositoryInterface::class, $repository);
        $controller = new Y\Console\Controller('delivery', \Yii::$app, ['delivery' => $service]);
        $controller->message = 'Hi';
        self::assertSame('message', $controller->optionAliases()['m']);
        self::assertContains('message', $controller->options('send'));
        self::assertSame(0, $controller->actionSend('recipient', 'request', 'attempt', '123'));
        self::assertSame('123', $repository->get('attempt')->attempt->clientId);
        self::assertTrue($repository->get('attempt')->result->isAccepted());
    }
}
