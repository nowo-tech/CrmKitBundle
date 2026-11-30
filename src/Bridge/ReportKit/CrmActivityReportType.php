<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Bridge\ReportKit;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\ReportKitBundle\Contract\ParameterSchema;
use Nowo\ReportKitBundle\Contract\Report;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use Nowo\ReportKitBundle\Contract\ReportSection;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_keys;
use function array_map;
use function sprintf;
use function strcmp;
use function usort;

/**
 * `crm_activity` (0.17.0, FR-073; only with `activities.enabled`): the activities logged per person and kind in the
 * last 7, 30 or 90 days of the tenant's calendar (calls, meetings not cancelled, e-mails logged by hand, as the
 * `activities_logged` goal counts them, Q-G-16), for the people whose line the recipient reads (§8: its own; the
 * members of the teams it manages with `forecast_view_team`; everyone with `forecast_view`). Stateless.
 */
final class CrmActivityReportType extends CrmReportType
{
    /** The kinds counted, in column order. */
    private const KINDS = [ActivityKind::Call, ActivityKind::Meeting, ActivityKind::Email];

    /**
     * Wires the collaborators.
     */
    public function __construct(TranslatorInterface $translator, CrmReportSubjectResolverInterface $subjects, CrmAccessCheckerInterface $checker, private readonly ForecastSupport $forecast)
    {
        parent::__construct($translator, $subjects, $checker);
    }

    /**
     * `crm_activity`.
     */
    public function key(): string
    {
        return 'crm_activity';
    }

    /**
     * An activity icon.
     */
    public function icon(): string
    {
        return 'activity';
    }

    /**
     * 7, 30 or 90 days of the tenant context.
     */
    public function parameters(): ParameterSchema
    {
        return new ParameterSchema([7, 30, 90], 30, true, true);
    }

    /**
     * The activities table.
     */
    protected function compose(ReportRequest $request, JobCaller $caller): Report
    {
        $f       = $this->forecast->as($caller);
        $context = $f->pipeline->support->access->context(CrmPermission::View);
        $days    = $request->parameters->periodDays;
        /** @var array{0: string, 1: string, 2: string, 3: array<string, array<string, int>>, 4: array<string, string>} $found */
        $found = $f->pipeline->support->read(static function () use ($f, $context, $days): array { // @igor-ignore - the runner calls this closure at once and keeps nothing
            [$calendar] = $f->calendarOf($context->tenant, $f->store->settings($context->tenant));
            $zone       = $calendar->zone->zone();
            $last       = new DateTimeImmutable($calendar->today($context->now)->value, $zone);
            $first      = $last->modify(sprintf('-%d days', $days - 1));
            $all        = $f->can($context, CrmPermission::ForecastView);
            $readable   = [$context->actor->value => true];
            $managed    = $f->managed($context, $f->memberships($context));
            foreach ($managed === [] ? [] : $f->members($context->tenant, $managed) as $members) {
                foreach ($members as $member) {
                    $readable[$member->actor->value] = true;
                }
            }
            $counts = [];
            foreach ($f->store->activitiesBy($context->tenant, $first->setTimezone(new DateTimeZone('UTC')), $last->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))) as $row) {
                $author = $row['author'];
                if ($author === null || ActorRef::isReserved($author) || (!$all && !isset($readable[$author]))) {
                    continue;
                }
                $counts[$author][$row['kind']] = ($counts[$author][$row['kind']] ?? 0) + $row['count'];
            }
            $names = $f->views->actorNames($context->tenant, array_map('strval', array_keys($counts)));

            return [$first->format('Y-m-d'), $last->format('Y-m-d'), $calendar->zone->value, $counts, $names];
        });
        [$from, $to, $zone, $counts, $names] = $found;
        $rows                                = [];
        foreach ($counts as $author => $kinds) {
            $row   = [$names[(string) $author] ?? (string) $author];
            $total = 0;
            foreach (self::KINDS as $kind) {
                $row[] = $kinds[$kind->value] ?? 0;
                $total += $kinds[$kind->value] ?? 0;
            }
            $row[]  = $total;
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        $headers = [$this->t($request, 'report_kit.col.person')];
        foreach (self::KINDS as $kind) {
            $headers[] = $this->t($request, 'report_kit.kind.' . $kind->value);
        }
        $headers[] = $this->t($request, 'report_kit.col.total');
        $filters   = $this->t($request, 'report_kit.filters.window', ['%from%' => $from, '%to%' => $to, '%zone%' => $zone]);

        return $this->crmReport($request, $filters, [ReportSection::table($this->t($request, 'report_kit.crm_activity.section'), $headers, $rows)]);
    }
}
