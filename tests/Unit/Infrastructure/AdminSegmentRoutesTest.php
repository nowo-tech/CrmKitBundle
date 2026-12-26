<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AdminRedirectController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Routing\UiRouteLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function file_get_contents;
use function is_string;
use function json_decode;
use function str_starts_with;
use function strlen;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const JSON_THROW_ON_ERROR;

/**
 * 0.20.0 `ui.admin_segment` / `ui.admin_redirects`: the default keeps the 0.19 route collection byte for byte (snapshot
 * `tests/Fixtures/ui-routes-0.19.json`, generated from the 0.19.0 loader); another segment moves only the 13
 * administration routes (Settings becomes `general`) and adds one redirect route per old address, last and with the
 * lowest priority, so a host route at the same address wins.
 */
final class AdminSegmentRoutesTest extends TestCase
{
    /** Route name (without `nowo_crm_kit_`) => old suffix under `/crm/admin`, with every switch on. */
    private const ADMIN_ROUTES = [
        'tags'            => '/tags',
        'tag_edit'        => '/tags/{id}',
        'fields'          => '/fields',
        'field_edit'      => '/fields/{id}',
        'settings'        => '/settings',
        'funnels'         => '/funnels',
        'funnel_new'      => '/funnels/new',
        'funnel_edit'     => '/funnels/{id}',
        'stage_new'       => '/funnels/{id}/stages/new',
        'stage_edit'      => '/stages/{id}',
        'stage_move'      => '/stages/{id}/move/{direction}',
        'funnel_amount'   => '/funnels/{id}/amount/{state}',
        'funnel_forecast' => '/funnels/{id}/forecast',
    ];

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function snapshotCases(): iterable
    {
        yield 'every switch' => ['all', [true, '/crm', true, true, true, true, true, true, true]];
        yield 'minimal' => ['minimal', [true, '/crm']];
        yield 'root path' => ['root', [true, '/']];
    }

    /**
     * @param list<mixed> $args
     */
    #[DataProvider('snapshotCases')]
    public function testTheDefaultSegmentKeepsThe019RoutesByteForByte(string $case, array $args): void
    {
        $expected = self::snapshot()[$case];
        foreach ([[], ['admin'], ['admin', true], ['admin', false]] as $extra) {
            /** @var array{bool, string} $all */
            $all    = [...$args, ...self::fill(count($args)), ...$extra];
            $routes = (new UiRouteLoader(...$all))->load('.');
            self::assertSame($expected, self::describe($routes), $case);
            self::assertSame([], self::priorities($routes), 'no priority with the default segment');
        }
    }

    public function testTheSettingsSegment(): void
    {
        $routes   = $this->loadAll('settings');
        $snapshot = self::snapshot()['all'];
        $actual   = self::describe($routes);

        // The other routes are untouched, in the same order, and before every redirect.
        $others = array_diff_key($snapshot, self::names(''));
        self::assertSame($others, array_intersect_key($actual, $others));
        foreach (self::ADMIN_ROUTES as $name => $suffix) {
            $old = $snapshot['nowo_crm_kit_' . $name];
            $new = $actual['nowo_crm_kit_' . $name];
            self::assertSame('/crm/admin' . $suffix, $old['path']);
            self::assertSame('/crm/settings' . ($name === 'settings' ? '/general' : $suffix), $new['path'], $name);
            $new['path'] = $old['path'];
            self::assertSame($old, $new, $name . ': only the path moves');
        }
        foreach ($actual as $route) {
            self::assertNotSame('/crm/settings', $route['path'], 'the host page <ui.path>/settings stays free');
        }
        self::assertSame('settings', UiRouteLoader::settingsSlug('admin'));
        self::assertSame('general', UiRouteLoader::settingsSlug('settings'));
        self::assertSame('general', UiRouteLoader::settingsSlug('crm-admin'));
    }

