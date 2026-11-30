<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\CrmKitBundle\Application\Engagement\EngagementService;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmActivityReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmForecastReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmGoalsReportType;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubject;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\ReportKitBundle\Contract\ContextRef;
use Nowo\ReportKitBundle\Contract\OwnerRef;
use Nowo\ReportKitBundle\Contract\ReportParameters;
use Nowo\ReportKitBundle\Contract\ReportRequest;
use stdClass;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_column;
use function array_keys;
use function array_map;

/**
 * The ReportKit types (0.17.0, FR-073, §13.3 / §13.4): each type built for a recipient with and without each
 * permission through the explicit-actor port; a recipient who lost access gets the "not available" report; amounts
 * only with `amounts_view`; boundaries in the tenant's zone whatever the owner's; without an explicit-actor port every
 * type says "not available: actor access checker not configured" (B-13); a request the subject resolver does not map
 * is not available.
 */
final class ForecastReportsTest extends ForecastTestCase
{
    public function testTheForecastReportFollowsTheRecipientsPermissions(): void
    {
        $this->bootReports();
        $this->salesManager();
        $this->ctx()->grant('acme', 'leo', 'view');
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '100.00', 'EUR', '2026-11-20', 'A');
        $this->dealOf($f['funnel'], 'leo', '50.00', 'EUR', '2026-11-25', 'B');
        $this->calendar()->zones['acme'] = 'Europe/Madrid';
        $type                            = $this->service(CrmForecastReportType::class);
        self::assertSame(['crm_forecast', 'report_kit.crm_forecast.title', 'report_kit.crm_forecast.description', 'NowoCrmKitBundle', 'chart', null], [$type->key(), $type->labelKey(), $type->descriptionKey(), $type->translationDomain(), $type->icon(), $type->permission()]);
        self::assertTrue($type->parameters()->contextRequired);

        // A sales manager, everyone, in a far owner zone: the tenant's zone in the filters line, amounts shown.
        $report = $type->build($this->request('ana', ['kind' => 'month', 'scope' => 'all', 'currency' => 'eur'], 'Pacific/Kiritimati'));
        self::assertStringContainsString('2026-11 (2026-11-01', $report->filters);
        self::assertStringContainsString('Europe/Madrid', $report->filters);
        self::assertStringNotContainsString('Kiritimati', $report->filters);
        $rows = $report->sections[0]->rows;
        self::assertContains('Ana', array_column($rows, 0));
        self::assertContains('Leo', array_column($rows, 0));
        self::assertContains('Total', array_column($rows, 0));
        self::assertContains('150.00', array_map(static fn (array $r): mixed => $r[9] ?? null, $rows), 'the pipeline amount of the total');
        self::assertNull($report->summary);

        // A plain CRM user: own line only, counts without amounts.
        $own = $type->build($this->request('leo', ['kind' => 'month', 'scope' => 'me']));
        self::assertSame(['Leo'], array_column($own->sections[0]->rows, 0));
        self::assertNotNull($own->summary, 'amounts hidden');
        self::assertCount(7, $own->sections[0]->headers);
        // Everyone without forecast_view, or no CRM access at all: not available.
        self::assertSame([], $type->build($this->request('leo', ['scope' => 'all']))->sections);
        self::assertSame('Not available.', $type->build($this->request('mia', []))->summary);

