<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;

use function is_string;

/**
 * The input of `deal.forecast.set` (0.17.0): `category` (required key; null clears the override; `closed` is refused
 * by the service with `INPUT_004`) and an optional `reason` (untrusted text, at most 500 characters, checked by the
 * service).
 */
final readonly class CrmApiForecastOverride implements CrmApiInput
{
    /**
     * Wires the input.
     */
    public function __construct(public ?ForecastCategory $category, public ?string $reason = null)
    {
    }

    /**
     * From an input array (`category`, `reason`).
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['category', 'reason']);
        if (!CrmApiFields::has($data, 'category')) {
            throw CrmApiRefusal::missing('category');
        }
        $raw      = $data['category'];
        $category = null;
        if ($raw !== null) {
            $category = is_string($raw) ? ForecastCategory::tryFrom($raw) : null;
            if (!$category instanceof ForecastCategory) {
                throw CrmApiRefusal::malformed('category');
            }
        }

        return new self($category, CrmApiFields::text($data, 'reason', 500));
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return ['category' => $this->category?->value, 'reason' => $this->reason];
    }
}
