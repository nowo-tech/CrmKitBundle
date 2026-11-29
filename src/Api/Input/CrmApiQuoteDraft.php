<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

/**
 * The texts of a quote draft for `quote.create` (all optional: the deal's title, today + `quotes.validity_days`, the
 * default terms, the default series) and `quote.update` (absent = unchanged; `terms: ""` clears) (0.16.0); `series_key`
 * one of the tenant's series (§30.3).
 */
final readonly class CrmApiQuoteDraft implements CrmApiInput
{
    /**
     * Wires the draft.
     */
    public function __construct(public ?string $title = null, public ?DateImmutable $validUntil = null, public ?string $terms = null, public ?string $seriesKey = null)
    {
    }

    /**
     * From an input array (`title`, `valid_until`, `terms`).
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['title', 'valid_until', 'terms', 'series_key']);
        $terms = CrmApiFields::has($data, 'terms') ? (CrmApiFields::text($data, 'terms', 10000) ?? '') : null;

        return new self(CrmApiFields::text($data, 'title', 400), CrmApiDealFields::date($data, 'valid_until'), $terms, CrmApiFields::text($data, 'series_key', 64));
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return ['title' => $this->title, 'valid_until' => $this->validUntil?->value, 'terms' => $this->terms, 'series_key' => $this->seriesKey];
    }
}
