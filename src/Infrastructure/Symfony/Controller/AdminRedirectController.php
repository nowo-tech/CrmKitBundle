<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use Nowo\CrmKitBundle\Infrastructure\Symfony\Routing\UiRouteLoader;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function is_array;
use function is_int;
use function is_string;
use function str_contains;
use function str_starts_with;

/**
 * 0.20.0 (`ui.admin_segment` other than `admin`, `ui.admin_redirects: true`): the old `<ui.path>/admin/…` addresses of
 * the administration pages answer a permanent redirect to the same page under the configured segment — **301** for
 * `GET` / `HEAD`, **308** (the method and the body are kept) for any other method the old route took. The target is
 * generated from the route name the redirect route carries ({@see UiRouteLoader::REDIRECT_ATTRIBUTE}) with the
 * matched path parameters, and the query string is kept. The redirect routes are CRM routes, so the area check of
 * {@see CrmKitAccessListener} runs before this controller, exactly as it ran on the old pages: nobody signed in gets
 * the firewall's entry point, not a redirect. Stateless.
 */
final readonly class AdminRedirectController
{
    /**
     * Wires the URL generator.
     */
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /**
     * The redirect to the page under the configured segment.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $target = $request->attributes->get(UiRouteLoader::REDIRECT_ATTRIBUTE);
        if (!is_string($target) || $target === '') {
            throw new NotFoundHttpException('Not found.');
        }
        $parameters = [];
        $matched    = $request->attributes->get('_route_params');
        foreach (is_array($matched) ? $matched : [] as $name => $value) {
            // Only the path variables: the route's own defaults (`_controller`, the CRM markers) start with "_".
            if (is_string($name) && !str_starts_with($name, '_') && (is_string($value) || is_int($value))) {
                $parameters[$name] = (string) $value;
            }
        }
        $url   = $this->urls->generate($target, $parameters);
        $query = $request->getQueryString();
        if ($query !== null && $query !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . $query;
        }

        return new RedirectResponse($url, $request->isMethod('GET') || $request->isMethod('HEAD') ? Response::HTTP_MOVED_PERMANENTLY : Response::HTTP_PERMANENTLY_REDIRECT);
    }
}
