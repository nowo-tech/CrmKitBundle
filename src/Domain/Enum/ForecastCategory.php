<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * The forecast category of a deal (0.17.0, phase G; Beacon spec 254 FR-071, Q-G-4): from its stage, a person's override
 * or its outcome (won ⇒ closed). `omitted` keeps a deal out of the forecast on purpose (HubSpot's "omit").
 */
enum ForecastCategory: string
{
    case Pipeline = 'pipeline';
    case BestCase = 'best_case';
    case Commit   = 'commit';
    case Closed   = 'closed';
    case Omitted  = 'omitted';

    /**
     * Whether a stage mapping or an override may choose it (`closed` comes only from a won deal).
     */
    public function isOverridable(): bool
    {
        return $this !== self::Closed;
    }

    /**
     * The categories a person may choose, in display order.
     *
     * @return list<self>
     */
    public static function choosable(): array
    {
        return [self::Commit, self::BestCase, self::Pipeline, self::Omitted];
    }
}
