<?php

declare(strict_types=1);

namespace Wearesho\Delivery\TurboSms;

use Wearesho\Delivery as D;

/** @internal */
final class Report
{
    public static function reason(mixed $value): ?string
    {
        $value = Wire::id($value);
        return $value !== null && preg_match('/^[a-z0-9._-]{1,100}$/iD', $value) ? $value : null;
    }

    public static function poll(D\Scope $scope, array $row): D\DeliveryReceipt
    {
        $channel = $row['channel'] ?? $row['type'] ?? null;
        $reason = self::reason($row['rejected_status'] ?? null);
        $facts = [$row['message_id'], $row['status'] ?? null, $channel, $reason, $row['updated'] ?? null];
        $event = 'poll:' . hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
        return self::create($scope, $row, $event, $channel, $reason, null);
    }

    public static function hook(D\Scope $scope, array $event): D\DeliveryReceipt
    {
        $row = $event['data'] ?? null;
        if (!is_array($row)) {
            throw new D\Exception('Expected a delivery report');
        }
        $channel = match ($event['type'] ?? null) {
            'DLR_SMS_API' => 'sms',
            'DLR_VIBER_API' => $row['channel'] ?? null,
            default => throw new D\Exception('Unsupported event'),
        };
        if (($row['channel'] ?? $channel) !== $channel || $channel === null) {
            throw new D\Exception('Missing or inconsistent delivery channel');
        }
        $time = $row['dlr_date'] ?? null;
        $zone = new \DateTimeZone('Europe/Kyiv');
        $at = is_string($time) && !str_contains($time, "\0")
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, $zone) : false;
        if (!$at || $at->format('Y-m-d H:i:s') !== $time) {
            throw new D\Exception('Invalid delivery time');
        }
        $reason = self::reason($row['error_code'] ?? null);
        return self::create($scope, $row, 'hook:' . $event['id'], $channel, $reason, $at);
    }

    private static function create(
        D\Scope $scope,
        array $row,
        string $event,
        mixed $channel,
        ?string $reason,
        ?\DateTimeImmutable $at,
    ): D\DeliveryReceipt {
        $id = Wire::id($row['message_id'] ?? null);
        $status = $row['status'] ?? null;
        if (
            $id === null || !is_string($status) || trim($status) === ''
            || !in_array($channel, ['viber', 'sms', null], true)
        ) {
            throw new D\Exception('Invalid delivery report');
        }
        $state = match ($status) {
            'DELIVRD', 'Delivered' => D\DeliveryStatus::Delivered,
            'READ', 'Read' => D\DeliveryStatus::Read,
            'UNDELIV', 'Undelivered' => D\DeliveryStatus::Undelivered,
            'REJECTD', 'Rejected' => D\DeliveryStatus::Rejected,
            'EXPIRED', 'Expired' => D\DeliveryStatus::Expired,
            'Queued' => D\DeliveryStatus::Queued,
            'Accepted' => D\DeliveryStatus::Accepted,
            'Sent' => D\DeliveryStatus::Sent,
            'Cancelled' => D\DeliveryStatus::Cancelled,
            'Failed' => D\DeliveryStatus::Failed,
            default => D\DeliveryStatus::Unknown,
        };
        return new D\DeliveryReceipt(new D\Reference($scope, $id), $event, $state, $status, $at, $channel, $reason);
    }
}