    public function testACustomSegmentAndItsRedirects(): void
    {
        $routes   = $this->loadAll('crm-admin');
        $snapshot = self::snapshot()['all'];
        $actual   = self::describe($routes);
        self::assertCount(count($snapshot) + count(self::ADMIN_ROUTES), $actual);
        self::assertSame('/crm/crm-admin/tags/{id}', $actual['nowo_crm_kit_tag_edit']['path']);
        self::assertSame('/crm/crm-admin/general', $actual['nowo_crm_kit_settings']['path']);
        self::assertSame('/crm/crm-admin/stages/{id}/move/{direction}', $actual['nowo_crm_kit_stage_move']['path']);

        // The redirects: last, lowest priority, old path, same methods and requirements, the target's name.
        $redirects = array_slice($actual, count($snapshot), null, true);
        self::assertSame(array_keys(self::names(UiRouteLoader::REDIRECT_ROUTE_PREFIX)), array_keys($redirects));
        foreach (self::ADMIN_ROUTES as $name => $suffix) {
            $old      = $snapshot['nowo_crm_kit_' . $name];
            $redirect = $redirects[UiRouteLoader::REDIRECT_ROUTE_PREFIX . $name];
            self::assertSame('/crm/admin' . $suffix, $redirect['path']);
            self::assertSame($old['methods'], $redirect['methods']);
            self::assertSame($old['requirements'], $redirect['requirements']);
            self::assertSame(['_controller' => AdminRedirectController::class, UiRouteLoader::ROUTE_ATTRIBUTE => true, UiRouteLoader::REDIRECT_ATTRIBUTE => 'nowo_crm_kit_' . $name], $redirect['defaults']);
        }
        $priorities = self::priorities($routes);
        self::assertSame(array_keys($redirects), array_keys($priorities));
        self::assertSame([UiRouteLoader::REDIRECT_PRIORITY], array_values(array_unique($priorities)));
    }

    public function testRedirectsCanBeSwitchedOff(): void
    {
        $actual = self::describe($this->loadAll('settings', false));
        self::assertCount(count(self::snapshot()['all']), $actual);
        self::assertSame([], array_filter($actual, static fn (string $name): bool => str_starts_with($name, UiRouteLoader::REDIRECT_ROUTE_PREFIX), ARRAY_FILTER_USE_KEY));
        self::assertSame('/crm/settings/general', $actual['nowo_crm_kit_settings']['path']);
    }

    public function testOnlyTheRoutesOfTheSwitchedOnAreasGetARedirect(): void
    {
        $routes = (new UiRouteLoader(true, '/crm', adminSegment: 'settings'))->load('.');
        $names  = array_keys(array_filter($routes->all(), static fn (string $name): bool => str_starts_with($name, UiRouteLoader::REDIRECT_ROUTE_PREFIX), ARRAY_FILTER_USE_KEY));
        self::assertSame(['tags', 'tag_edit', 'fields', 'field_edit', 'settings'], array_map(static fn (string $name): string => substr($name, strlen(UiRouteLoader::REDIRECT_ROUTE_PREFIX)), $names));
        self::assertCount(0, (new UiRouteLoader(false, '/crm', adminSegment: 'settings'))->load('.'));
    }

