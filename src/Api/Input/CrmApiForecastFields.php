<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use BackedEnum;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\ExactId;

use function is_string;
use function preg_match;

/**
 * Field rules of the forecast, goal and team inputs (0.17.0): query strings (an empty one is absent), enums, ISO 4217
 * currencies and team / actor ids (ExactId rule). Every refusal is `INPUT_002` on the field.
 *
 * @internal
 */
final class CrmApiForecastFields
{
    /**
     * A string, null when absent, null or empty.
     *
     * @param array<array-key, mixed> $data
     */
    public static function str(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : throw CrmApiRefusal::malformed($key);
    }

    /**
     * A case of a backed enum, null when absent.
     *
     * @template T of BackedEnum
     *
     * @param array<array-key, mixed> $data
     * @param class-string<T> $enum
     *
     * @return T|null
     */
    public static function enum(array $data, string $key, string $enum): ?BackedEnum
    {
        $value = self::str($data, $key);

        return $value === null ? null : ($enum::tryFrom($value) ?? throw CrmApiRefusal::malformed($key));
    }

    /**
     * An ISO 4217 code, null when absent.
     *
     * @param array<array-key, mixed> $data
     */
    public static function currency(array $data, string $key = 'currency'): ?string
    {
        $value = self::str($data, $key);

        return $value === null || preg_match('/\A[A-Z]{3}\z/', $value) === 1 ? $value : throw CrmApiRefusal::malformed($key);
    }

    /**
     * An actor or team id (ExactId rule; never the reserved actor placeholder), null when absent.
     *
     * @param array<array-key, mixed> $data
     */
    public static function ref(array $data, string $key): ?string
    {
        $value = self::str($data, $key);

        return $value === null || (ExactId::isValid($value) && !ActorRef::isReserved($value)) ? $value : throw CrmApiRefusal::malformed($key);
    }
}
