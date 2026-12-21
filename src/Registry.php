<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use Wearesho\Delivery as D;

final class Registry
{
    /** @var array<string,D\ServiceInterface> */
    private array $services = [];

    public function __construct(D\ServiceInterface ...$services)
    {
        foreach ($services as $service) {
            $key = $this->key($service->scope());
            if (isset($this->services[$key])) {
                throw new \InvalidArgumentException('Duplicate provider account');
            }
            $this->services[$key] = $service;
        }
    }

    public function get(D\Scope $scope): D\ServiceInterface
    {
        return $this->services[$this->key($scope)] ?? throw new \InvalidArgumentException('Unknown provider account');
    }

    private function key(D\Scope $scope): string
    {
        return Codec::encode([$scope->provider, $scope->account]);
    }
}
