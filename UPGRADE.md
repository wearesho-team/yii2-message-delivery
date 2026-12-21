# Yii2 4.0 migration

This draft targets [message-delivery 3.0](https://github.com/wearesho-team/message-delivery/pull/15) on PHP 8.4+.
The draft pins the reviewed commit for tests. Replace the pin with `^3.0` and refresh the lock before release.
Upgrade all consumers of the core interfaces together. Keep the 3.x adapter for core 2.x.

## Migrate history

1. Drain jobs serialized by 3.x with the previous worker code. Outbound jobs in
   4.0 carry only a numeric work ID. Event jobs carry an attempt ID. The old queue item and sync-option contracts are removed.
2. Require PostgreSQL (tested on 14), `pdo_pgsql` and `pgsql`. Configure
   `Wearesho\Delivery\Yii2\Bootstrap` on the console application and run Yii
   migrations. The first new migration creates `delivery_request`, `delivery_attempt`
   and `delivery_event`. The second adds `delivery_status_event` for
   status transitions. Rolling back drops **all** new work, events and reports.
3. Keep the 3.x `message_delivery_history` table. Use `HistoryItem::find()` for
   historical queries, including null or shared external IDs. Avoid writing to
   it or converting ambiguous records automatically. The new repository reads
   only the new tables. Old rows lack a verified account and stable attempt ID.
   Declare any formerly transitive Carbon or environment dependencies you use.
4. Replace `batchService`, `SwitchService` and `FallbackService` with explicit
   account selection before claim. Configure raw scoped services. A deliberate
   second attempt needs its own request and attempt IDs. A transport exception
   or Unknown outcome cannot establish whether the provider accepted a send.

## Ordinary SMS

Use the same consumer for each account or provider. Select its adapter in DI.
For AlphaSMS configure a shared numeric ID allocator. Other adapters prepare
their own keys. Bind `D\SenderInterface` once for the required mode.

```php
use Wearesho\Delivery as D;
use Wearesho\Delivery\Yii2 as Y;

$repository = new Y\Repository(Yii::$app->db);
$sender = new D\Sender($adapter, $repository);
Yii::$container->setSingleton(D\SenderInterface::class, $sender);

function notify(D\SenderInterface $sender, D\Message $one, D\Message $two): array
{
    $result = $sender->send(new D\Message('Hello', '+12025550101'));
    $results = $sender->batch([$one, $two]);
    return [$result, ...$results];
}
```

Each call snapshots admission or submission. Results follow input order even
across different requests. Read `$repository->get($result->attemptId)?->dispatch()`
for a fresh snapshot. Only expose the result after checking the trusted account
and authorization. Use `$result->status->stage()` for Dispatch, Submission or
Delivery. Accepted confirms intake. Delivered and Read confirm delivery.
Processing without a result requires reconciliation. Never resend based on
Unknown or repeat a batch after an ambiguous error. A synchronous
`SubmissionInterrupted` carries input-ordered IDs and the positions of finished,
interrupted and unstarted work.

## Low-level synchronous submission

```php
use Wearesho\Delivery as D;
use Wearesho\Delivery\Yii2 as Y;

$repository = new Y\Repository(Yii::$app->db);
$registry = new Y\Registry($adapter);
$sender = new D\History\Service($registry->get($request->scope), $repository);
$results = $sender->submit($request);
$item = $repository->get($results[0]->attemptId);
```

Pass one prevalidated core request per wire operation with final client IDs and
receiver keys allocated before sending. The bootstrap binds the history interface
to the application's database by default and respects existing bindings. The
optional console controller expects a raw adapter and takes recipient, request ID,
attempt ID and optional client and receiver keys alongside `--message`.

Use the writer at PostgreSQL READ COMMITTED isolation. All history mutations for
a provider/account share a transaction-scoped advisory lock. No network call runs
under this lock. The direct claim and the worker reject an active outer transaction.
A claim with a null result needs investigation. The repository enforces account-wide
request/client uniqueness, global attempt uniqueness, and permits shared gateway
IDs. The snapshot contains message content. Set appropriate access and retention
controls and keep credentials out of options.

## Durable callbacks and polling

```php
foreach ($parser->parse($bytes, $headers) as $receipt) {
    $parser->scope()->assertMatches($receipt->reference->scope);
    $outcome = $repository->apply($receipt);
}
$outcome = $repository->replay($scope, $eventId);
```

Authenticate using a parser selected by a trusted route. Apply valid lookup results
the same way, catching `LookupException` only after consuming the stream. Commit
before acknowledging. Event rows store normalized facts and capture time. Only
Applied or Ignored consumes a scoped event ID. The same consumed facts are Duplicate.
Changed facts against a consumed ID yield Conflict and leave the original intact.
Capture the conflict in your caller if further investigation is needed.

An early report can be Unmatched until the worker records its submission.
Use `replay` after binding. Missing receivers on shared IDs are Ambiguous. Multiple
unresolved variants under the same event ID require explicit disambiguation.
Inspect the unresolved rows, then apply the verified receipt. A verified client
match may recover a gateway ID after an Unknown outcome. The immediate result
remains unchanged. The core projection supplies delivery and read timestamps.

## Optional queue

Install `horat1us/yii2-queue-dispatcher:^1.1` and configure its queue. Use a queue
serializer compatible with PHP job objects. Configure the registry, repository and
queue service in both producer and worker processes.

```php
use Horat1us\Yii\Queue\Dispatcher;

$dispatcher = Yii::$container->get(Dispatcher::class);
$queue = new Y\Queue\Service($repository, $registry, $dispatcher);
Yii::$container->setSingleton(Y\Queue\Service::class, $queue);
$workId = Yii::$app->db->transaction(static fn() => $queue->enqueue($request));
```

For the portable API bind the queue implementation instead of the synchronous one.

```php
$sender = new Y\Queue\Sender($queue, $adapter->scope());
Yii::$container->setSingleton(D\SenderInterface::class, $sender);
$results = Yii::$app->db->transaction(static fn() => $sender->batch([$one, $two]));
```

Queue admission preflights every chunk, reserves the entire batch in a single
transaction and returns Queued with a null submission for each attempt. Inside
an outer transaction, results and visible queued rows are provisional. Rollback
cancels the work. On commit workers reuse the exact snapshots and IDs.
Receipt matching excludes queued work. Reports that arrive during processing
cannot advance the state until a submission has been recorded. Replay these
reports after recording, even when the outcome was Unknown.

The work ID acknowledges local admission only. The dispatcher defers publication
until the outer commit on this database connection. A rollback removes the work.
The worker rereads committed state, so even a job published after a savepoint
rollback is harmless. A conditional claim admits one worker. Already claimed jobs
exit without another send. The core decorator records partial results and Unknown
outcomes if transport fails.

Recover missed publications by calling `$queue->republish($afterId, $pageSize)`.
It returns ready IDs in order. Continue with the last returned ID, then start a new
sweep from zero later. Repeated publication is safe. Claimed work is excluded
even after a worker crash. Reconcile such work with provider evidence before any
manual retry.

## Status events

The outbox stores one row per effective transition alongside each write. Initial
states are Queued or Processing. Delivery reports from webhooks, replay and
polling share the same projection. An updated timestamp alone emits nothing.
The original submission remains available after later evidence changes status.

Use the same configured repository for every producer, including workers,
callback handlers and polling. Register the event worker in the queue process.
The dispatcher below enqueues wakeups. The application's PSR-14 dispatcher
invokes listeners synchronously inside the event worker.

```php
$dispatcher = Yii::$container->get(\Horat1us\Yii\Queue\Dispatcher::class);
$db = Yii::$app->db;
$repository = new Y\Repository($db, events: $dispatcher);
Yii::$container->setSingleton(Y\Repository::class, $repository);
Yii::$container->setSingleton(D\History\RepositoryInterface::class, $repository);
$queue = new Y\Queue\Service($repository, new Y\Registry($adapter), $dispatcher);
Yii::$container->setSingleton(Y\Queue\Service::class, $queue);
$listeners = Yii::$container->get(\Psr\EventDispatcher\EventDispatcherInterface::class);
$worker = new Y\EventWorker($db, $listeners);
Yii::$container->setSingleton(Y\EventWorker::class, $worker);
```

Provide your own [PSR-14](https://www.php-fig.org/psr/psr-14/) implementation.
Use an asynchronous queue. Without a configured event dispatcher on the repository,
transitions still accumulate in PostgreSQL for explicit draining or republication.
Run two independent recovery sweeps. Use `$queue->republish($after, $limit)`
for ready messages and `$worker->republish($dispatcher, $after, $limit)` for
pending status events. Keep separate cursors. Resume each page after its last ID
and restart each sweep at zero. Without a queue, call `$worker->run($attemptId)`
for pending attempts directly.

Event jobs drain in order per attempt. Each event holds a row lock for the
duration of its listener calls. Keep handlers brief. Throwing rolls back the
acknowledgement and leaves the same event at the head for retry. Retry the event
job independently of the outbound message. Delivery is at least once. Make
each listener idempotent by recording its name and `StatusChanged::$eventId`
with its effects, or pass that key to the external system. A previous listener
may already have succeeded. Never infer global ordering from occurrence times.
Set a retention policy for acknowledged events. Keep pending rows for recovery.
