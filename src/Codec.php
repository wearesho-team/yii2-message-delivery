<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Yii2;

use DateTimeImmutable;
use Wearesho\Delivery as D;

/** @internal Explicit, lossless snapshots. No serialized PHP objects or credentials. */
final class Codec
{
    public static function encode(array $fields): string
    {
        return json_encode($fields, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function decode(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public static function time(?DateTimeImmutable $time): ?string
    {
        return $time?->format('Y-m-d\TH:i:s.uP');
    }

    public static function receipt(D\DeliveryReceipt $receipt): string
    {
        return self::encode([
            'client' => $receipt->reference->clientId,
            'gateway' => $receipt->reference->gatewayId,
            'receiver' => $receipt->reference->recipientKey,
            'event' => $receipt->eventId,
            'status' => $receipt->status->value,
            'raw' => $receipt->rawStatus,
            'time' => self::time($receipt->occurredAt),
            'channel' => $receipt->channel,
            'reason' => $receipt->reason,
        ]);
    }

    public static function report(D\Scope $scope, string $json): D\DeliveryReceipt
    {
        $data = self::decode($json);
        return new D\DeliveryReceipt(
            new D\Reference($scope, $data['gateway'], $data['client'], $data['receiver']),
            $data['event'],
            D\DeliveryStatus::from($data['status']),
            $data['raw'],
            self::date($data['time']),
            $data['channel'],
            $data['reason'],
        );
    }

    public static function attempt(array $row): D\Attempt
    {
        $message = self::decode($row['message']);
        return new D\Attempt(
            $row['id'],
            new D\Message($message['text'], $message['recipient'], $message['options']),
            $row['client_id'],
            $row['recipient_key'],
        );
    }

    public static function item(array $row): D\History\Item
    {
        $scope = new D\Scope($row['provider'], $row['account']);
        $result = $row['result'] === null ? null : self::decode($row['result']);
        return new D\History\Item(
            $scope,
            $row['request_id'],
            self::attempt($row),
            new DateTimeImmutable($row['claimed_at']),
            $result === null ? null : new D\SubmissionResult(
                $row['id'],
                D\SubmissionStatus::from($result['status']),
                $result['gateway'],
                $result['reason'],
            ),
            self::date($row['recorded_at']),
            $row['gateway_id'],
            $row['receipt'] === null ? null : self::report($scope, $row['receipt']),
            self::date($row['received_at']),
            self::date($row['delivered_at']),
            self::date($row['read_at']),
        );
    }

    private static function date(?string $value): ?DateTimeImmutable
    {
        return $value === null ? null : new DateTimeImmutable($value);
    }
}