    public function testARedirectNeverShadowsAHostRoute(): void
    {
        $crm = $this->loadAll('settings');
        $crm->addPrefix('/admin');
        $app = new RouteCollection();
        $app->addCollection($crm);
        // A host route at an old address, declared after the CRM import: the host wins.
        $app->add('host_old_tags', new Route('/admin/crm/admin/tags'));
        // A host page at <ui.path>/settings: no CRM route there.
        $app->add('host_settings', new Route('/admin/crm/settings'));
        $matcher = new UrlMatcher($app, new RequestContext());
        self::assertSame('host_old_tags', $matcher->match('/admin/crm/admin/tags')['_route']);
        self::assertSame('host_settings', $matcher->match('/admin/crm/settings')['_route']);
        self::assertSame(UiRouteLoader::REDIRECT_ROUTE_PREFIX . 'fields', $matcher->match('/admin/crm/admin/fields')['_route']);
        self::assertSame('nowo_crm_kit_settings', $matcher->match('/admin/crm/settings/general')['_route']);
        self::assertSame('nowo_crm_kit_tags', $matcher->match('/admin/crm/settings/tags')['_route']);
        $tag = $matcher->match('/admin/crm/admin/tags/01900000-0000-7000-8000-000000000001');
        self::assertSame(UiRouteLoader::REDIRECT_ROUTE_PREFIX . 'tag_edit', $tag['_route']);
        self::assertSame('01900000-0000-7000-8000-000000000001', $tag['id']);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function segments(): iterable
    {
        yield 'admin' => ['admin', true];
        yield 'settings' => ['settings', true];
        yield 'kebab' => ['crm-admin-2', true];
        yield 'digits' => ['2026', true];
        yield 'empty' => ['', false];
        yield 'upper case' => ['Admin', false];
        yield 'slash' => ['a/b', false];
        yield 'leading slash' => ['/admin', false];
        yield 'double hyphen' => ['a--b', false];
        yield 'leading hyphen' => ['-a', false];
        yield 'trailing hyphen' => ['a-', false];
        yield 'underscore' => ['a_b', false];
        yield 'trailing newline' => ["admin\n", false];
        yield 'dot' => ['..', false];
        yield 'reserved record type' => ['companies', false];
        yield 'reserved area' => ['funnels', false];
        yield 'reserved hyphenated' => ['next-actions', false];
        yield 'integer' => [2026, false];
        yield 'null' => [null, false];
    }

    #[DataProvider('segments')]
    public function testTheSegmentRule(mixed $segment, bool $valid): void
    {
        self::assertSame($valid, UiRouteLoader::adminSegmentValid($segment));
        if (!$valid && is_string($segment)) {
            $this->expectException(InvalidArgumentException::class);
            new UiRouteLoader(true, '/crm', adminSegment: $segment);
        }
    }

    private function loadAll(string $segment, bool $redirects = true): RouteCollection
    {
        return (new UiRouteLoader(true, '/crm', true, true, true, true, true, true, true, $segment, $redirects))->load('.');
    }

    /**
     * The defaults of the constructor arguments after the given count (to reach `adminSegment` positionally).
     *
     * @return list<mixed>
     */
    private static function fill(int $from): array
    {
        return array_slice([true, '/crm', false, false, false, false, false, false, false], $from);
    }

    /**
     * @return array<string, true> the administration route names with the prefix (`''`: `nowo_crm_kit_`)
     */
    private static function names(string $prefix): array
    {
        $names = [];
        foreach (self::ADMIN_ROUTES as $name => $unused) {
            $names[($prefix === '' ? 'nowo_crm_kit_' : $prefix) . $name] = true;
        }

        return $names;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function snapshot(): array
    {
        $json = file_get_contents(__DIR__ . '/../../Fixtures/ui-routes-0.19.json');
        self::assertIsString($json);
        /** @var array<string, array<string, array<string, mixed>>> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($data);

        return $data;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function describe(RouteCollection $routes): array
    {
        $list = [];
        foreach ($routes->all() as $name => $r) {
            $list[$name] = ['path' => $r->getPath(), 'methods' => $r->getMethods(), 'requirements' => $r->getRequirements(), 'defaults' => $r->getDefaults(), 'options' => $r->getOptions(), 'host' => $r->getHost(), 'schemes' => $r->getSchemes(), 'condition' => $r->getCondition()];
        }

        return $list;
    }

    /**
     * @return array<string, int>
     */
    private static function priorities(RouteCollection $routes): array
    {
        /** @var array<string, int> $priorities */
        $priorities = (new ReflectionProperty(RouteCollection::class, 'priorities'))->getValue($routes);

        return $priorities;
    }
}
