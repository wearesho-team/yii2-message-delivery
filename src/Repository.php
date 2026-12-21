<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use Horat1us\Yii\Queue\Dispatcher;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\Item;
use Wearesho\Delivery\History\ReceiptOutcome as Outcome;
use yii\db\Connection;
use yii\db\IntegrityException;

final class Repository implements D\History\RepositoryInterface
{
    private const ITEM = <<<'SQL'
        SELECT a.*, r.request_id, r.claimed_at
        FROM delivery_attempt a JOIN delivery_request r ON r.id = a.work_id
        WHERE
        SQL;

    public readonly Connection $db;
    private ?int $workId = null;

    public function __construct(
        ?Connection $db = null,
        private readonly ?Dispatcher $events = null,
    ) {
        $this->db = $db ?? \Yii::$app->db;
    }

    /** Always called under the same writer transaction and lock as the history change. */
    private function transition(string $attemptId, ?D\Status $previous, D\Status $current): void
    {
        $event = D\StatusChanged::between($attemptId, $previous, $current);
        if ($event === null) {
            return;
        }
        $this->db->createCommand()->insert('delivery_status_event', [
            'event_id' => $event->eventId,
            'attempt_id' => $attemptId,
            'previous_status' => $previous?->value,
            'current_status' => $current->value,
            'occurred_at' => Codec::time($event->occurredAt),
        ])->execute();
        $this->events?->push(new Queue\EventJob($attemptId), $this->db);
    }

    private function outsideTransaction(): void
    {
        if ($this->db->getTransaction()?->getIsActive()) {
            throw new \LogicException('A send requires a committed claim. Use enqueue inside a transaction.');
        }
    }

