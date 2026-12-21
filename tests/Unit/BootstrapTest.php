<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\Yii2 as Y;
use yii\di\Container;

final class BootstrapTest extends TestCase
{
    public function testBindingsAndExplicitOverrides(): void
    {
        $container = new Container();
        $adapter = new D\StubService();
        $repository = new D\History\MemoryRepository();
        $bootstrap = new Y\Bootstrap(['service' => $adapter, 'repository' => $repository]);
        $bootstrap->configureContainer($container);
        self::assertSame($adapter, $container->get(D\ServiceInterface::class));
        self::assertSame($repository, $container->get(D\History\RepositoryInterface::class));
        (new Y\Bootstrap(['service' => new D\StubService()]))->configureContainer($container);
        self::assertSame($adapter, $container->get(D\ServiceInterface::class));
    }

    public function testRegistryRejectsDuplicateRoutes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Y\Registry(new D\StubService(), new D\StubService());
    }
}
