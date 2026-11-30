<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use JsonSerializable;
use Nowo\CrmKitBundle\Api\CrmApiGrant;
use Nowo\CrmKitBundle\Api\CrmApiLevel;
use Nowo\CrmKitBundle\Api\CrmApiPrincipal;
use Nowo\CrmKitBundle\Api\CrmApiReach;
use Nowo\CrmKitBundle\Api\Operation\CrmApiForecastOperations;
use Nowo\CrmKitBundle\Application\Pipeline\DealInput;
use Nowo\CrmKitBundle\Application\Pipeline\DealService;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelReader;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;
use Nowo\CrmKitBundle\Domain\Value\Money;
use Nowo\CrmKitBundle\Tests\Fixtures\TestCalendar;
use Nowo\CrmKitBundle\Tests\Fixtures\TestTeams;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_replace_recursive;
use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * 0.17.0 (phase G): the API kernel with the funnels and the forecast on, the counting team directory (`test.teams`) and
 * calendar (`test.calendar`), principals with listed operations and JSON helpers.
 */
abstract class ApiForecastTestCase extends ApiTestCase
{
    /**
     * @param array<string, mixed> $config
     */
    protected function boot(array $config = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive([
            'forecast' => ['enabled' => true, 'calendar' => 'test.calendar'],
            'teams'    => ['directory' => 'test.teams'],
        ], $config);
        $this->bootWithUiKit($merged, [], static function (ServicesConfigurator $s): void {
            $s->set('test.teams', TestTeams::class)->public();
            $s->set('test.calendar', TestCalendar::class)->public();
        });
        $this->ctx()->owners['acme'] = ['ana' => 'Ana', 'leo' => 'Leo', 'mia' => 'Mia', 'max' => 'Max'];
    }

    protected function ops(): CrmApiForecastOperations
    {
        return $this->service(CrmApiForecastOperations::class);
    }

    protected function teams(): TestTeams
    {
        $teams = $this->kernel->getContainer()->get('test.teams');
        self::assertInstanceOf(TestTeams::class, $teams);

        return $teams;
    }

    /**
     * A principal with a level, ticks and explicitly listed operations.
     *
     * @param list<string> $operations
     */
    protected function grantee(string $actor = 'ana', CrmApiLevel $level = CrmApiLevel::Edit, bool $amounts = true, bool $destructive = true, array $operations = [], string $channel = CrmApiPrincipal::CHANNEL_API, string $token = 'tok-1'): CrmApiPrincipal
    {
        return new CrmApiPrincipal(new InMemoryUser($actor, null), new ActorRef($actor), new CrmApiGrant($level, $amounts, false, $destructive, $operations), CrmApiReach::everything(), $token, 'Agent ' . $token, $channel);
    }

    /**
     * Every forecast permission for the actor.
     */
    protected function salesManager(string $actor = 'ana'): void
    {
        $this->ctx()->grant('acme', $actor, 'view', 'edit', 'manage', 'amounts_view', 'forecast_view', 'forecast_view_team', 'goals_manage');
    }

    /**
     * A deal funnel "Sales"; its id and the stage ids by kind.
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
    protected function dealOf(string $funnel, ?string $owner, ?string $amount = null, ?string $close = null, string $title = 'Deal'): string
    {
        return $this->service(DealService::class)->create(new DealInput($title, $funnel, null, $this->company('Co ' . $title), null, $owner, $amount === null ? null : new Money($amount, 'EUR'), null, $close === null ? null : new DateImmutable($close)));
    }

    /**
     * A read model as JSON data.
     *
     * @return array<string, mixed>
     */
    protected function json(JsonSerializable $value): array
    {
        $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $out = [];
        foreach ($data as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * A nested value (`$data[k1][k2]…`), null when missing.
     *
     * @param array<array-key, mixed> $data
     */
    protected static function at(array $data, string|int ...$keys): mixed
    {
        $value = $data;
        foreach ($keys as $key) {
            if (!is_array($value) || !isset($value[$key])) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