    /** Serialize all writers for an account, including early events without an attempt row. */
    private function locked(D\Scope $scope, callable $operation): mixed
    {
        return $this->db->useMaster(fn() => $this->db->transaction(function () use ($scope, $operation) {
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => Codec::encode(['message-delivery', $scope->provider, $scope->account])],
            )->queryScalar();
            return $operation();
        }));
    }

    public function claim(D\Request $request): void
    {
        $this->outsideTransaction();
        if ($this->workId === null) {
            $this->insert($request, true);
            return;
        }
        $this->locked($request->scope, function () use ($request) {
            $rows = $this->db->createCommand(
                'UPDATE delivery_request SET claimed_at = clock_timestamp()
                 WHERE id = :id AND claimed_at IS NULL AND provider = :p AND account = :a AND request_id = :r',
                [
                    ':id' => $this->workId, ':p' => $request->scope->provider,
                    ':a' => $request->scope->account, ':r' => $request->id,
                ],
            )->execute();
            if ($rows !== 1) {
                throw new D\DuplicateClaimException('Work already claimed');
            }
            foreach ($request->attempts as $attempt) {
                $this->transition($attempt->id, D\Status::Queued, D\Status::Processing);
            }
        });
    }

    /** @internal Reserve ready work on the same connection as the caller's transaction. */
    public function reserve(D\Request $request): int
    {
        return $this->insert($request, false);
    }

    private function insert(D\Request $request, bool $claim): int
    {
        try {
            return $this->locked($request->scope, function () use ($request, $claim) {
                $scope = [':p' => $request->scope->provider, ':a' => $request->scope->account];
                $work = $this->db->createCommand(
                    'INSERT INTO delivery_request (provider, account, request_id, claimed_at)
                     VALUES (:p, :a, :request, CASE WHEN :claim THEN clock_timestamp() END) RETURNING id',
                    $scope + [
                        ':request' => $request->id,
                        ':claim' => $claim,
                    ],
                )->queryScalar();
                foreach ($request->attempts as $position => $attempt) {
                    $message = $attempt->message;
                    $this->db->createCommand(
                        'INSERT INTO delivery_attempt
                         (id, work_id, position, provider, account, client_id, recipient_key, message)
                         VALUES (:id, :work, :position, :p, :a, :client, :receiver, :message)',
                        $scope + [
                            ':id' => $attempt->id, ':work' => $work, ':position' => $position,
                            ':client' => $attempt->clientId, ':receiver' => $attempt->recipientKey,
                            ':message' => Codec::encode([
                                'text' => $message->getText(),
                                'recipient' => $message->getRecipient(),
                                'options' => $message->getOptions(),
                            ]),
                        ],
                    )->execute();
                    $this->transition($attempt->id, null, $claim ? D\Status::Processing : D\Status::Queued);
                }
                return (int)$work;
            });
        } catch (IntegrityException $error) {
            if (($error->errorInfo[0] ?? null) !== '23505') {
                throw $error;
            }
            throw new D\DuplicateClaimException('Request, attempt or client ID already reserved');
        }
    }

    /** @return list<int> */
    public function ready(int $after = 0, int $limit = 100): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Expected positive page size');
        }
        $ids = $this->db->useMaster(fn() => $this->db->createCommand(
            'SELECT id FROM delivery_request WHERE claimed_at IS NULL AND id > :after ORDER BY id LIMIT :limit',
            [':after' => $after, ':limit' => $limit],
        )->queryColumn());
        return array_map('intval', $ids);
    }

    /** Reload the immutable snapshot on the writer. Only the successful claim reaches the adapter. */
    public function submitReady(int $id, Registry $registry): void
    {
        $this->outsideTransaction();
        $rows = $this->db->useMaster(fn() => $this->db->createCommand(
            'SELECT a.*, r.request_id FROM delivery_request r JOIN delivery_attempt a ON a.work_id = r.id
             WHERE r.id = :id AND r.claimed_at IS NULL ORDER BY a.position',
            [':id' => $id],
        )->queryAll());
        if (!$rows) {
            return;
        }
        $scope = new D\Scope($rows[0]['provider'], $rows[0]['account']);
        $request = new D\Request($scope, $rows[0]['request_id'], ...array_map(Codec::attempt(...), $rows));
        $worker = clone $this;
        $worker->workId = $id;
        $service = new D\History\Service($registry->get($scope), $worker);
        try {
            $service->submit($request);
        } catch (D\DuplicateClaimException) {
            // Another worker won the conditional update.
        }
    }

    public function get(string $attemptId): ?Item
    {
        $row = $this->db->useMaster(fn() => $this->db->createCommand(
            self::ITEM . ' a.id = :id',
            [':id' => $attemptId],
        )->queryOne());
        return $row ? Codec::item($row) : null;
    }

    public function record(D\SubmissionResult $result): void
    {
        $item = $this->get($result->attemptId) ?? throw new \LogicException('Unclaimed attempt');
        if ($item->claimedAt === null) {
            throw new \LogicException('Cannot record before worker claim');
        }
        $this->locked($item->scope, function () use ($result) {
            $affected = $this->db->createCommand(
                'UPDATE delivery_attempt SET result = :result, gateway_id = :gateway, recorded_at = clock_timestamp()
                 FROM delivery_request r WHERE delivery_attempt.id = :id AND delivery_attempt.result IS NULL
                 AND r.id = delivery_attempt.work_id AND r.claimed_at IS NOT NULL',
                [
                    ':id' => $result->attemptId, ':gateway' => $result->gatewayId,
                    ':result' => Codec::encode([
                        'status' => $result->status->value, 'gateway' => $result->gatewayId,
                        'reason' => $result->reason,
                    ]),
                ],
            )->execute();
            if ($affected !== 1) {
                throw new \LogicException('Submission already recorded');
            }
            $this->transition($result->attemptId, D\Status::Processing, D\Status::fromEvidence($result));
        });
    }

    public function apply(D\DeliveryReceipt $receipt): Outcome
    {
        return $this->process($receipt->reference->scope, $receipt->eventId, $receipt);
    }

    public function replay(D\Scope $scope, string $eventId): Outcome
    {
        return $this->process($scope, $eventId, null);
    }

    private function process(D\Scope $scope, string $eventId, ?D\DeliveryReceipt $input): Outcome
    {
        return $this->locked($scope, function () use ($scope, $eventId, $input) {
            $key = [':p' => $scope->provider, ':a' => $scope->account, ':event' => $eventId];
            $events = $this->db->createCommand(
                'SELECT receipt, outcome, fingerprint FROM delivery_event
                 WHERE provider = :p AND account = :a AND event_id = :event',
                $key,
            )->queryAll();

            // Only a matched report consumes an event ID. Retain all unresolved variants.
            $receipt = $input;
            $fingerprint = null;
            foreach ($events as $row) {
                $saved = Codec::report($scope, $row['receipt']);
                $same = $input !== null && $input->equals($saved);
                $old = Outcome::from($row['outcome']);
                if ($old === Outcome::Applied || $old === Outcome::Ignored) {
                    return $input === null || $same ? Outcome::Duplicate : Outcome::Conflict;
                }
                if ($same || ($input === null && count($events) === 1)) {
                    $receipt = $saved;
                    $fingerprint = $row['fingerprint'];
                }
            }
            if ($receipt === null) {
                return $events ? Outcome::Ambiguous : Outcome::Unmatched;
            }
            $json = Codec::receipt($receipt);
            $fingerprint ??= hash('sha256', $json);

            $item = $this->resolve($receipt->reference);
            $result = $item instanceof Item ? $item->project($receipt) : $item;
            if ($result instanceof Item) {
                $this->saveProjection($result);
                $this->transition($item->attempt->id, $item->status(), $result->status());
                $result = Outcome::Applied;
            }
            $this->db->createCommand(
                'INSERT INTO delivery_event (provider, account, event_id, fingerprint, receipt, outcome, attempt_id)
                 VALUES (:p, :a, :event, :hash, :receipt, :outcome, :attempt)
                 ON CONFLICT (provider, account, event_id, fingerprint) DO UPDATE
                 SET outcome = EXCLUDED.outcome, attempt_id = EXCLUDED.attempt_id',
                $key + [
                    ':hash' => $fingerprint, ':receipt' => $json, ':outcome' => $result->value,
                    ':attempt' => $item instanceof Item ? $item->attempt->id : null,
                ],
            )->execute();
            return $result;
        });
    }

    private function saveProjection(Item $item): void
    {
        $this->db->createCommand(
            'UPDATE delivery_attempt SET gateway_id = :gateway, receipt = :receipt, received_at = :received,
             delivered_at = :delivered, read_at = :read WHERE id = :id',
            [
                ':id' => $item->attempt->id, ':gateway' => $item->gatewayId,
                ':receipt' => Codec::receipt($item->receipt), ':received' => Codec::time($item->receivedAt),
                ':delivered' => Codec::time($item->deliveredAt), ':read' => Codec::time($item->readAt),
            ],
        )->execute();
    }

    private function resolve(D\Reference $ref): Item|Outcome
    {
        $rows = $this->db->createCommand(
            self::ITEM . ' r.claimed_at IS NOT NULL AND a.provider = :p AND a.account = :a
                AND (a.client_id = :client OR a.gateway_id = :gateway)',
            [
                ':p' => $ref->scope->provider, ':a' => $ref->scope->account,
                ':client' => $ref->clientId, ':gateway' => $ref->gatewayId,
            ],
        )->queryAll();
        $client = null;
        $gateways = [];
        foreach ($rows as $row) {
            if ($ref->clientId !== null && $row['client_id'] === $ref->clientId) {
                $client = $row;
            }
            if ($ref->gatewayId !== null && $row['gateway_id'] === $ref->gatewayId) {
                $gateways[] = $row;
            }
        }
        if ($ref->clientId !== null) {
            if (!$client) {
                return $gateways ? Outcome::Conflict : Outcome::Unmatched;
            }
            if ($ref->recipientKey !== null && $client['recipient_key'] !== $ref->recipientKey) {
                return Outcome::Conflict;
            }
            if ($client['result'] === null) {
                $sibling = array_any($gateways, static fn($row) => $row['work_id'] === $client['work_id']);
                return !$gateways || $sibling ? Outcome::Unmatched : Outcome::Conflict;
            }
            if ($ref->gatewayId !== null && $client['gateway_id'] !== $ref->gatewayId) {
                // Like MemoryRepository, recover only previously unseen IDs. A wire batch
                // can carry unrelated gateway IDs, even when both recipients are known.
                $status = Codec::item($client)->result->status;
                if (
                    $client['gateway_id'] !== null || $gateways
                    || !in_array($status, [D\SubmissionStatus::Accepted, D\SubmissionStatus::Unknown], true)
                ) {
                    return Outcome::Conflict;
                }
            }
            return $this->matchReceiver([$client], $ref->recipientKey);
        }
        return $gateways ? $this->matchReceiver($gateways, $ref->recipientKey) : Outcome::Unmatched;
    }

    private function matchReceiver(array $rows, ?string $receiver): Item|Outcome
    {
        if ($receiver === null) {
            return count($rows) === 1 && $rows[0]['recipient_key'] === null
                ? Codec::item($rows[0]) : Outcome::Ambiguous;
        }
        $matches = array_values(array_filter($rows, static fn($row) => $row['recipient_key'] === $receiver));
        if ($matches) {
            return count($matches) === 1 ? Codec::item($matches[0]) : Outcome::Ambiguous;
        }
        $pending = (new \yii\db\Query())->from('delivery_attempt')->where([
            'work_id' => array_column($rows, 'work_id'), 'recipient_key' => $receiver, 'result' => null,
        ])->exists($this->db);
        return $pending ? Outcome::Unmatched : Outcome::Conflict;
    }
}