        // A recipient who lost access receives the empty report, never the earlier figures.
        $this->ctx()->grants = [];
        $lost                = $type->build($this->request('ana', ['kind' => 'month', 'scope' => 'all']));
        self::assertSame([], $lost->sections);
        self::assertSame('Not available.', $lost->filters);
    }

    public function testTheGoalsAndActivityReports(): void
    {
        $this->bootReports(['activities' => ['enabled' => true]]);
        $this->salesManager();
        $this->ctx()->grant('acme', 'leo', 'view', 'edit');
        $this->teams()->add('acme', 't1', 'North', ['ana' => 'manager', 'leo' => 'member']);
        $this->goalService()->create(new GoalInput(GoalMetric::DealsCreated, 'actor', 'leo', PeriodKind::Month, '2026-11', 3, name: 'Leo deals'));
        $this->goalService()->create(new GoalInput(GoalMetric::WonAmount, 'team', 't1', PeriodKind::Month, '2026-11', 500000, 'EUR'));
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');

        $goals = $this->service(CrmGoalsReportType::class);
        self::assertSame(['crm_goals', 'target', ['kind', 'offset', 'metric', 'assignee']], [$goals->key(), $goals->icon(), array_keys($goals->parameters()->extra)]);
        $all  = $goals->build($this->request('ana', ['kind' => 'month']));
        $byAs = [];
        foreach ($all->sections[0]->rows as $row) {
            $byAs[(string) $row[0]] = $row;
        }
        self::assertEqualsCanonicalizing(['Leo', 'North'], array_keys($byAs));
        self::assertSame('5000.00 EUR', $byAs['North'][4]);
        self::assertSame(1, $byAs['Leo'][5], 'one deal created');
        self::assertSame('Leo deals', $byAs['Leo'][3]);
        $teams = $goals->build($this->request('ana', ['kind' => 'month', 'assignee' => 'team', 'metric' => 'won_amount']));
        self::assertSame(['North'], array_column($teams->sections[0]->rows, 0));
        // Leo reads his own goal only (no forecast_view, not a manager).
        self::assertContains('Leo', array_column($goals->build($this->request('leo', ['kind' => 'month']))->sections[0]->rows, 0));

        $company = $this->company('Acme');
        $this->actAs('leo', 'view', 'edit');
        $engagements = $this->service(EngagementService::class);
        $engagements->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, new DateTimeImmutable('2026-11-17 09:00', new DateTimeZone('UTC')), 'Intro', null, ActivityDirection::Out));
        $engagements->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Call, new DateTimeImmutable('2026-10-01 09:00', new DateTimeZone('UTC')), 'Old', null, ActivityDirection::Out));
        $this->salesManager();
        $engagements->log(SubjectType::Company, $company, new EngagementInput(ActivityKind::Email, new DateTimeImmutable('2026-11-18 08:00', new DateTimeZone('UTC')), 'Offer', 'Text', ActivityDirection::Out));

        $activity = $this->service(CrmActivityReportType::class);
        self::assertSame(['crm_activity', 'activity', [7, 30, 90]], [$activity->key(), $activity->icon(), $activity->parameters()->periods]);
        $report = $activity->build($this->request('ana', [], 'UTC', 7));
        self::assertSame([['Ana', 0, 0, 1, 1], ['Leo', 1, 0, 0, 1]], $report->sections[0]->rows, 'the October call is outside the 7 days');
        self::assertStringContainsString('2026-11-12', $report->filters);
        // Leo alone: own line; Leo as a manager of the team (forecast_view_team) also reads its members.
        self::assertSame([['Leo', 1, 0, 0, 1]], $activity->build($this->request('leo', [], 'UTC', 7))->sections[0]->rows);
        $this->ctx()->grants = [];
        $this->ctx()->grant('acme', 'ana', 'view', 'forecast_view_team');
        self::assertSame(['Ana', 'Leo'], array_column($activity->build($this->request('ana', [], 'UTC', 7))->sections[0]->rows, 0));
        $this->ctx()->grants = [];
        self::assertSame([], $activity->build($this->request('ana', []))->sections, 'lost access');
    }

    public function testWithoutAnExplicitActorPortOrASubject(): void
    {
        $this->bootReports();
        $this->salesManager();
        $plain = new class implements CrmAccessCheckerInterface {
            public function isGranted(CrmPermission $permission, TenantRef $tenant, ?SubjectRef $subject = null): bool
            {
                return true;
            }

            public function currentActor(): ActorRef
            {
                return new ActorRef('ana');
            }
        };
        $translator = $this->service(TranslatorInterface::class);
        $subjects   = $this->service(CrmReportSubjectResolverInterface::class);
        $type       = new CrmForecastReportType($translator, $subjects, $plain, $this->service(ForecastReader::class));
        $report     = $type->build($this->request('ana', []));
        self::assertSame('Not available: actor access checker not configured.', $report->summary);
        self::assertSame([], $report->sections);
        // The subject resolver maps nobody: not available.
        self::assertSame('Not available.', $this->service(CrmForecastReportType::class)->build($this->request('nobody', []))->summary);
    }

    /**
     * Boots the forecast with a host subject resolver (`test.report_subjects`: every owner of `acme` but `nobody`).
     *
     * @param array<string, mixed> $config
     */
    private function bootReports(array $config = []): void
    {
        $this->boot($config, static function (ServicesConfigurator $s): void {
            $s->set(CrmReportSubjectResolverInterface::class, TestReportSubjects::class)->public();
        });
    }

    /**
     * @param array<string, bool|int|string|null> $extra
     */
    private function request(string $owner, array $extra, string $zone = 'UTC', int $days = 30): ReportRequest
    {
        $context = new ContextRef('organization', 'acme');

        return new ReportRequest(new OwnerRef('user', $owner), new stdClass(), new ReportParameters($days, $context, $extra), [$context], 'en', $zone, new DateTimeImmutable('2026-11-18 10:00:00'), true);
    }
}

/**
 * The host subject resolver of these tests: the `organization` context is the tenant, the owner the actor; `nobody`
 * has no actor.
 */
final class TestReportSubjects implements CrmReportSubjectResolverInterface
{
    public function subject(ReportRequest $request): ?CrmReportSubject
    {
        $context = $request->parameters->context;

        return !$context instanceof ContextRef || $request->owner->id === 'nobody' ? null : new CrmReportSubject(new TenantRef($context->id), new ActorRef($request->owner->id));
    }
}
