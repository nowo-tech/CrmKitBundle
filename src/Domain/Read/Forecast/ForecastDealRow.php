<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

/**
 * One deal of a drill-down cell (0.17.0): id, title, owner, amount (null without `amounts_view`), effective category
 * and source, expected close or closing time, and the override row's version.
 */
final readonly class ForecastDealRow
{
    /**
     * Wires the view.
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $ownerId,
        public ?MinorMoney $amount,
        public ForecastCategory $category,
        public CategorySource $source,
        public ?DateImmutable $expectedClose,
        public ?DateTimeImmutable $closedAt,
        public int $forecastVersion,
    ) {
    }
}
