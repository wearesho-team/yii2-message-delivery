<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use Wearesho\Delivery as D;
use yii\base;
use yii\console;
use yii\di;

class Bootstrap extends base\BaseObject implements base\BootstrapInterface
{
    public D\ServiceInterface|array|string|null $service = null;
    public D\History\RepositoryInterface|array|string $repository = Repository::class;

    public function bootstrap($app): void
    {
        $this->configureContainer(\Yii::$container);
        if ($app instanceof console\Application) {
            (new Migrations\Bootstrap())->bootstrap($app);
        }
    }

    public function configureContainer(di\Container $container): void
    {
        if (!$container->has(Repository::class)) {
            // Both the queue and synchronous history must use the application writer.
            $container->setSingleton(Repository::class, static fn() => new Repository(\Yii::$app->db));
        }
        if (!$container->has(D\History\RepositoryInterface::class)) {
            $container->setSingleton(D\History\RepositoryInterface::class, $this->repository);
        }
        if ($this->service !== null && !$container->has(D\ServiceInterface::class)) {
            $container->setSingleton(D\ServiceInterface::class, $this->service);
        }
    }
}
