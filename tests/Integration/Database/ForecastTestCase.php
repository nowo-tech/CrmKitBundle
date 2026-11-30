<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Closure;
use Nowo\CrmKitBundle\Application\Forecast\ForecastReader;
use Nowo\CrmKitBundle\Application\Forecast\ForecastService;
use Nowo\CrmKitBundle\Application\Forecast\GoalReader;
use Nowo\CrmKitBundle\Application\Forecast\GoalService;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Tests\Fixtures\TestCalendar;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function array_replace_recursive;

/**
 * 0.17.0 (phase G): a kernel with the funnels and the forecast, a counting team directory (`test.teams`) and calendar
 * (`test.calendar`), and helpers for funnels and deals.
 */
abstract class ForecastTestCase extends CrmTestCase
{
    /**
     * @param array<string, mixed> $config
     * @param (Closure(ServicesConfigurator): void)|null $more
     */
    protected function boot(array $config = [], ?Closure $more = null): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive([
            'pipeline' => ['enabled' => true],
            'forecast' => ['enabled' => true, 'calendar' => 'test.calendar'],
            'teams'    => ['directory' => 'test.teams'],
        ], $config);
        $this->bootWithUiKit($merged, [], static function (ServicesConfigurator $s) use ($more): void {
            $s->set('test.teams', TestTeams::class)->public();
            $s->set('test.calendar', TestCalendar::class)->public();
            if ($more instanceof Closure) {
                $more($s);
            }
        });
        $this->ctx()->owners['acme'] = ['ana' => 'Ana', 'leo' => 'Leo', 'mia' => 'Mia', 'max' => 'Max'];
    }

    protected function teams(): TestTeams
    {
        $teams = $this->kernel->getContainer()->get('test.teams');
        self::assertInstanceOf(TestTeams::class, $teams);

        return $teams;
    }

    protected function calendar(): TestCalendar
    {
        $calendar = $this->kernel->getContainer()->get('test.calendar');
        self::assertInstanceOf(TestCalendar::class, $calendar);

        return $calendar;
    }

    protected function forecastReader(): ForecastReader
    {
        return $this->service(ForecastReader::class);
    }

    protected function forecasts(): ForecastService
    {
        return $this->service(ForecastService::class);
    }

    protected function goalService(): GoalService
    {
        return $this->service(GoalService::class);
    }

    protected function goalReader(): GoalReader
    {
        return $this->service(GoalReader::class);
    }

    /**
     * A deal funnel "Sales" (open 10 %, won, lost); its id and the stage ids by kind.
     *
     * @return array{funnel: string, open: string, won: string, lost: string}
     */
    protected function funnel(string $name = 'Sales'): array
    {
        $funnel = $this->service(FunnelService::class)->create(FunnelKind::Deal, null, $name);
        $out    = ['funnel' => $funnel, 'open' => '', 'won' => '', 'lost' => ''];
        foreach ($this->service(FunnelReader::class)->funnel($funnel)->stages as $stage) {
            $out[$stage->kind->value] = $stage->id;
        }

        return $out;
    }

    /**
     * A deal of the funnel.
     */
    protected function dealOf(string $funnel, ?string $owner, ?string $amount = null, string $currency = 'EUR', ?string $close = null, string $title = 'Deal'): string
    {
        return $this->service(DealService::class)->create(new DealInput($title, $funnel, null, $this->company('Co ' . $title), null, $owner, $amount === null ? null : new Money($amount, $currency), null, $close === null ? null : new DateImmutable($close)));
    }

    /**
     * Every forecast grant for `ana`.
     */
    protected function salesManager(string $actor = 'ana'): void
    {
        $this->actAs($actor, 'view', 'edit', 'manage', 'amounts_view', 'forecast_view', 'forecast_view_team', 'goals_manage');
    }
}
