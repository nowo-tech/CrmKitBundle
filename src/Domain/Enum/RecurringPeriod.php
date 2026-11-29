<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * How often a recurring product or line item is billed (0.14.0, catalogue). A one-off item has no period (null). The
 * monthly recurring revenue of an item is its net amount divided by {@see self::months()}.
 */
enum RecurringPeriod: string
{
    case Monthly     = 'monthly';
    case Quarterly   = 'quarterly';
    case HalfYearly  = 'half_yearly';
    case Yearly      = 'yearly';
    case TwoYearly   = 'two_yearly';
    case ThreeYearly = 'three_yearly';
    case FourYearly  = 'four_yearly';
    case FiveYearly  = 'five_yearly';

    /**
     * The months one billing period covers.
     */
    public function months(): int
    {
        return match ($this) {
            self::Monthly     => 1,
            self::Quarterly   => 3,
            self::HalfYearly  => 6,
            self::Yearly      => 12,
            self::TwoYearly   => 24,
            self::ThreeYearly => 36,
            self::FourYearly  => 48,
            self::FiveYearly  => 60,
        };
    }

    /**
     * The period of HubSpot's `recurringbillingfrequency` value, or null when HubSpot names one the kit does not know.
     */
    public static function fromHubSpot(string $value): ?self
    {
        return match ($value) {
            'monthly'         => self::Monthly,
            'quarterly'       => self::Quarterly,
            'per_six_months'  => self::HalfYearly,
            'annually'        => self::Yearly,
            'per_two_years'   => self::TwoYearly,
            'per_three_years' => self::ThreeYearly,
            'per_four_years'  => self::FourYearly,
            'per_five_years'  => self::FiveYearly,
            default           => null,
        };
    }
}
