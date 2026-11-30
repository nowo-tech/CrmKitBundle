<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;

use function is_string;
use function preg_match;
use function str_starts_with;

/**
 * A forecast period as the API names it (0.17.0): the kind and the key (`2026-11`, `2026-Q1`, `FY2026`); the key's
 * form gives its kind, so a separate `kind` must agree with it. A null key is the current period of the kind.
 */
final readonly class CrmApiPeriodRef
{
    /**
     * Wires the reference.
     */
    public function __construct(public PeriodKind $kind = PeriodKind::Month, public ?string $key = null)
    {
    }

    /**
     * The period of a key (required).
     *
     * @throws CrmApiRefusal `INPUT_002` (field `period`)
     */
    public static function fromKey(mixed $key): self
    {
        if (!is_string($key) || preg_match(ForecastPeriod::KEY_PATTERN, $key) !== 1) {
            throw CrmApiRefusal::malformed('period');
        }

        return new self(self::kindOf($key), $key);
    }

    /**
     * The period of an input's `kind` and `period` (both optional; `$required` refuses a missing key).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws CrmApiRefusal `INPUT_001` / `INPUT_002` (fields `kind`, `period`)
     */
    public static function fromArray(array $data, bool $required = false, string $kindField = 'kind', string $keyField = 'period'): self
    {
        $rawKind = $data[$kindField] ?? null;
        $kind    = null;
        if ($rawKind !== null) {
            $kind = is_string($rawKind) ? PeriodKind::tryFrom($rawKind) : null;
            if (!$kind instanceof PeriodKind) {
                throw CrmApiRefusal::malformed($kindField);
            }
        }
        $key = $data[$keyField] ?? null;
        if ($key === null || $key === '') {
            return $required ? throw CrmApiRefusal::missing($keyField) : new self($kind ?? PeriodKind::Month);
        }
        if (!is_string($key) || preg_match(ForecastPeriod::KEY_PATTERN, $key) !== 1) {
            throw CrmApiRefusal::malformed($keyField);
        }
        $of = self::kindOf($key);
        if ($kind instanceof PeriodKind && $kind !== $of) {
            throw CrmApiRefusal::malformed($kindField);
        }

        return new self($of, $key);
    }

    /**
     * The kind of a well-formed key.
     */
    private static function kindOf(string $key): PeriodKind
    {
        return match (true) {
            str_starts_with($key, 'FY')    => PeriodKind::Year,
            preg_match('/-Q/', $key) === 1 => PeriodKind::Quarter,
            default                        => PeriodKind::Month,
        };
    }
}
