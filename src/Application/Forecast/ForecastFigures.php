<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use Nowo\CrmKitBundle\Application\Pipeline\Decimal;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Model\Forecast\ForecastSnapshot;
use Nowo\CrmKitBundle\Domain\Read\Forecast\CategoryFigures;
use Nowo\CrmKitBundle\Domain\Service\ForecastMath;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;

use function array_keys;
use function in_array;

/**
 * Sums of the grouped forecast rows (0.17.0, §9.3): per category and currency, never across currencies; deals without
 * an amount count in `count` only (in every currency's view). Decimal sums are added exactly and turned into minor units
 * once per sum. Pure functions.
 *
 * @internal
 */
final class ForecastFigures
{
    /** The categories whose weighted value makes a line's weighted total (open deals). */
    public const OPEN = ['pipeline', 'best_case', 'commit'];

    /**
     * The totals of the rows of the owners (null: every row) in a currency.
     *
     * @param list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}> $rows
     * @param array<string, true>|null $owners owner id => true (`''`: the unassigned deals)
     *
     * @return array<string, array{count: int, sum: string, weighted: string}>
     */
    public static function totals(array $rows, string $currency, ?array $owners): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($owners !== null && !isset($owners[$row['owner'] ?? ''])) {
                continue;
            }
            if ($row['currency'] !== null && $row['currency'] !== $currency) {
                continue;
            }
            $cell = $out[$row['category']] ?? ['count' => 0, 'sum' => '0', 'weighted' => '0'];
            $cell['count'] += $row['count'];
            if ($row['currency'] !== null) {
                $cell['sum']      = Decimal::add($cell['sum'], Decimal::of($row['sum']) ?? '0');
                $cell['weighted'] = Decimal::add($cell['weighted'], Decimal::of($row['weighted']) ?? '0');
            }
            $out[$row['category']] = $cell;
        }

        return $out;
    }

    /**
     * The figures of the totals (amounts null when hidden) and the weighted total of the open categories.
     *
     * @param array<string, array{count: int, sum: string, weighted: string}> $totals
     *
     * @return array{0: array<string, CategoryFigures>, 1: MinorMoney|null, 2: array<string, array{0: int, 1: int}>, 3: int}
     */
    public static function figures(array $totals, string $currency, bool $amounts): array
    {
        $figures  = [];
        $raw      = [];
        $weighted = 0;
        foreach (ForecastCategory::cases() as $category) {
            $cell = $totals[$category->value] ?? ['count' => 0, 'sum' => '0', 'weighted' => '0'];
            $sum  = ForecastMath::minor($cell['sum'], $currency);
            $wsum = ForecastMath::minor($cell['weighted'], $currency, true);
            $open = in_array($category->value, self::OPEN, true);
            $weighted += $open ? $wsum : 0;
            $raw[$category->value]     = [$cell['count'], $category === ForecastCategory::Omitted ? 0 : $sum];
            $figures[$category->value] = new CategoryFigures($cell['count'], $amounts ? new MinorMoney($sum, $currency) : null, $amounts ? new MinorMoney($wsum, $currency) : null);
        }

        return [$figures, $amounts ? new MinorMoney($weighted, $currency) : null, $raw, $weighted];
    }

    /**
     * The figures of a snapshot line, its rows without currency (counts) added.
     *
     * @param list<ForecastSnapshot> $lines the line's rows in the currency and in `''`
     *
     * @return array{0: array<string, CategoryFigures>, 1: MinorMoney|null}
     */
    public static function snapshot(array $lines, string $currency, bool $amounts): array
    {
        $counts   = [];
        $sums     = [];
        $weighted = 0;
        foreach ($lines as $line) {
            foreach ($line->getFigures() as $category => [$count, $minor]) {
                $counts[$category] = ($counts[$category] ?? 0) + $count;
                $sums[$category]   = ($sums[$category] ?? 0) + ($line->getCurrency() === $currency ? $minor : 0);
            }
            $weighted += $line->getCurrency() === $currency ? $line->getWeightedMinor() : 0;
        }
        $figures = [];
        foreach (ForecastCategory::cases() as $category) {
            $figures[$category->value] = new CategoryFigures($counts[$category->value] ?? 0, $amounts ? new MinorMoney($sums[$category->value] ?? 0, $currency) : null, null);
        }

        return [$figures, $amounts ? new MinorMoney($weighted, $currency) : null];
    }

    /**
     * The currencies of the rows, most deals first (ties by code).
     *
     * @param list<array{owner: string|null, currency: string|null, category: string, count: int, sum: string|null, weighted: string|null}> $rows
     *
     * @return list<string>
     */
    public static function currencies(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if ($row['currency'] !== null) {
                $counts[$row['currency']] = ($counts[$row['currency']] ?? 0) + $row['count'];
            }
        }
        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_map('strval', array_keys($counts));
    }
}
