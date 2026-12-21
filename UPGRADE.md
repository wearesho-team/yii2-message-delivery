# Yii2 4.0 migration

This draft targets [message-delivery 3.0](https://github.com/wearesho-team/message-delivery/pull/15) on PHP 8.4+.
The draft pins the reviewed commit for tests. Replace the pin with `^3.0` and refresh the lock before release.
Upgrade all consumers of the core interfaces together. Keep the 3.x adapter for core 2.x.

## Migrate history

1. Drain jobs serialized by 3.x with the previous worker code. Jobs in 4.0 contain
   only a numeric work ID. The old queue item and sync-option contracts are removed.
2. Require PostgreSQL (tested on 14), `pdo_pgsql` and `pgsql`. Configure
   `Wearesho\Delivery\Yii2\Bootstrap` on the console application and run Yii
   migrations. The new migration creates `delivery_request`, `delivery_attempt`
   and `delivery_event`. Rolling it back drops **all** new work and reports.
3. Keep the 3.x `message_delivery_history` table. Use `HistoryItem::find()` for
   historical queries, including null or shared external IDs. Avoid writing to
   it or converting ambiguous records automatically. The new repository reads
   only the new tables. Old rows lack a verified account and stable attempt ID.
   Declare any formerly transitive Carbon or environment dependencies you use.
4. Replace `batchService`, `SwitchService` and `FallbackService` with explicit
   account selection before claim. Configure raw scoped services. A deliberate
   second attempt needs its own request and attempt IDs. A transport exception
   or Unknown outcome cannot establish whether the provider accepted a send.

## Synchronous submission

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
