<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Migrations;

use yii\db\Migration;

final class M261221000001CreateStatusOutbox extends Migration
{
    public function safeUp(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE delivery_status_event (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                event_id text NOT NULL UNIQUE,
                attempt_id text NOT NULL REFERENCES delivery_attempt(id),
                previous_status text,
                current_status text NOT NULL,
                occurred_at timestamptz NOT NULL,
                published_at timestamptz,
                CHECK (previous_status IS DISTINCT FROM current_status)
            )
            SQL);
        $this->execute(<<<'SQL'
            CREATE INDEX delivery_status_pending ON delivery_status_event (attempt_id, id)
            WHERE published_at IS NULL
            SQL);
    }

    public function safeDown(): void
    {
        $this->dropTable('delivery_status_event');
    }
}
