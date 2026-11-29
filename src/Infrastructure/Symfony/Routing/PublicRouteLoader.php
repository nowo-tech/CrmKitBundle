<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Routing;

use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteLinkController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim;

/**
 * The CRM's public routes (0.16.0, loader type `nowo_crm_kit_public`): the customer's quote answer page and its PDF,
 * only with `quotes.enabled`. The host imports them **outside** the CRM's access control (no sign-in); they carry no
 * `_nowo_crm_kit` attribute, so the CRM's area listener leaves them alone, and are `_stateless` (no session).
 */
final class PublicRouteLoader extends Loader
{
    /** Loader type. */
    public const TYPE = 'nowo_crm_kit_public';

    /** A link token: 43 base64url characters. */
    public const TOKEN = '[A-Za-z0-9_-]{43}';

    /**
     * Wires the settings.
     */
    public function __construct(private readonly bool $quotes = false, private readonly string $path = '/quote')
    {
        parent::__construct();
    }

    /**
     * The routes (none while quotes are off).
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if (!$this->quotes) {
            return $routes;
        }
        $base = rtrim($this->path, '/');
        $c    = QuoteLinkController::class . '::';
        $routes->add('nowo_crm_kit_quote_answer', new Route($base . '/{token}', ['_controller' => $c . 'answer', '_stateless' => true], ['token' => self::TOKEN], [], '', [], ['GET', 'POST']));
        $routes->add('nowo_crm_kit_quote_answer_pdf', new Route($base . '/{token}/pdf', ['_controller' => $c . 'pdf', '_stateless' => true], ['token' => self::TOKEN], [], '', [], ['GET']));

        return $routes;
    }

    /**
     * Whether the resource is this loader's.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
