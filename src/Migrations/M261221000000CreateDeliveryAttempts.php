<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2\Migrations;

use yii\db\Migration;

final class M261221000000CreateDeliveryAttempts extends Migration
{
    public function safeUp(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE delivery_request (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                provider text NOT NULL,
                account text NOT NULL,
                request_id text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                claimed_at timestamptz,
                UNIQUE (provider, account, request_id),
                UNIQUE (id, provider, account)
            );
            SQL);
        $this->execute(<<<'SQL'
            CREATE INDEX delivery_ready ON delivery_request (id) WHERE claimed_at IS NULL;
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE delivery_attempt (
                id text PRIMARY KEY,
                work_id bigint NOT NULL,
                position integer NOT NULL,
                provider text NOT NULL,
                account text NOT NULL,
                client_id text,
                recipient_key text,
                gateway_id text,
                message json NOT NULL,
                result json,
                recorded_at timestamptz,
                receipt json,
                received_at timestamptz,
                delivered_at timestamptz,
                read_at timestamptz,
                UNIQUE (work_id, position),
                UNIQUE (provider, account, client_id),
                FOREIGN KEY (work_id, provider, account) REFERENCES delivery_request(id, provider, account)
            );
            SQL);
        $this->execute(<<<'SQL'
            CREATE INDEX delivery_gateway ON delivery_attempt (provider, account, gateway_id, recipient_key);
            SQL);
        $this->execute(<<<'SQL'
            CREATE TABLE delivery_event (
                provider text NOT NULL,
                account text NOT NULL,
                event_id text NOT NULL,
                fingerprint text NOT NULL,
                receipt json NOT NULL,
                captured_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                outcome text NOT NULL,
                attempt_id text REFERENCES delivery_attempt(id),
                PRIMARY KEY (provider, account, event_id, fingerprint)
            );
            SQL);
        $this->execute(<<<'SQL'
            CREATE UNIQUE INDEX delivery_consumed ON delivery_event (provider, account, event_id)
                WHERE outcome IN ('Applied', 'Ignored');
            SQL);
        $this->execute(<<<'SQL'
            CREATE INDEX delivery_replay ON delivery_event (provider, account, captured_at)
                WHERE outcome IN ('Unmatched', 'Ambiguous');
            SQL);
    }

    public function safeDown(): void
    {
        $this->dropTable('delivery_event');
        $this->dropTable('delivery_attempt');
        $this->dropTable('delivery_request');
    }
}
