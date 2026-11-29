<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * A HubSpot catalogue object the import reads (0.14.0, Beacon spec 254 FR-100 C, `catalog.enabled`): products become
 * catalogue products, line items the line items of the deals an import brought in (by the deals' external references).
 * The value is HubSpot's path segment (`/crm/v3/objects/{value}`). Read-only scopes only (never `e-commerce`).
 */
enum HubSpotCatalog: string
{
    case Product  = 'products';
    case LineItem = 'line_items';

    /**
     * The `object_type` (and `target_type`) of its external references (`product`, `line_item`).
     */
    public function refType(): string
    {
        return match ($this) {
            self::Product  => 'product',
            self::LineItem => 'line_item',
        };
    }

    /**
     * The read scope a token needs.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return ['crm.objects.' . $this->value . '.read'];
    }

    /**
     * The HubSpot properties the import asks for (fixed, data minimisation).
     *
     * @return list<string>
     */
    public function properties(): array
    {
        return match ($this) {
            self::Product  => ['name', 'hs_sku', 'description', 'price', 'recurringbillingfrequency'],
            self::LineItem => ['name', 'hs_sku', 'hs_product_id', 'quantity', 'price', 'discount', 'hs_discount_percentage', 'recurringbillingfrequency', 'hs_line_item_currency_code', 'hs_position_on_quote'],
        };
    }
}
