<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Api;

use Nowo\CrmKitBundle\Api\CrmApiOperation;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Api\Controller\CrmApiController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function str_starts_with;

/**
 * Route type `nowo_crm_kit_api` (0.3.0): the `/crm/v1` JSON API under `api.http.prefix` (the loader adds the full
 * base, `nowo_crm_kit.api_path`; the host passes no prefix). Empty while `api.http.enabled` is false; the deal and
 * funnel routes only with `pipeline.enabled`; **(0.17.0)** the forecast, goal and team routes only with `forecast.enabled`;
 * **(0.21.0)** the activity log routes only with `activities.enabled`.
 * Stateless.
 */
final class CrmApiRouteLoader extends Loader
{
    /** Route type. */
    public const TYPE = 'nowo_crm_kit_api';

    /** Request attribute set on every API route. */
    public const ROUTE_ATTRIBUTE = '_nowo_crm_kit_api';

    /** Request attribute naming the operation. */
    public const OPERATION_ATTRIBUTE = '_nowo_crm_kit_api_operation';

    /**
     * Every route: name suffix => [method, path, controller action, operation, extra defaults].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: CrmApiOperation, 4?: array<string, string>}>
     */
    public const ROUTES = [
        'identity'             => ['GET', '/me', 'identity', CrmApiOperation::Identity],
        'tenants'              => ['GET', '/tenants', 'tenants', CrmApiOperation::TenantsList],
        'search'               => ['GET', '/search', 'search', CrmApiOperation::Search],
        'companies_list'       => ['GET', '/companies', 'search', CrmApiOperation::Search, ['types' => 'company']],
        'contacts_list'        => ['GET', '/contacts', 'search', CrmApiOperation::Search, ['types' => 'contact']],
        'company_get'          => ['GET', '/companies/{id}', 'record', CrmApiOperation::CompanyGet, ['type' => 'company']],
        'contact_get'          => ['GET', '/contacts/{id}', 'record', CrmApiOperation::ContactGet, ['type' => 'contact']],
        'company_create'       => ['POST', '/companies', 'create', CrmApiOperation::CompanyCreate, ['type' => 'company']],
        'contact_create'       => ['POST', '/contacts', 'create', CrmApiOperation::ContactCreate, ['type' => 'contact']],
        'company_update'       => ['PATCH', '/companies/{id}', 'update', CrmApiOperation::CompanyUpdate, ['type' => 'company']],
        'contact_update'       => ['PATCH', '/contacts/{id}', 'update', CrmApiOperation::ContactUpdate, ['type' => 'contact']],
        'company_trash'        => ['DELETE', '/companies/{id}', 'trash', CrmApiOperation::RecordTrash, ['type' => 'company']],
        'contact_trash'        => ['DELETE', '/contacts/{id}', 'trash', CrmApiOperation::RecordTrash, ['type' => 'contact']],
        'company_contacts'     => ['GET', '/companies/{id}/contacts', 'affiliations', CrmApiOperation::AffiliationsList, ['type' => 'company']],
        'contact_companies'    => ['GET', '/contacts/{id}/companies', 'affiliations', CrmApiOperation::AffiliationsList, ['type' => 'contact']],
        'affiliation_set'      => ['PUT', '/contacts/{contactId}/companies/{companyId}', 'setAffiliation', CrmApiOperation::AffiliationSet],
        'affiliation_remove'   => ['DELETE', '/contacts/{contactId}/companies/{companyId}', 'removeAffiliation', CrmApiOperation::AffiliationRemove],
        'company_timeline'     => ['GET', '/companies/{id}/timeline', 'timeline', CrmApiOperation::Timeline, ['type' => 'company']],
        'contact_timeline'     => ['GET', '/contacts/{id}/timeline', 'timeline', CrmApiOperation::Timeline, ['type' => 'contact']],
        'deal_timeline'        => ['GET', '/deals/{id}/timeline', 'timeline', CrmApiOperation::Timeline, ['type' => 'deal']],
        'company_notes'        => ['GET', '/companies/{id}/notes', 'notes', CrmApiOperation::NotesList, ['type' => 'company']],
        'contact_notes'        => ['GET', '/contacts/{id}/notes', 'notes', CrmApiOperation::NotesList, ['type' => 'contact']],
        'company_note_add'     => ['POST', '/companies/{id}/notes', 'addNote', CrmApiOperation::NoteAdd, ['type' => 'company']],
        'contact_note_add'     => ['POST', '/contacts/{id}/notes', 'addNote', CrmApiOperation::NoteAdd, ['type' => 'contact']],
        'company_activity_log' => ['POST', '/companies/{id}/activities', 'logActivity', CrmApiOperation::ActivityLog, ['type' => 'company']],
        'contact_activity_log' => ['POST', '/contacts/{id}/activities', 'logActivity', CrmApiOperation::ActivityLog, ['type' => 'contact']],
        'company_tag_add'      => ['PUT', '/companies/{id}/tags/{tagId}', 'tag', CrmApiOperation::TagAdd, ['type' => 'company']],
        'contact_tag_add'      => ['PUT', '/contacts/{id}/tags/{tagId}', 'tag', CrmApiOperation::TagAdd, ['type' => 'contact']],
        'company_tag_remove'   => ['DELETE', '/companies/{id}/tags/{tagId}', 'tag', CrmApiOperation::TagRemove, ['type' => 'company']],
        'contact_tag_remove'   => ['DELETE', '/contacts/{id}/tags/{tagId}', 'tag', CrmApiOperation::TagRemove, ['type' => 'contact']],
        'tags'                 => ['GET', '/tags', 'tags', CrmApiOperation::TagsList],
        'company_links'        => ['GET', '/companies/{id}/links', 'links', CrmApiOperation::LinksList, ['type' => 'company']],
        'contact_links'        => ['GET', '/contacts/{id}/links', 'links', CrmApiOperation::LinksList, ['type' => 'contact']],
        'contact_consents'     => ['GET', '/contacts/{id}/consents', 'consents', CrmApiOperation::ConsentsGet],
        'company_next_action'  => ['POST', '/companies/{id}/next-actions', 'nextAction', CrmApiOperation::NextActionSet, ['type' => 'company']],
        'contact_next_action'  => ['POST', '/contacts/{id}/next-actions', 'nextAction', CrmApiOperation::NextActionSet, ['type' => 'contact']],
        'deal_next_action'     => ['POST', '/deals/{id}/next-actions', 'nextAction', CrmApiOperation::NextActionSet, ['type' => 'deal']],
        'funnels'              => ['GET', '/funnels', 'funnels', CrmApiOperation::FunnelsList],
        'funnel_stats'         => ['GET', '/funnels/{id}/stats', 'stats', CrmApiOperation::FunnelStats],
        'deal_search'          => ['GET', '/deals', 'dealSearch', CrmApiOperation::DealSearch],
        'deal_get'             => ['GET', '/deals/{id}', 'deal', CrmApiOperation::DealGet],
        'deal_create'          => ['POST', '/deals', 'dealCreate', CrmApiOperation::DealCreate],
        'deal_update'          => ['PATCH', '/deals/{id}', 'dealUpdate', CrmApiOperation::DealUpdate],
        'deal_move_stage'      => ['POST', '/deals/{id}/stage', 'dealMove', CrmApiOperation::DealMoveStage],
        'deal_trash'           => ['DELETE', '/deals/{id}', 'dealTrash', CrmApiOperation::DealTrash],
        'product_search'       => ['GET', '/products', 'productSearch', CrmApiOperation::ProductSearch],
        'product_get'          => ['GET', '/products/{id}', 'product', CrmApiOperation::ProductGet],
        'product_create'       => ['POST', '/products', 'productCreate', CrmApiOperation::ProductCreate],
        'product_update'       => ['PATCH', '/products/{id}', 'productUpdate', CrmApiOperation::ProductUpdate],
        'line_items'           => ['GET', '/deals/{id}/line-items', 'lineItems', CrmApiOperation::LineItemsList],
        'line_item_add'        => ['POST', '/deals/{id}/line-items', 'lineItemAdd', CrmApiOperation::LineItemAdd],
        'line_item_update'     => ['PATCH', '/deals/{id}/line-items/{itemId}', 'lineItemUpdate', CrmApiOperation::LineItemUpdate],
        'line_item_remove'     => ['DELETE', '/deals/{id}/line-items/{itemId}', 'lineItemRemove', CrmApiOperation::LineItemRemove],
    ];

