# Yii2 Message Delivery
[![Test & Lint](https://github.com/wearesho-team/yii2-message-delivery/actions/workflows/php.yml/badge.svg?branch=master)](https://github.com/wearesho-team/yii2-message-delivery/actions/workflows/php.yml)
[![Latest Stable Version](https://poser.pugx.org/wearesho-team/yii2-message-delivery/v/stable.png)](https://packagist.org/packages/wearesho-team/yii2-message-delivery)
[![Total Downloads](https://poser.pugx.org/wearesho-team/yii2-message-delivery/downloads.png)](https://packagist.org/packages/wearesho-team/yii2-message-delivery)
[![codecov](https://codecov.io/gh/wearesho-team/yii2-message-delivery/branch/master/graph/badge.svg)](https://codecov.io/gh/wearesho-team/yii2-message-delivery)

PostgreSQL history and optional after-commit queue support for
[message-delivery 3.0](https://github.com/wearesho-team/message-delivery/pull/15).
PHP 8.4+, Yii 2.0 and PostgreSQL are required.

Read [the 4.0 upgrade guide](UPGRADE.md) for breaking changes, migrations, adapter
registration, synchronous sends, queue recovery and receipt replay.

For ordinary SMS bind `Wearesho\Delivery\SenderInterface` to the core sender or
[queued sender](src/Queue/Sender.php). Both return the same immutable status
snapshots. [Configure status events](UPGRADE.md#status-events) to deliver
PSR-14 transitions independently from outbound messages.

For development, install locked dependencies, configure the isolated PostgreSQL
test database with the `DB_*` variables in `phpunit.xml` and run `composer lint`,
`composer test-pgsql` and `composer cover`. Tests create and drop package tables.

[MIT license](LICENSE)
