<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Routing;

use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ActivityController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\AdminController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\CatalogController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ForecastUi;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\GoalController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\HubSpotImportController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\ImportController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineAdminController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\PipelineController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\QuoteController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\RecordPartsController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\TemplateController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim;

/**
 * Route loader `nowo_crm_kit_ui` (contract section 11.1), only when `ui.enabled` (REQ-UI-001: routes are opt-in); the
 * funnel pages (0.3.0) only with `pipeline.enabled` too; the forecast and goal pages (0.17.0) only with
 * `forecast.enabled`. The
 * host imports it with its prefix: `{resource: ., type: nowo_crm_kit_ui}`. Route names `nowo_crm_kit_*`.
 */
final class UiRouteLoader extends Loader
{
    /** Loader type. */
    public const TYPE = 'nowo_crm_kit_ui';

    /** Route attribute that marks the CRM's routes (conflict formatter, exception listener). */
    public const ROUTE_ATTRIBUTE = '_nowo_crm_kit';

    /** 0.10.0: route attribute of the routes whose every denial answers 404 (the HubSpot routes, design FR-001). */
    public const HIDDEN_ATTRIBUTE = '_nowo_crm_kit_hidden';

    /**
     * Wires the settings.
     */
    public function __construct(private readonly bool $enabled = false, private readonly string $path = '/crm', private readonly bool $pipeline = false, private readonly bool $hubspot = false, private readonly bool $activities = false, private readonly bool $templates = false, private readonly bool $catalog = false, private readonly bool $quotes = false, private readonly bool $forecast = false)
    {
        parent::__construct();
    }

