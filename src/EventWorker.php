<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use Horat1us\Yii\Queue\Dispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;
use Wearesho\Delivery as D;
use yii\db\Connection;

final readonly class EventWorker
{
    public function __construct(private Connection $db, private EventDispatcherInterface $listeners)
    {
    }

    /** Drain the committed head of this attempt, one transaction per event. */
    public function run(string $attemptId): void
    {
        if ($this->db->getTransaction()?->getIsActive()) {
            throw new \LogicException('Event workers require their own transaction');
        }
        $this->db->useMaster(function () use ($attemptId) {
            while ($this->db->transaction(fn() => $this->publishHead($attemptId))) {
                // Commit the acknowledgement before taking the next event.
            }
        });
    }

    private function publishHead(string $attemptId): bool
    {
        // Select the ID first. Applying SKIP LOCKED to a range could skip a busy predecessor.
        $row = $this->db->createCommand(
            'SELECT * FROM delivery_status_event WHERE published_at IS NULL AND id = (
                SELECT id FROM delivery_status_event
                WHERE attempt_id = :attempt AND published_at IS NULL ORDER BY id LIMIT 1
             ) FOR UPDATE SKIP LOCKED',
            [':attempt' => $attemptId],
        )->queryOne();
        if (!$row) {
            return false;
        }
        $this->listeners->dispatch(new D\StatusChanged(
            $row['event_id'],
            $row['attempt_id'],
            $row['previous_status'] === null ? null : D\Status::from($row['previous_status']),
            D\Status::from($row['current_status']),
            new \DateTimeImmutable($row['occurred_at']),
        ));
        $this->db->createCommand()->update(
            'delivery_status_event',
            ['published_at' => new \yii\db\Expression('clock_timestamp()')],
            ['id' => $row['id']],
        )->execute();
        return true;
    }

    /** @return list<int> Pending head IDs. Resume after the last ID, restart each sweep at zero. */
    public function republish(Dispatcher $queue, int $after = 0, int $limit = 100): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Expected positive page size');
        }
        $rows = $this->db->useMaster(fn() => $this->db->createCommand(
            'SELECT attempt_id, min(id) AS head FROM delivery_status_event WHERE published_at IS NULL
             GROUP BY attempt_id HAVING min(id) > :after ORDER BY head LIMIT :limit',
            [':after' => $after, ':limit' => $limit],
        )->queryAll());
        foreach ($rows as $row) {
            $queue->push(new Queue\EventJob($row['attempt_id']), $this->db);
        }
        return array_map('intval', array_column($rows, 'head'));
    }
}
