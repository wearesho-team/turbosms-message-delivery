<?php

declare(strict_types=1);

namespace Wearesho\Delivery\TurboSms;

use Wearesho\Delivery;

/** @internal */
final class Wire
{
    /** Reject both repeated field names and multiple values. */
    public static function header(array $headers, string $field): string
    {
        $value = null;
        foreach ($headers as $name => $values) {
            if (strcasecmp((string)$name, $field) !== 0) {
                continue;
            }
            if ($value !== null || !is_array($values) || count($values) !== 1 || !is_string($values[0] ?? null)) {
                throw new Delivery\AuthenticationException('Ambiguous authentication header');
            }
            $value = $values[0];
        }
        return $value ?? throw new Delivery\AuthenticationException('Missing authentication header');
    }

    public static function decode(string $body): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new Delivery\Exception('Invalid JSON report', previous: $error);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new Delivery\Exception('Expected an object');
        }
        return $data;
    }

    public static function id(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        return preg_match('/^[^\s\x00-\x1f]+$/D', (string)$value) ? (string)$value : null;
    }
}