    /**
     * The routes (none while the UI is off).
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if (!$this->enabled) {
            return $routes;
        }
        $base = rtrim($this->path, '/');
        $id   = ['id' => RecordId::REQUIREMENT];
        $seg  = ['type' => SubjectType::SEGMENT_REQUIREMENT];
        $r    = RecordController::class . '::';
        $p    = RecordPartsController::class . '::';
        $a    = AdminController::class . '::';
        $i    = ImportController::class . '::';
        $this->add($routes, 'home', $base === '' ? '/' : $base, $r . 'home', ['GET']);
        $this->add($routes, 'list', $base . '/{type}', $r . 'list', ['GET'], $seg);
        $this->add($routes, 'new', $base . '/{type}/new', $r . 'create', ['GET', 'POST'], $seg);
        $this->add($routes, 'show', $base . '/{type}/{id}', $r . 'show', ['GET'], $seg + $id);
        $this->add($routes, 'edit', $base . '/{type}/{id}/edit', $r . 'edit', ['GET', 'POST'], $seg + $id);
        $this->add($routes, 'trash', $base . '/{type}/{id}/trash', $r . 'trash', ['POST'], $seg + $id);
        $this->add($routes, 'restore', $base . '/{type}/{id}/restore', $r . 'restore', ['POST'], $seg + $id);
        $this->add($routes, 'purge', $base . '/{type}/{id}/purge', $r . 'purge', ['POST'], $seg + $id);
        $this->add($routes, 'merge', $base . '/{type}/{id}/merge', $r . 'merge', ['GET', 'POST'], $seg + $id);
        $this->add($routes, 'export', $base . '/{type}/export.csv', $r . 'export', ['GET'], $seg);
        $this->add($routes, 'note_add', $base . '/{type}/{id}/notes', $p . 'addNote', ['POST'], $seg + $id);
        $this->add($routes, 'note_edit', $base . '/notes/{id}/edit', $p . 'editNote', ['POST'], $id);
        $this->add($routes, 'note_delete', $base . '/notes/{id}/delete', $p . 'deleteNote', ['POST'], $id);
        $this->add($routes, 'tags_assign', $base . '/{type}/{id}/tags', $p . 'assignTags', ['POST'], $seg + $id);
        $this->add($routes, 'link_search', $base . '/{type}/{id}/links/search', $p . 'searchLinks', ['GET'], $seg + $id);
        $this->add($routes, 'link_add', $base . '/{type}/{id}/links', $p . 'addLink', ['POST'], $seg + $id);
        $this->add($routes, 'link_remove', $base . '/links/{id}/remove', $p . 'removeLink', ['POST'], $id);
        $this->add($routes, 'affiliate', $base . '/contacts/{id}/affiliations', $p . 'affiliate', ['POST'], $id);
        $this->add($routes, 'primary_contact_clear', $base . '/companies/{id}/primary-contact/clear', $p . 'primaryContact', ['POST'], $id);
        $this->add($routes, 'primary_contact', $base . '/companies/{id}/primary-contact/{contact}', $p . 'primaryContact', ['POST'], $id + ['contact' => RecordId::REQUIREMENT]);
        $this->add($routes, 'unaffiliate', $base . '/affiliations/{id}/remove', $p . 'unaffiliate', ['POST'], $id);
        $this->add($routes, 'consent', $base . '/contacts/{id}/consent', $p . 'consent', ['POST'], $id);
        $this->add($routes, 'vcard', $base . '/contacts/{id}/vcard', $p . 'vcard', ['GET'], $id);
        $this->add($routes, 'gdpr_export', $base . '/contacts/{id}/gdpr-export', $p . 'gdprExport', ['POST'], $id);
        $this->add($routes, 'erase', $base . '/contacts/{id}/erase', $p . 'erase', ['POST'], $id);
        $this->add($routes, 'import', $base . '/import', $i . 'index', ['GET', 'POST']);
        if ($this->hubspot) {
            // 0.10.0, before /import/{id} (the requirement keeps them apart anyway).
            $h = HubSpotImportController::class . '::';
            $this->add($routes, 'hubspot', $base . '/import/hubspot', $h . 'index', ['GET'], hidden: true);
            $this->add($routes, 'hubspot_connect', $base . '/import/hubspot/connect', $h . 'connect', ['GET', 'POST'], hidden: true);
            $this->add($routes, 'hubspot_disconnect', $base . '/import/hubspot/disconnect', $h . 'disconnect', ['POST'], hidden: true);
            $this->add($routes, 'hubspot_new', $base . '/import/hubspot/new', $h . 'start', ['GET', 'POST'], hidden: true);
            $this->add($routes, 'hubspot_mapping', $base . '/import/hubspot/{id}/mapping', $h . 'mapping', ['GET', 'POST'], $id, true);
        }
        $this->add($routes, 'import_show', $base . '/import/{id}', $i . 'show', ['GET', 'POST'], $id);
        $this->add($routes, 'tags', $base . '/admin/tags', $a . 'tags', ['GET', 'POST']);
        $this->add($routes, 'tag_edit', $base . '/admin/tags/{id}', $a . 'tag', ['GET', 'POST'], $id);
        $this->add($routes, 'fields', $base . '/admin/fields', $a . 'fields', ['GET', 'POST']);
        $this->add($routes, 'field_edit', $base . '/admin/fields/{id}', $a . 'field', ['GET', 'POST'], $id);
        $this->add($routes, 'settings', $base . '/admin/settings', $a . 'settings', ['GET', 'POST']);
        if ($this->pipeline) {
            $this->pipeline($routes, $base, $id);
        }
        if ($this->pipeline && $this->catalog) {
            $this->catalog($routes, $base, $id);
        }
        if ($this->pipeline && $this->catalog && $this->quotes) {
            $this->quotes($routes, $base, $id);
        }
        if ($this->pipeline && $this->forecast) {
            $this->forecast($routes, $base, $id);
        }
        if ($this->activities) {
            $this->activities($routes, $base, $id, $seg);
        }
        if ($this->activities && $this->templates) {
            $this->templates($routes, $base, $id);
        }

        return $routes;
    }

    /**
     * The funnel pages (0.3.0, `pipeline.enabled`). 0.9.0: the forms' own pages (GET on move, trash, purge, next action,
     * lifecycle and stage edit; new funnel, new stage) for `ui.pipeline_forms: dialog`.
     *
     * @param array<string, string> $id
     */
    private function pipeline(RouteCollection $routes, string $base, array $id): void
    {
        $d = PipelineController::class . '::';
        $f = PipelineAdminController::class . '::';
        $this->add($routes, 'deals', $base . '/deals', $d . 'list', ['GET']);
        $this->add($routes, 'deal_new', $base . '/deals/new', $d . 'create', ['GET', 'POST']);
        $this->add($routes, 'deal_show', $base . '/deals/{id}', $d . 'show', ['GET'], $id);
        $this->add($routes, 'deal_edit', $base . '/deals/{id}/edit', $d . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'deal_move', $base . '/deals/{id}/stage', $d . 'move', ['GET', 'POST'], $id);
        $this->add($routes, 'deal_trash', $base . '/deals/{id}/trash', $d . 'trash', ['GET', 'POST'], $id);
        $this->add($routes, 'deal_restore', $base . '/deals/{id}/restore', $d . 'restore', ['POST'], $id);
        $this->add($routes, 'deal_purge', $base . '/deals/{id}/purge', $d . 'purge', ['GET', 'POST'], $id);
        $this->add($routes, 'deal_board', $base . '/funnels/{id}/board', $d . 'board', ['GET'], $id);
        $this->add($routes, 'next_action_add', $base . '/{type}/{id}/next-actions', $d . 'addNextAction', ['GET', 'POST'], ['type' => 'companies|contacts|deals'] + $id);
        $this->add($routes, 'next_action_close', $base . '/next-actions/{id}/{action}', $d . 'closeNextAction', ['POST'], $id + ['action' => 'done|cancel']);
        $this->add($routes, 'lifecycle', $base . '/{type}/{id}/lifecycle', $d . 'lifecycle', ['GET', 'POST'], ['type' => SubjectType::SEGMENT_REQUIREMENT] + $id);
        $this->add($routes, 'funnel_stats', $base . '/funnels/{id}/stats', $f . 'stats', ['GET'], $id);
        $this->add($routes, 'funnel_stats_csv', $base . '/funnels/{id}/stats.csv', $f . 'statsCsv', ['GET'], $id);
        $this->add($routes, 'funnels', $base . '/admin/funnels', $f . 'funnels', ['GET', 'POST']);
        $this->add($routes, 'funnel_new', $base . '/admin/funnels/new', $f . 'funnelNew', ['GET', 'POST']);
        $this->add($routes, 'funnel_edit', $base . '/admin/funnels/{id}', $f . 'funnel', ['GET', 'POST'], $id);
        $this->add($routes, 'stage_new', $base . '/admin/funnels/{id}/stages/new', $f . 'stageNew', ['GET', 'POST'], $id);
        $this->add($routes, 'stage_edit', $base . '/admin/stages/{id}', $f . 'stage', ['GET', 'POST'], $id);
        $this->add($routes, 'stage_move', $base . '/admin/stages/{id}/move/{direction}', $f . 'moveStage', ['POST'], $id + ['direction' => 'up|down']);
    }

