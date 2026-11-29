<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Quote;

/**
 * A numbering sequence (0.16.0, table `crm_sequence`; the key of the QN-1..10 numbering design: tenant, resource,
 * series, period). `next_value` is the next number to give; it is moved only by SQL under the row's lock in the unit
 * that stores the numbered document, so a rolled-back unit leaves no gap. Mapped for the schema only.
 */
class Sequence
{
    /**
     * Wires the row.
     */
    public function __construct(
        private string $tenantId,
        private string $resource,
        private string $seriesKey,
        private string $periodKey,
        private int|string $nextValue = 1,
    ) {
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The resource (`quote`). */
    public function getResource(): string
    {
        return $this->resource;
    }

    /** The series (`''`). */
    public function getSeriesKey(): string
    {
        return $this->seriesKey;
    }

    /** The period (`''`: never reset). */
    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    /** The next value. */
    public function getNextValue(): int
    {
        return (int) $this->nextValue;
    }
}
