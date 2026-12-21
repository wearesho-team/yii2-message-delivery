<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Console;

use Wearesho\Delivery;
use yii\console;
use yii\base;
use yii\di;

class Controller extends console\Controller
{
    /** @var string|array|Delivery\ServiceInterface definition */
    public $delivery;

    /** @var string */
    public string $message = '';

    public function options($actionID): array
    {
        $options = [
            'message',
        ];

        return array_merge(parent::options($actionID), $options);
    }

    public function optionAliases(): array
    {
        $aliases = [
            'm' => 'message',
        ];

        return array_merge(parent::optionAliases(), $aliases);
    }

    /**
     * @throws base\InvalidConfigException
     */
    public function beforeAction($action): bool
    {
        $this->delivery = di\Instance::ensure($this->delivery, Delivery\ServiceInterface::class);
        return parent::beforeAction($action);
    }

    public function actionSend(
        string $recipient,
        string $requestId,
        string $attemptId,
        ?string $clientId = null,
        ?string $recipientKey = null,
    ): int {
        $attempt = new Delivery\Attempt(
            $attemptId,
            new Delivery\Message($this->message, $recipient),
            $clientId,
            $recipientKey,
        );
        $repository = \Yii::$container->get(Delivery\History\RepositoryInterface::class);
        $sender = new Delivery\History\Service($this->delivery, $repository);
        [$result] = $sender->submit(new Delivery\Request($sender->scope(), $requestId, $attempt));
        return $result->isAccepted() ? 0 : 1;
    }
}