    /**
     * The quote routes (0.16.0), apart from {@see self::ROUTES} so each table keeps its exact type.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: CrmApiOperation}>
     */
    public const QUOTE_ROUTES = [
        'quotes'       => ['GET', '/deals/{id}/quotes', 'quotes', CrmApiOperation::QuotesList],
        'quote_create' => ['POST', '/deals/{id}/quotes', 'quoteCreate', CrmApiOperation::QuoteCreate],
        'quote_get'    => ['GET', '/quotes/{id}', 'quote', CrmApiOperation::QuoteGet],
        'quote_update' => ['PATCH', '/quotes/{id}', 'quoteUpdate', CrmApiOperation::QuoteUpdate],
        'quote_revise' => ['POST', '/quotes/{id}/revisions', 'quoteRevise', CrmApiOperation::QuoteRevise],
        'quote_send'   => ['POST', '/quotes/{id}/send', 'quoteSend', CrmApiOperation::QuoteSend],
        'quote_delete' => ['DELETE', '/quotes/{id}', 'quoteDelete', CrmApiOperation::QuoteDelete],
    ];

    /**
     * The forecast, goal and team routes (0.17.0, `forecast.enabled`), apart from the other tables.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: CrmApiOperation}>
     */
    public const FORECAST_ROUTES = [
        'forecast'               => ['GET', '/forecast', 'forecast', CrmApiOperation::ForecastGet],
        'forecast_deals'         => ['GET', '/forecast/deals', 'forecastDeals', CrmApiOperation::ForecastDeals],
        'forecast_period_close'  => ['POST', '/forecast/periods/{key}/close', 'periodClose', CrmApiOperation::ForecastPeriodClose],
        'forecast_period_reopen' => ['POST', '/forecast/periods/{key}/reopen', 'periodReopen', CrmApiOperation::ForecastPeriodReopen],
        'deal_forecast'          => ['GET', '/deals/{id}/forecast', 'dealForecast', CrmApiOperation::DealForecastGet],
        'deal_forecast_set'      => ['PUT', '/deals/{id}/forecast', 'dealForecastSet', CrmApiOperation::DealForecastSet],
        'deal_forecast_history'  => ['GET', '/deals/{id}/forecast/history', 'dealForecastHistory', CrmApiOperation::DealForecastHistory],
        'goals'                  => ['GET', '/goals', 'goals', CrmApiOperation::GoalsList],
        'goal_create'            => ['POST', '/goals', 'goalCreate', CrmApiOperation::GoalCreate],
        'goal_get'               => ['GET', '/goals/{id}', 'goal', CrmApiOperation::GoalGet],
        'goal_update'            => ['PATCH', '/goals/{id}', 'goalUpdate', CrmApiOperation::GoalUpdate],
        'goal_delete'            => ['DELETE', '/goals/{id}', 'goalDelete', CrmApiOperation::GoalDelete],
        'teams'                  => ['GET', '/teams', 'teams', CrmApiOperation::TeamsList],
    ];

