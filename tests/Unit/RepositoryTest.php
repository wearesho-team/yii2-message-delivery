<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Tests\Unit;

use Wearesho\Delivery;
use Wearesho\Delivery\Yii2\Tests\DatabaseTrait;

final class RepositoryTest extends Delivery\Test\History\RepositoryTest
{
    use DatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpDatabase();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
        parent::tearDown();
    }

    protected function createRepository(): Delivery\History\RepositoryInterface
    {
        return new Delivery\Yii2\Repository(\Yii::$app->db);
    }
}