    /**
     * The forecast and the goals (0.17.0, `forecast.enabled` with `pipeline.enabled`; contract §13.1): the forecast page
     * and its drill-down, a deal's override and history dialogs, period close / reopen (`kind` and `version` in the
     * query), the goals page with its dialogs and delete, and the stage mapping of a deal funnel.
     *
     * @param array<string, string> $id
     */
    private function forecast(RouteCollection $routes, string $base, array $id): void
    {
        $c   = ForecastController::class . '::';
        $g   = GoalController::class . '::';
        $key = ['key' => ForecastUi::KEY_REQUIREMENT];
        $this->add($routes, 'forecast', $base . '/forecast', $c . 'forecast', ['GET']);
        $this->add($routes, 'forecast_deals', $base . '/forecast/deals', $c . 'deals', ['GET']);
        $this->add($routes, 'forecast_close', $base . '/forecast/periods/{key}/close', $c . 'close', ['GET', 'POST'], $key);
        $this->add($routes, 'forecast_reopen', $base . '/forecast/periods/{key}/reopen', $c . 'reopen', ['POST'], $key);
        $this->add($routes, 'forecast_override', $base . '/deals/{id}/forecast', $c . 'override', ['GET', 'POST'], $id);
        $this->add($routes, 'forecast_history', $base . '/deals/{id}/forecast/history', $c . 'history', ['GET'], $id);
        $this->add($routes, 'goals', $base . '/goals', $g . 'list', ['GET']);
        $this->add($routes, 'goal_new', $base . '/goals/new', $g . 'create', ['GET', 'POST']);
        $this->add($routes, 'goal_edit', $base . '/goals/{id}/edit', $g . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'goal_delete', $base . '/goals/{id}/delete', $g . 'delete', ['POST'], $id);
        $this->add($routes, 'funnel_forecast', $base . '/admin/funnels/{id}/forecast', $c . 'mapping', ['GET', 'POST'], $id);
    }

    /**
     * The quotes (0.16.0, `quotes.enabled` with the catalogue): a new draft from a deal, the quote page, its forms, its
     * actions and its PDF (the customer's page is a public route: {@see PublicRouteLoader}).
     *
     * @param array<string, string> $id
     */
    private function quotes(RouteCollection $routes, string $base, array $id): void
    {
        $c = QuoteController::class . '::';
        $this->add($routes, 'quote_new', $base . '/deals/{id}/quotes/new', $c . 'create', ['GET', 'POST'], $id);
        $this->add($routes, 'quote_show', $base . '/quotes/{id}', $c . 'show', ['GET'], $id);
        $this->add($routes, 'quote_edit', $base . '/quotes/{id}/edit', $c . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'quote_send', $base . '/quotes/{id}/send', $c . 'send', ['GET', 'POST'], $id);
        $this->add($routes, 'quote_refresh', $base . '/quotes/{id}/refresh', $c . 'refresh', ['POST'], $id);
        $this->add($routes, 'quote_delete', $base . '/quotes/{id}/delete', $c . 'delete', ['POST'], $id);
        $this->add($routes, 'quote_revise', $base . '/quotes/{id}/revise', $c . 'revise', ['POST'], $id);
        $this->add($routes, 'quote_pdf', $base . '/quotes/{id}/pdf', $c . 'pdf', ['GET'], $id);
    }