    /** Route name prefix. */
    public const NAME_PREFIX = 'nowo_crm_kit_api_';

    /**
     * @param string $path `nowo_crm_kit.api_path`, e.g. `/api/crm/v1`
     * @param bool $catalog `catalog.enabled` (0.14.0: the catalogue routes)
     * @param bool $quotes `quotes.enabled` (0.16.0: the quote routes)
     * @param bool $forecast `forecast.enabled` (0.17.0: the forecast, goal and team routes)
     * @param bool $activities `activities.enabled` (0.21.0: the activity log routes)
     */
    public function __construct(private readonly bool $enabled, private readonly string $path, private readonly bool $pipeline = false, private readonly bool $catalog = false, private readonly bool $quotes = false, private readonly bool $forecast = false, private readonly bool $activities = false)
    {
        parent::__construct();
    }

    /**
     * Every route of both tables.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: CrmApiOperation, 4?: array<string, string>}>
     */
    public static function routes(): array
    {
        $routes = self::ROUTES;
        foreach (self::QUOTE_ROUTES as $name => $route) {
            $routes[$name] = $route;
        }
        foreach (self::FORECAST_ROUTES as $name => $route) {
            $routes[$name] = $route;
        }

        return $routes;
    }

    /**
     * Whether a route of the table needs the funnels.
     */
    public static function needsPipeline(string $path, CrmApiOperation $operation): bool
    {
        return $operation->pipeline() || str_starts_with($path, '/deals');
    }

    /**
     * The routes.
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if (!$this->enabled) {
            return $routes;
        }
        foreach (self::routes() as $name => $route) {
            [$method, $path, $action, $operation] = $route;
            if ((!$this->pipeline && self::needsPipeline($path, $operation)) || (!$this->catalog && $operation->catalog()) || (!$this->quotes && $operation->quotes()) || (!$this->forecast && $operation->forecast()) || (!$this->activities && $operation->activities())) {
                continue;
            }
            $defaults = ['_controller' => CrmApiController::class . '::' . $action, '_format' => 'json', self::ROUTE_ATTRIBUTE => true, self::OPERATION_ATTRIBUTE => $operation->value] + ($route[4] ?? []);
            $routes->add(self::NAME_PREFIX . $name, new Route($this->path . $path, $defaults, [], [], '', [], [$method]));
        }

        return $routes;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
