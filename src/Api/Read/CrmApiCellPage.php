<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Read;

use JsonSerializable;

/**
 * One page of a forecast cell (0.17.0, `forecast.deals`): the deals the person may view, how many deals of the page
 * were hidden (counted, never listed) and the cursor of the next page (null on the last page). No total.
 */
final readonly class CrmApiCellPage implements JsonSerializable
{
    /**
     * @param list<CrmApiItem> $items
     */
    public function __construct(public array $items, public int $hidden, public ?string $nextCursor)
    {
    }

    /**
     * `{items, hidden, next_cursor}`.
     *
     * @return array{items: list<CrmApiItem>, hidden: int, next_cursor: ?string}
     */
    public function jsonSerialize(): array
    {
        return ['items' => $this->items, 'hidden' => $this->hidden, 'next_cursor' => $this->nextCursor];
    }
}