    /**
     * The catalogue (0.14.0, `catalog.enabled` with `pipeline.enabled`): the products list and forms, a deal's line item
     * forms and removal, the funnel option "deal amount from line items".
     *
     * @param array<string, string> $id
     */
    private function catalog(RouteCollection $routes, string $base, array $id): void
    {
        $c = CatalogController::class . '::';
        $this->add($routes, 'products', $base . '/products', $c . 'list', ['GET']);
        $this->add($routes, 'product_new', $base . '/products/new', $c . 'create', ['GET', 'POST']);
        $this->add($routes, 'product_search', $base . '/products/search', $c . 'searchProducts', ['GET']);
        $this->add($routes, 'product_edit', $base . '/products/{id}', $c . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'line_item_new', $base . '/deals/{id}/line-items/new', $c . 'addLine', ['GET', 'POST'], $id);
        $this->add($routes, 'line_item_edit', $base . '/line-items/{id}', $c . 'editLine', ['GET', 'POST'], $id);
        $this->add($routes, 'line_item_remove', $base . '/line-items/{id}/remove', $c . 'removeLine', ['POST'], $id);
        $this->add($routes, 'funnel_amount', $base . '/admin/funnels/{id}/amount/{state}', $c . 'amountSource', ['POST'], $id + ['state' => 'on|off']);
    }

    /**
     * The logged activities (0.11.0, `activities.enabled`): the log and edit pages, delete, the `.ics` download, the
     * pin of a note and MilkdownEditor's mention endpoints.
     *
     * @param array<string, string> $id
     * @param array<string, string> $seg
     */
    private function activities(RouteCollection $routes, string $base, array $id, array $seg): void
    {
        $c = ActivityController::class . '::';
        $this->add($routes, 'activity_log', $base . '/{type}/{id}/activities/{kind}', $c . 'log', ['GET', 'POST'], $seg + $id + ['kind' => 'call|meeting|email']);
        $this->add($routes, 'activity_edit', $base . '/activities/{id}/edit', $c . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'activity_delete', $base . '/activities/{id}/delete', $c . 'delete', ['POST'], $id);
        $this->add($routes, 'activity_ics', $base . '/activities/{id}/meeting.ics', $c . 'ics', ['GET'], $id);
        $this->add($routes, 'note_pin', $base . '/notes/{id}/pin/{state}', $c . 'pin', ['POST'], $id + ['state' => 'on|off']);
        $this->add($routes, 'mentions', $base . '/{type}/{id}/mentions', $c . 'mentions', ['GET'], $seg + $id);
        $this->add($routes, 'mention_names', $base . '/{type}/{id}/mentions/names', $c . 'mentionNames', ['GET'], $seg + $id);
    }

    /**
     * The e-mail templates (0.13.0, `templates.enabled`): the list, the create / edit pages, delete and *Write e-mail*
     * of a contact.
     *
     * @param array<string, string> $id
     */
    private function templates(RouteCollection $routes, string $base, array $id): void
    {
        $c = TemplateController::class . '::';
        $this->add($routes, 'templates', $base . '/templates', $c . 'list', ['GET']);
        $this->add($routes, 'template_new', $base . '/templates/new/{kind}', $c . 'create', ['GET', 'POST'], ['kind' => 'template|snippet']);
        $this->add($routes, 'template_edit', $base . '/templates/{id}', $c . 'edit', ['GET', 'POST'], $id);
        $this->add($routes, 'template_delete', $base . '/templates/{id}/delete', $c . 'delete', ['POST'], $id);
        // 0.14.0 (Beacon request 2026-11-28): `type` is a route parameter (only `contacts`, its default), so a breadcrumb can
        // name the contact's page as parent; the generated URL does not change.
        $this->add($routes, 'mail_write', $base . '/{type}/{id}/write-email', $c . 'write', ['GET', 'POST'], ['type' => SubjectType::Contact->segment()] + $id, defaults: ['type' => SubjectType::Contact->segment()]);
    }

    /**
     * Adds one route, marked as the CRM's.
     *
     * @param list<string> $methods
     * @param array<string, string> $requirements
     * @param array<string, string> $defaults extra route defaults (0.14.0)
     */
    private function add(RouteCollection $routes, string $name, string $path, string $controller, array $methods, array $requirements = [], bool $hidden = false, array $defaults = []): void
    {
        $defaults = ['_controller' => $controller, self::ROUTE_ATTRIBUTE => true] + $defaults;
        if ($hidden) {
            $defaults[self::HIDDEN_ATTRIBUTE] = true;
        }
        $routes->add('nowo_crm_kit_' . $name, new Route($path, $defaults, $requirements, [], '', [], $methods));
    }

    /**
     * Whether the loader handles the resource.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
