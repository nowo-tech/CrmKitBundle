<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Infrastructure;

use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AdminRedirectController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Routing\UiRouteLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * 0.20.0: the redirect of an old `<ui.path>/admin/…` address — 301 for GET / HEAD, 308 for the other methods, the path
 * parameters and the query string kept, the target generated from its route name.
 */
final class AdminRedirectControllerTest extends TestCase
{
    private const TAG = '01900000-0000-7000-8000-000000000001';

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function redirects(): iterable
    {
        yield 'GET list with a query' => ['GET', '/crm/admin/tags?q=vip&page=2', '/crm/settings/tags?page=2&q=vip', 301];
        yield 'HEAD' => ['HEAD', '/crm/admin/fields?for=contacts', '/crm/settings/fields?for=contacts', 301];
        yield 'POST keeps the method' => ['POST', '/crm/admin/tags/' . self::TAG, '/crm/settings/tags/' . self::TAG, 308];
        yield 'GET with a parameter' => ['GET', '/crm/admin/tags/' . self::TAG . '?new=1', '/crm/settings/tags/' . self::TAG . '?new=1', 301];
        yield 'settings becomes general' => ['POST', '/crm/admin/settings', '/crm/settings/general', 308];
        yield 'two parameters' => ['POST', '/crm/admin/stages/' . self::TAG . '/move/up', '/crm/settings/stages/' . self::TAG . '/move/up', 308];
        yield 'funnel subpage' => ['GET', '/crm/admin/funnels/' . self::TAG . '/stages/new', '/crm/settings/funnels/' . self::TAG . '/stages/new', 301];
    }

    #[DataProvider('redirects')]
    public function testTheRedirect(string $method, string $uri, string $location, int $status): void
    {
        $routes   = (new UiRouteLoader(true, '/crm', true, adminSegment: 'settings'))->load('.');
        $response = (new AdminRedirectController(new UrlGenerator($routes, new RequestContext())))($this->matched($routes, $method, $uri));
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($location, $response->headers->get('Location'));
    }

    public function testAGeneratedQueryIsExtended(): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with('nowo_crm_kit_tags', ['id' => 'x', 'n' => '3'])->willReturn('/crm/settings/tags?a=1');
        $request = Request::create('/crm/admin/tags?b=2');
        $request->attributes->set(UiRouteLoader::REDIRECT_ATTRIBUTE, 'nowo_crm_kit_tags');
        $request->attributes->set('_route_params', ['id' => 'x', 'n' => 3, '_nowo_crm_kit' => true, 7 => 'numeric key', 'flag' => true, UiRouteLoader::REDIRECT_ATTRIBUTE => 'nowo_crm_kit_tags']);
        self::assertSame('/crm/settings/tags?a=1&b=2', (new AdminRedirectController($urls))($request)->headers->get('Location'));
    }

    public function testNoRouteParametersAtAll(): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->with('nowo_crm_kit_fields', [])->willReturn('/crm/settings/fields');
        $request = Request::create('/crm/admin/fields', 'PUT');
        $request->attributes->set(UiRouteLoader::REDIRECT_ATTRIBUTE, 'nowo_crm_kit_fields');
        $response = (new AdminRedirectController($urls))($request);
        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/crm/settings/fields', $response->headers->get('Location'));
    }

    public function testWithoutATargetNotFound(): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $this->expectException(NotFoundHttpException::class);
        (new AdminRedirectController($urls))(Request::create('/crm/admin/tags'));
    }

    /**
     * The request as the router listener leaves it.
     */
    private function matched(RouteCollection $routes, string $method, string $uri): Request
    {
        $request = Request::create($uri, $method);
        /** @var array<string, mixed> $parameters */
        $parameters = (new UrlMatcher($routes, (new RequestContext())->fromRequest($request)))->matchRequest($request);
        self::assertIsString($parameters['_route']);
        self::assertStringStartsWith(UiRouteLoader::REDIRECT_ROUTE_PREFIX, $parameters['_route']);
        $request->attributes->add($parameters);
        unset($parameters['_route'], $parameters['_controller']);
        $request->attributes->set('_route_params', $parameters);

        return $request;
    }
}
