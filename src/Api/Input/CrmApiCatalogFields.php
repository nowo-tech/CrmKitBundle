<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\Discount;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\Quantity;
use Nowo\CrmKitBundle\Domain\Value\TaxRate;

use function is_string;

/**
 * The catalogue's input fields (0.14.0): prices as a decimal string in a currency (`"12.50"` + `"EUR"`, at most the
 * currency's decimals, never a float; a discount amount is in `currency` too), tax rate and discount percents as decimal strings, quantities as decimal
 * strings, billing periods by key. A malformed value is `INPUT_002` on its field. Stateless.
 *
 * @internal
 */
final class CrmApiCatalogFields
{
    /**
     * `unit_price` in `currency` (required with it), or null when `unit_price` is absent / null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function price(array $data): ?MinorMoney
    {
        $amount = $data['unit_price'] ?? null;
        if ($amount === null) {
            self::currency($data);

            return null;
        }
        $currency = self::currency($data) ?? throw CrmApiRefusal::missing('currency');

        return (is_string($amount) ? MinorMoney::parse($amount, $currency) : null) ?? throw CrmApiRefusal::malformed('unit_price');
    }

    /**
     * `currency` (ISO 4217), or null when absent / null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function currency(array $data): ?string
    {
        $currency = $data['currency'] ?? null;
        if ($currency === null) {
            return null;
        }

        return is_string($currency) && MinorMoney::parse('0', $currency) instanceof MinorMoney ? $currency : throw CrmApiRefusal::malformed('currency');
    }

    /**
     * `tax_rate` (a percent string, 0–100), or null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function taxRate(array $data): ?TaxRate
    {
        $value = $data['tax_rate'] ?? null;

        return $value === null ? null : ((is_string($value) ? TaxRate::parse($value) : null) ?? throw CrmApiRefusal::malformed('tax_rate'));
    }

    /**
     * `quantity` (a decimal string > 0), or null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function quantity(array $data): ?Quantity
    {
        $value = $data['quantity'] ?? null;

        return $value === null ? null : ((is_string($value) ? Quantity::parse($value) : null) ?? throw CrmApiRefusal::malformed('quantity'));
    }

    /**
     * `discount_percent` (a percent string) or `discount_amount` (a decimal string in `currency`, which it needs), at
     * most one; null when both are absent / null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function discount(array $data): ?Discount
    {
        $currency = self::currency($data);
        $percent  = $data['discount_percent'] ?? null;
        $amount   = $data['discount_amount'] ?? null;
        if ($percent !== null && $amount !== null) {
            throw CrmApiRefusal::malformed('discount_amount');
        }
        if ($percent !== null) {
            return (is_string($percent) ? Discount::parsePercent($percent) : null) ?? throw CrmApiRefusal::malformed('discount_percent');
        }
        if ($amount === null) {
            return null;
        }
        if ($currency === null) {
            throw CrmApiRefusal::missing('currency');
        }
        $money = is_string($amount) ? MinorMoney::parse($amount, $currency) : null;

        return $money instanceof MinorMoney ? Discount::amount($money->minor) : throw CrmApiRefusal::malformed('discount_amount');
    }

    /**
     * `recurring_period` (a {@see RecurringPeriod} key), or null (one-off).
     *
     * @param array<array-key, mixed> $data
     */
    public static function period(array $data): ?RecurringPeriod
    {
        $value = $data['recurring_period'] ?? null;

        return $value === null ? null : ((is_string($value) ? RecurringPeriod::tryFrom($value) : null) ?? throw CrmApiRefusal::malformed('recurring_period'));
    }
}
