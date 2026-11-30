<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ForecastPeriod;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Domain\Value\TimeZoneId;
use Nowo\ReportKitBundle\Contract\AbstractReportType;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\Report;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use Nowo\ReportKitBundle\Contract\ReportSection;
use Symfony\Contracts\Translation\TranslatorInterface;

use function in_array;
use function is_int;
use function is_string;
use function round;
use function str_replace;

/**
 * Base of the CRM's ReportKit types (0.17.0, FR-073, §13.3 / §13.4). Every build, interactive or scheduled, maps the
 * request to a tenant and an actor ({@see CrmReportSubjectResolverInterface}) and runs the kit's own readers bound to
 * a {@see JobCaller} of that person, so §8 applies through the explicit-actor port (`view` for anything,
 * `forecast_view` for every line, `forecast_view_team` and the directory for managed teams, `amounts_view` for sums).
 * A recipient who lost access, or a request no tenant answers, gets an empty report with the "not available" note;
 * without an explicit-actor port every type says "not available: actor access checker not configured" (B-13).
 * Period boundaries are the tenant's zone whatever the owner's (the filters line says which). Stateless.
 */
abstract class CrmReportType extends AbstractReportType
{
    /** The kit's translation domain. */
    public const DOMAIN = 'NowoCrmKitBundle';

    /**
     * @param CrmAccessCheckerInterface $checker the kit's explicit-actor checker (`nowo_crm_kit.actor_access_checker`)
     */
    public function __construct(TranslatorInterface $translator, protected readonly CrmReportSubjectResolverInterface $subjects, protected readonly CrmAccessCheckerInterface $checker)
    {
        parent::__construct($translator);
    }

    /**
     * The kit's domain.
     */
    public function translationDomain(): ?string
    {
        return self::DOMAIN;
    }

    /**
     * `report_kit.<key>.title`.
     */
    public function labelKey(): string
    {
        return 'report_kit.' . $this->key() . '.title';
    }

    /**
     * `report_kit.<key>.description`.
     */
    public function descriptionKey(): string
    {
        return 'report_kit.' . $this->key() . '.description';
    }

    /**
     * The report of the request, or the "not available" report.
     */
    final public function build(ReportRequest $request): Report
    {
        if (!$this->checker instanceof CrmActorAccessCheckerInterface) {
            return $this->unavailable($request, 'report_kit.unavailable.checker');
        }
        $subject = $this->subjects->subject($request);
        if (!$subject instanceof CrmReportSubject) {
            return $this->unavailable($request, 'report_kit.unavailable.none');
        }

        try {
            return $this->compose($request, new JobCaller($subject->tenant, ActivityActor::person($subject->actor), $this->checker));
        } catch (AccessDeniedException|NotAvailableException|InvalidInputException) {
            // Lost access (or a configuration the tenant no longer offers): never the figures of another time.
            return $this->unavailable($request, 'report_kit.unavailable.none');
        }
    }

    /**
     * The report for the person of `$caller`.
     *
     * @throws AccessDeniedException|InvalidInputException|NotAvailableException
     */
    abstract protected function compose(ReportRequest $request, JobCaller $caller): Report;

    /**
     * A report with the type's title, the given filters line and sections; the file name base
     * `<type>-<context|all>-<Y-m-d>`.
     *
     * @param list<ReportSection> $sections
     */
    protected function crmReport(ReportRequest $request, string $filters, array $sections, ?string $summary = null): Report
    {
        $context = $request->parameters->context;
        $scope   = $context instanceof ContextRef ? $request->contextLabel ?? $context->id : 'all';

        return new Report(
            $this->t($request, $this->labelKey()),
            $filters,
            $request->now,
            $sections,
            str_replace('_', '-', $this->key()) . '-' . $scope . '-' . $request->now->setTimezone(new DateTimeZone($request->timezone))->format('Y-m-d'),
            $summary,
            [],
            null,
            null,
            $context,
            $request->locale,
        );
    }

    /**
     * The empty report with a "not available" note.
     */
    protected function unavailable(ReportRequest $request, string $note): Report
    {
        $text = $this->t($request, $note);

        return $this->crmReport($request, $text, [], $text);
    }

    /**
     * The filters line of a period: its key, first and last day and the tenant's zone, then the extra parts.
     */
    protected function periodLine(ReportRequest $request, ForecastPeriod $period, TimeZoneId $zone, string $extra): string
    {
        $last = (new DateTimeImmutable($period->endsOn->value, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');

        return $this->t($request, 'report_kit.filters.period', ['%period%' => $period->key, '%from%' => $period->startsOn->value, '%to%' => $last, '%zone%' => $zone->value]) . ' · ' . $extra;
    }

    /**
     * A choice extra, or its default.
     *
     * @param list<string> $allowed
     */
    protected static function choice(ReportRequest $request, string $name, array $allowed, string $default): string
    {
        $value = $request->parameters->extra[$name] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * An int extra, or its default.
     */
    protected static function int(ReportRequest $request, string $name, int $default): int
    {
        $value = $request->parameters->extra[$name] ?? null;

        return is_int($value) ? $value : $default;
    }

    /**
     * An amount as a decimal string (null: hidden or none).
     */
    protected static function money(?MinorMoney $amount): ?string
    {
        return $amount?->decimal();
    }

    /**
     * Basis points as a percentage with one decimal (null stays null).
     */
    protected static function percent(?int $bp): ?float
    {
        return $bp === null ? null : round($bp / 100, 1);
    }
}
