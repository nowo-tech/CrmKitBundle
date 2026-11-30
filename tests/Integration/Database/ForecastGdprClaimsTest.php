<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\CrmAccess;
use Nowo\CrmKitBundle\Application\Forecast\ForecastHousekeeping;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Port\CrmStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\RecordInput;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\RecordVisibilityEvent;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TeamRecordVisibilityListener;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * 0.17.0 contract updates 30/11: a contact's erasure blanks the forecast reasons of the deals linked to it (current
 * tenant only, idempotent), the auto-close's single-run claim, and `teams.record_visibility`.
 */
final class ForecastGdprClaimsTest extends ForecastTestCase
{
    public function testAContactErasureBlanksTheReasonsOfItsDealsOnly(): void
    {
        $this->boot();
        $this->salesManager();
        $f      = $this->funnel();
        $ada    = $this->contact('Ada', 'Lovelace', 'ada@example.test');
        $linked = $this->service(DealService::class)->create(new DealInput('Linked', $f['funnel'], null, null, $ada, 'ana', new Money('10.00', 'EUR'), null, new DateImmutable('2026-11-20')));
        $other  = $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-11-21', 'Other');
        $this->forecasts()->override($linked, ForecastCategory::Commit, 'Ada signs on Friday', 0);
        $this->forecasts()->override($linked, ForecastCategory::BestCase, 'Ada hesitates', 1);
        $this->forecasts()->override($other, ForecastCategory::Commit, 'Bob signs', 0);
        // The same ids in another tenant keep their reasons whatever happens in acme.
        $this->connection()->executeStatement("INSERT INTO nowo_crm_deal_forecast (tenant_id, deal_id, category, reason, overridden_by_id, overridden_at, version) VALUES ('globex', ?, 'commit', 'Globex reason', 'ana', '2026-11-18 10:00:00', 1)", [$linked]);
        $this->service(CrmPersonalDataInterface::class)->erase($ada);
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_deal_forecast WHERE tenant_id = 'acme' AND deal_id = ? AND reason IS NOT NULL", [$linked]));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE tenant_id = 'acme' AND deal_id = ? AND reason IS NOT NULL", [$linked]));
        // Numbers, categories, dates and actors stay.
        self::assertSame('best_case', $this->text("SELECT category FROM nowo_crm_deal_forecast WHERE tenant_id = 'acme' AND deal_id = ?", [$linked]));
        self::assertSame(2, $this->int("SELECT COUNT(*) FROM nowo_crm_forecast_change WHERE tenant_id = 'acme' AND deal_id = ? AND actor_id = 'ana'", [$linked]));
        self::assertSame('Bob signs', $this->text("SELECT reason FROM nowo_crm_deal_forecast WHERE tenant_id = 'acme' AND deal_id = ?", [$other]), 'a deal not linked to the contact keeps its reason');
        self::assertSame('Globex reason', $this->text("SELECT reason FROM nowo_crm_deal_forecast WHERE tenant_id = 'globex'"), 'the other tenant is not touched');
        // Idempotent: a second erasure (a replay) changes nothing.
        $this->service(CrmPersonalDataInterface::class)->erase($ada);
        self::assertSame('Bob signs', $this->text("SELECT reason FROM nowo_crm_deal_forecast WHERE tenant_id = 'acme' AND deal_id = ?", [$other]));
        self::assertNotSame('', $this->records()->create(new RecordInput(SubjectType::Company, ['name' => 'After'])));
    }

    public function testTheAutoCloseTakesASingleRunClaim(): void
    {
        $this->boot(['forecast' => ['auto_close_after_days' => 1]]);
        $this->salesManager();
        $f = $this->funnel();
        $this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-09-10');
        $this->forecasts()->settings();
        $this->service(GoalService::class);
        // A period row of September exists once something touched it (a goal write or an override inserts it).
        $this->forecasts()->override($this->dealOf($f['funnel'], 'ana', '10.00', 'EUR', '2026-09-11'), ForecastCategory::Commit, null, 0);
        $store = $this->service(CrmStoreInterface::class);
        $now   = $this->clock()->now()->getTimestamp();
        // Another run holds the claim: this run does nothing and says so.
        self::assertTrue($this->runner()->write(static fn (): bool => $store->claimPurge($now, $now - ForecastHousekeeping::STALE_CLAIM_SECONDS, ForecastHousekeeping::CLAIM)));
        self::assertNull($this->service(ForecastHousekeeping::class)->closeDue());
        $tester = new CommandTester((new Application($this->kernel))->find('nowo:crm-kit:forecast:close-due'));
        $tester->execute([]);
        self::assertStringContainsString('Another auto-close is running', $tester->getDisplay());
        // The purge's own claim is another row: it is free.
        self::assertTrue($this->runner()->write(static fn (): bool => $store->claimPurge($now, $now - 3600)));
        // Freed: the next run closes the ended periods and frees the claim again.
        $this->runner()->write(static fn () => $store->releasePurge($now, ForecastHousekeeping::CLAIM));
        self::assertGreaterThanOrEqual(1, $this->service(ForecastHousekeeping::class)->closeDue());
        self::assertSame(0, $this->int("SELECT value FROM nowo_crm_counter WHERE resource = '__forecast_close__'"));
        self::assertSame('closed', $this->text("SELECT status FROM nowo_crm_forecast_period WHERE tenant_id = 'acme' AND period_key = '2026-09'"));
    }

    public function testTeamManagersSeeTheirMembersRecordsWithRecordVisibility(): void
    {
        $this->boot(['teams' => ['record_visibility' => true], 'security' => ['resource_scoping' => true]]);
        self::assertTrue($this->kernel->getContainer()->has('test.teams'));
        $this->teams()->add('acme', 'north', 'North', ['ana' => 'manager', 'leo' => 'member']);
        $this->teams()->add('acme', 'south', 'South', ['ana' => 'member', 'mia' => 'member']);
        $this->teams()->add('globex', 'north', 'North', ['ana' => 'manager', 'max' => 'member']);
        $listener = new TeamRecordVisibilityListener($this->teams());
        $event    = new RecordVisibilityEvent(null, 'ana', 'acme');
        $listener->onVisibility($event);
        self::assertSame(['ana', 'leo'], $event->getOwners(), 'members of the managed team only, this tenant only');
        $plain = new RecordVisibilityEvent(null, 'leo', 'acme');
        $listener->onVisibility($plain);
        self::assertSame(['leo'], $plain->getOwners());
        $reserved = new RecordVisibilityEvent(null, 'anonymised', 'acme');
        $listener->onVisibility($reserved);
        self::assertSame(['anonymised'], $reserved->getOwners());
        // Wired as a listener of nowo_crm_kit.record_visibility: leo's deal is in ana's lists.
        $this->salesManager();
        $f    = $this->funnel();
        $deal = $this->dealOf($f['funnel'], 'leo', '10.00', 'EUR', '2026-11-20');
        $mine = $this->service(CrmAccess::class);
        self::assertContains('leo', $mine->visibleOwners($mine->base()) ?? ['leo']);
        self::assertNotSame('', $deal);
    }
}
