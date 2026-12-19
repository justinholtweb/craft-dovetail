<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Support;

use CraftCms\Cms\Shared\Contracts\Serializable;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Money\Money;
use Traversable;

/**
 * Turns whatever a field handed us into something JSON can hold. Taken from Archive, which
 * solved the same problem for its export bundles.
 */
final class ValueHelper
{
    /** How deep to recurse before giving up. Guards against a value that references itself. */
    private const int MAX_DEPTH = 12;

    public static function jsonSafe(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            return array_map(fn ($item) => self::jsonSafe($item, $depth + 1), $value);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof Money) {
            return [
                'amount' => $value->getAmount(),
                'currency' => $value->getCurrency()->getCode(),
            ];
        }

        if ($value instanceof Serializable) {
            return self::jsonSafe($value->serialize(), $depth + 1);
        }

        if ($value instanceof Arrayable) {
            return self::jsonSafe($value->toArray(), $depth + 1);
        }

        if ($value instanceof Traversable) {
            return self::jsonSafe(iterator_to_array($value), $depth + 1);
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        if (is_object($value)) {
            return self::jsonSafe(get_object_vars($value), $depth + 1);
        }

        return null;
    }
}
