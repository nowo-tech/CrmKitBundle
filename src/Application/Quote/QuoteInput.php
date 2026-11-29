<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

/**
 * The texts of a quote draft (0.16.0): title (1–200; null on create = the deal's title, on update = unchanged),
 * validity date (null on create = today + `quotes.validity_days`, on update = unchanged) and terms (≤ 5000; null =
 * the default on create / unchanged on update, `''` clears).
 */
final readonly class QuoteInput
{
    /** Longest title. */
    public const MAX_TITLE = 200;

    /** Longest terms. */
    public const MAX_TERMS = 5000;

    /**
     * Wires the input.
     */
    public function __construct(
        public ?string $title = null,
        public ?DateImmutable $validUntil = null,
        public ?string $terms = null,
    ) {
    }
}
