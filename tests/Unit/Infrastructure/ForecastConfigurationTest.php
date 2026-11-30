<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

use function array_intersect_key;
use function is_array;

/**
 * Phase G (0.17.0, §3): the `teams.*`, `forecast.*`, forecast `security.*` and `gdpr.keep_member_reasons` keys.
 */
final class ForecastConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = $this->process([]);
        self::assertSame(['directory' => null, 'provisioner' => null, 'record_visibility' => false, 'member_aggregates_min_size' => 3], $config['teams']);
        $forecast = $config['forecast'];
        self::assertFalse($forecast['enabled']);
        self::assertNull($forecast['calendar']);
        self::assertSame('UTC', $forecast['default_time_zone']);
        self::assertSame(['month', 'quarter', 'year'], $forecast['periods']);
        self::assertNull($forecast['default_currency']);
        self::assertNull($forecast['auto_close_after_days']);
        self::assertSame(['metrics' => ['won_amount', 'deals_created', 'activities_logged'], 'max_per_tenant' => 5000], $forecast['goals']);
        self::assertTrue($forecast['report_kit']);
        self::assertSame(['ROLE_ADMIN'], $config['security']['forecast_view_roles']);
        self::assertSame(['ROLE_ADMIN'], $config['security']['forecast_view_team_roles']);
        self::assertSame(['ROLE_ADMIN'], $config['security']['goals_manage_roles']);
        self::assertSame('deny', $config['security']['forecast_fallback']);
        self::assertFalse($config['gdpr']['keep_member_reasons']);
        self::assertSame(['goals' => true], array_intersect_key(self::section($config, 'import', 'hubspot'), ['goals' => 1]));
    }

    public function testValidValues(): void
    {
        $config = $this->process([
            'pipeline' => ['enabled' => true],
            'forecast' => ['enabled' => true, 'default_time_zone' => 'Australia/Lord_Howe', 'periods' => ['quarter'], 'default_currency' => 'JPY', 'auto_close_after_days' => 90, 'goals' => ['metrics' => ['deals_created'], 'max_per_tenant' => 1]],
            'teams'    => ['member_aggregates_min_size' => 0],
            'security' => ['forecast_fallback' => 'manage', 'forecast_view_roles' => ['ROLE_SALES']],
            'gdpr'     => ['keep_member_reasons' => true],
        ]);
        self::assertSame('Australia/Lord_Howe', $config['forecast']['default_time_zone']);
        self::assertSame(['quarter'], $config['forecast']['periods']);
        self::assertSame(90, $config['forecast']['auto_close_after_days']);
        self::assertSame(1, self::section($config, 'forecast', 'goals')['max_per_tenant'] ?? null);
        self::assertSame(0, $config['teams']['member_aggregates_min_size']);
        self::assertSame('manage', $config['security']['forecast_fallback']);
        self::assertTrue($config['gdpr']['keep_member_reasons']);
        self::assertSame(1, $this->process(['forecast' => ['auto_close_after_days' => 1]])['forecast']['auto_close_after_days']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'forecast without the funnels' => [['forecast' => ['enabled' => true]], 'forecast.enabled needs pipeline.enabled'];
        yield 'an offset zone' => [['forecast' => ['default_time_zone' => '+02:00']], 'default_time_zone'];
        yield 'an abbreviation' => [['forecast' => ['default_time_zone' => 'CET']], 'default_time_zone'];
        yield 'not a string zone' => [['forecast' => ['default_time_zone' => 5]], 'default_time_zone'];
        yield 'a lower-case currency' => [['forecast' => ['default_currency' => 'eur']], 'default_currency'];
        yield 'a currency with a newline' => [['forecast' => ['default_currency' => "EUR\n"]], 'default_currency'];
        yield 'auto-close 0 days' => [['forecast' => ['auto_close_after_days' => 0]], 'auto_close_after_days'];
        yield 'auto-close 91 days' => [['forecast' => ['auto_close_after_days' => 91]], 'auto_close_after_days'];
        yield 'auto-close as text' => [['forecast' => ['auto_close_after_days' => '7']], 'auto_close_after_days'];
        yield 'an unknown period' => [['forecast' => ['periods' => ['week']]], 'week'];
        yield 'no period' => [['forecast' => ['periods' => []]], 'periods'];
        yield 'tickets before D-1' => [['forecast' => ['goals' => ['metrics' => ['tickets_closed']]]], 'tickets_closed arrives with the tickets'];
        yield 'an unknown metric' => [['forecast' => ['goals' => ['metrics' => ['revenue']]]], 'revenue'];
        yield 'no goal limit' => [['forecast' => ['goals' => ['max_per_tenant' => 0]]], 'max_per_tenant'];
        yield 'a negative minimum size' => [['teams' => ['member_aggregates_min_size' => -1]], 'member_aggregates_min_size'];
        yield 'an unknown fallback' => [['security' => ['forecast_fallback' => 'allow']], 'forecast_fallback'];
        yield 'no forecast viewer role' => [['security' => ['forecast_view_roles' => []]], 'forecast_view_roles'];
        yield 'no team viewer role' => [['security' => ['forecast_view_team_roles' => []]], 'forecast_view_team_roles'];
        yield 'no goals manager role' => [['security' => ['goals_manage_roles' => []]], 'goals_manage_roles'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalid')]
    public function testInvalidValuesAreRefused(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process($config);
    }

    /**
     * @param array<string, array<string, mixed>> $config
     *
     * @return array<mixed>
     */
    private static function section(array $config, string $key, string $child): array
    {
        $value = $config[$key][$child] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array<string, mixed>>
     */
    private function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_crm_kit');
        ConfigurationTree::define($tree->getRootNode());

        /** @var array<string, array<string, mixed>> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }
}
