<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use yii\db;

/** Legacy 3.x rows only. Account aliases and real external IDs cannot be inferred. */
class HistoryItem extends db\ActiveRecord
{
    public static function tableName(): string
    {
        return 'message_delivery_history';
    }

    public static function find(): HistoryItem\Query
    {
        return new HistoryItem\Query();
    }
}
