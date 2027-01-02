<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Api\Input\CrmApiCursor;
use Nowo\CrmKitBundle\Api\Operation\CrmApiCursorCodec;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Psr\Clock\ClockInterface;

use function array_flip;
use function in_array;
use function is_string;
use function preg_match;
use function substr;

/**
 * What the forecast and goal pages share (0.17.0): the offered period kinds and the period of a request, the period
 * and money texts, the zone line of the header (B-9), the people's names, and the sealed cursors of the keyset pages
 * (the reader's plain `sort|id` / `instant|id` / goal id cursors never reach the browser: CrmApiCursorCodec seals them
 * with the page's filters, so a cursor of another list or other filters starts the list again). Stateless.
 *
 * @internal
 */
final readonly class ForecastUi
{
    /** Route parameter requirement of a period key (`2026-11`, `2026-Q1`, `FY2026`). */
    public const KEY_REQUIREMENT = '[0-9]{4}-(?:0[1-9]|1[0-2])|[0-9]{4}-Q[1-4]|FY[0-9]{4}';

    /**
     * Wires the collaborators.
     *
     * @param list<string> $periods `forecast.periods` (the offered kinds, in order)
     */
    public function __construct(
        public UiSupport $ui,
        private CrmApiCursorCodec $cursors,
        private PipelineForms $forms,
        private ClockInterface $clock,
        private array $periods = ['month', 'quarter', 'year'],
    ) {
    }

    /**
     * The period kind choices of the filters and forms (label => value).
     *
     * @return array<string, string>
     */
    public function kinds(): array
    {
        $choices = [];
        foreach ($this->periods as $kind) {
            $choices['forecast.kind.' . $kind] = $kind;
        }

        return $choices;
    }

    /**
     * The period kind of a query (`kind`): an offered one, else the first offered.
     *
     * @param array<string, mixed> $q
     */
    public function kind(array $q): PeriodKind
    {
        $kind = $q['kind'] ?? null;

        return PeriodKind::from(is_string($kind) && in_array($kind, $this->periods, true) ? $kind : $this->periods[0] ?? PeriodKind::Month->value);
    }

    /**
     * The period key of a query (`key`) when it is a key of the kind, else null (the current period).
     *
     * @param array<string, mixed> $q
     */
    public static function key(PeriodKind $kind, array $q): ?string
    {
        $key = $q['key'] ?? null;

        return is_string($key) && ForecastPeriod::keyOf($kind, $key) ? $key : null;
    }

    /**
     * A period in the person's language (0.23.0): "December 2026", "Q1 2026 (April – June 2026)", "Fiscal year 2026
     * (April 2026 – March 2027)". A quarter and a year name the year the fiscal year starts (§10.4), so their months
     * are always shown. The words come from the bundle's catalogues, with or without `ext-intl`.
     */
    public function period(ForecastPeriod $period): string
    {
        $first = new DateTimeImmutable($period->startsOn->value);
        if ($period->kind === PeriodKind::Month) {
            return $this->month($first);
        }
        $last = (new DateTimeImmutable($period->endsOn->value))->modify('-1 day');
        $from = $first->format('Y') === $last->format('Y') ? $this->ui->trans('forecast.month.' . $first->format('n')) : $this->month($first);
        // `2026-Q1` / `FY2026`: the key is checked by ForecastPeriod.
        [$year, $number] = $period->kind === PeriodKind::Quarter ? [substr($period->key, 0, 4), substr($period->key, -1)] : [substr($period->key, 2), ''];

        return $this->ui->trans('forecast.period.' . $period->kind->value, ['%number%' => $number, '%year%' => $year, '%from%' => $from, '%to%' => $this->month($last)]);
    }

    /**
     * A month with its year ("December 2026", "diciembre de 2026").
     */
    private function month(DateTimeImmutable $day): string
    {
        return $this->ui->trans('forecast.period.month', ['%month%' => $this->ui->trans('forecast.month.' . $day->format('n')), '%year%' => $day->format('Y')]);
    }

    /**
     * The header line naming the zone and the fiscal start in use (B-9).
     */
    public function zoneLine(TimeZoneId $zone, int $fiscalStart): string
    {
        return $this->ui->trans('forecast.zone_line', ['%zone%' => $zone->value, '%month%' => $this->ui->trans('forecast.month.' . $fiscalStart)]);
    }

    /**
     * An amount in minor units as the pages print it (0.23.0: in the person's language), or null.
     */
    public function money(?int $minor, ?string $currency): ?string
    {
        if ($minor === null || $currency === null || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            return null;
        }

        return $this->ui->amount((new MinorMoney($minor, $currency))->decimal(), $currency);
    }

    /**
     * Basis points as a percentage with one decimal in the person's language, or null.
     */
    public function percent(?int $bp): ?string
    {
        return $bp === null ? null : $this->ui->percent($bp);
    }

    /**
     * The current instant (the bundle's clock).
     */
    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * The names of the people the CRM knows (id => name; one directory call).
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        $names = [];
        foreach (array_flip($this->forms->owners()) as $id => $name) {
            $names[(string) $id] = (string) $name;
        }

        return $names;
    }

    /**
     * The owner picker (name => id).
     *
     * @return array<string, string>
     */
    public function owners(): array
    {
        return $this->forms->owners();
    }

    /**
     * Seals a reader cursor for the browser, bound to the list and its filters.
     *
     * @param array<string, mixed> $filters
     */
    public function seal(string $list, array $filters, string $cursor): string
    {
        return $this->cursors->seal(CrmApiOperation::DealSearch, CrmApiCursorCodec::filterHash(['ui' => [$list => $filters]]), ['c' => $cursor]);
    }

    /**
     * The reader cursor of a sealed one, or null when absent, tampered with or of other filters (the list starts again).
     *
     * @param array<string, mixed> $filters
     */
    public function open(string $list, array $filters, mixed $sealed): ?string
    {
        if (!is_string($sealed) || $sealed === '') {
            return null;
        }
        try {
            $key = $this->cursors->open(new CrmApiCursor($sealed), CrmApiOperation::DealSearch, CrmApiCursorCodec::filterHash(['ui' => [$list => $filters]]));
        } catch (CrmApiRefusal) {
            return null;
        }

        return is_string($key['c'] ?? null) ? $key['c'] : null;
    }
}
