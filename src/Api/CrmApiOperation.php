<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api;

use function in_array;

/**
 * The operation catalogue of the API (0.3.0, design §6.1), 1:1 with the MCP tools: each case carries its tool name,
 * capability, kind, idempotency, base-version rule, the grant ticks it may need, the refusal codes it can answer and
 * the release that brought it. `tests/Contract/crm-api-v1.json` is generated from it.
 */
enum CrmApiOperation: string
{
    case Search            = 'search';
    case CompanyGet        = 'company.get';
    case ContactGet        = 'contact.get';
    case Timeline          = 'timeline';
    case NotesList         = 'notes.list';
    case ConsentsGet       = 'consents.get';
    case DealSearch        = 'deal.search';
    case DealGet           = 'deal.get';
    case FunnelStats       = 'funnel.stats';
    case CompanyCreate     = 'company.create';
    case ContactCreate     = 'contact.create';
    case CompanyUpdate     = 'company.update';
    case ContactUpdate     = 'contact.update';
    case AffiliationSet    = 'affiliation.set';
    case AffiliationRemove = 'affiliation.remove';
    case NoteAdd           = 'note.add';
    case TagAdd            = 'tag.add';
    case TagRemove         = 'tag.remove';
    case NextActionSet     = 'next_action.set';
    case DealCreate        = 'deal.create';
    case DealUpdate        = 'deal.update';
    case DealMoveStage     = 'deal.move_stage';
    case RecordTrash       = 'record.trash';
    case DealTrash         = 'deal.trash';
    case TagsList          = 'tags.list';
    case FunnelsList       = 'funnels.list';
    case LinksList         = 'links.list';
    case AffiliationsList  = 'affiliations.list';
    case Identity          = 'identity';
    case ProductSearch     = 'product.search';
    case ProductGet        = 'product.get';
    case ProductCreate     = 'product.create';
    case ProductUpdate     = 'product.update';
    case LineItemsList     = 'line_items.list';
    case LineItemAdd       = 'line_item.add';
    case LineItemUpdate    = 'line_item.update';
    case LineItemRemove    = 'line_item.remove';
    case QuotesList        = 'quotes.list';
    case QuoteGet          = 'quote.get';
    case QuoteCreate       = 'quote.create';
    case QuoteUpdate       = 'quote.update';
    case QuoteRevise       = 'quote.revise';
    case QuoteSend         = 'quote.send';
    case QuoteDelete       = 'quote.delete';
    // 0.17.0: the forecast, goals and teams (`forecast.enabled`; contract docs/design/PHASE_G_FORECAST_GOALS.md §13.2).
    case ForecastGet          = 'forecast.get';
    case ForecastDeals        = 'forecast.deals';
    case DealForecastGet      = 'deal.forecast.get';
    case DealForecastHistory  = 'deal.forecast.history';
    case DealForecastSet      = 'deal.forecast.set';
    case GoalsList            = 'goals.list';
    case GoalGet              = 'goal.get';
    case GoalCreate           = 'goal.create';
    case GoalUpdate           = 'goal.update';
    case GoalDelete           = 'goal.delete';
    case TeamsList            = 'teams.list';
    case ForecastPeriodClose  = 'forecast.period.close';
    case ForecastPeriodReopen = 'forecast.period.reopen';
    // 0.21.0: log a call, a meeting or an e-mail (`activities.enabled`; Beacon MCP ↔ web gap, 2026-12-27).
    case ActivityLog = 'activity.log';
    // 0.22.0: the tenants where the CRM is on for the principal (MCP discovery; Beacon, 2026-12-27).
    case TenantsList = 'tenants.list';

    public const KIND_READ = 'read';

    public const KIND_ADDITIVE = 'additive';

    public const KIND_DESTRUCTIVE = 'destructive';

    public const VERSION_REQUIRED = 'required';

    public const VERSION_OPTIONAL = 'optional';

    public const VERSION_NONE = 'none';

    /**
     * The MCP tool name, or null for an operation only the JSON API exposes.
     */
    public function toolName(): ?string
    {
        return match ($this) {
            self::Search              => 'crm_search',
            self::CompanyGet          => 'crm_company_get',
            self::ContactGet          => 'crm_contact_get',
            self::Timeline            => 'crm_timeline',
            self::NotesList           => 'crm_notes_list',
            self::ConsentsGet         => 'crm_consents_get',
            self::DealSearch          => 'crm_deal_search',
            self::DealGet             => 'crm_deal_get',
            self::FunnelStats         => 'crm_funnel_stats',
            self::CompanyCreate       => 'crm_company_create',
            self::ContactCreate       => 'crm_contact_create',
            self::CompanyUpdate       => 'crm_company_update',
            self::ContactUpdate       => 'crm_contact_update',
            self::AffiliationSet      => 'crm_affiliation_set',
            self::AffiliationRemove   => 'crm_affiliation_remove',
            self::NoteAdd             => 'crm_note_add',
            self::TagAdd              => 'crm_tag_add',
            self::TagRemove           => 'crm_tag_remove',
            self::NextActionSet       => 'crm_next_action_set',
            self::DealCreate          => 'crm_deal_create',
            self::DealUpdate          => 'crm_deal_update',
            self::DealMoveStage       => 'crm_deal_move_stage',
            self::RecordTrash         => 'crm_record_trash',
            self::DealTrash           => 'crm_deal_trash',
            self::TagsList            => 'crm_tag_list',
            self::FunnelsList         => 'crm_funnel_list',
            self::ProductSearch       => 'crm_product_search',
            self::ProductGet          => 'crm_product_get',
            self::ProductCreate       => 'crm_product_create',
            self::ProductUpdate       => 'crm_product_update',
            self::LineItemsList       => 'crm_line_item_list',
            self::LineItemAdd         => 'crm_line_item_add',
            self::LineItemUpdate      => 'crm_line_item_update',
            self::LineItemRemove      => 'crm_line_item_remove',
            self::QuotesList          => 'crm_quote_list',
            self::QuoteGet            => 'crm_quote_get',
            self::QuoteCreate         => 'crm_quote_create',
            self::QuoteUpdate         => 'crm_quote_update',
            self::QuoteRevise         => 'crm_quote_revise',
            self::QuoteSend           => 'crm_quote_send',
            self::QuoteDelete         => 'crm_quote_delete',
            self::ForecastGet         => 'crm_forecast',
            self::ForecastDeals       => 'crm_forecast_deals',
            self::DealForecastGet     => 'crm_deal_forecast',
            self::DealForecastHistory => 'crm_deal_forecast_history',
            self::DealForecastSet     => 'crm_deal_forecast_set',
            self::GoalsList           => 'crm_goals',
            self::GoalGet             => 'crm_goal',
            self::GoalCreate          => 'crm_goal_create',
            self::GoalUpdate          => 'crm_goal_update',
            self::GoalDelete          => 'crm_goal_delete',
            self::TeamsList           => 'crm_teams',
            self::ActivityLog         => 'crm_activity_log',
            self::TenantsList         => 'crm_tenant_list',
            // 0.17.0: never offered to agents.
            self::LinksList, self::AffiliationsList, self::Identity, self::ForecastPeriodClose, self::ForecastPeriodReopen => null,
        };
    }

    /**
     * What the operation asks of the grant (the amounts and consents parts of a read are listed by
     * {@see self::ticks()}).
     */
    public function capability(): CrmApiCapability
    {
        return match ($this) {
            self::ConsentsGet                                                               => CrmApiCapability::ReadConsents,
            self::CompanyCreate, self::ContactCreate, self::DealCreate, self::ProductCreate => CrmApiCapability::Create,
            self::CompanyUpdate, self::ContactUpdate, self::AffiliationSet, self::AffiliationRemove, self::NoteAdd,
            self::TagAdd, self::TagRemove, self::NextActionSet, self::DealUpdate, self::DealMoveStage, self::ProductUpdate, self::LineItemAdd, self::LineItemUpdate,
            self::LineItemRemove, self::QuoteCreate, self::QuoteUpdate, self::QuoteRevise, self::QuoteSend, self::DealForecastSet, self::ActivityLog => CrmApiCapability::Edit,
            self::GoalCreate, self::GoalUpdate, self::GoalDelete, self::ForecastPeriodClose, self::ForecastPeriodReopen                              => CrmApiCapability::ManageGoals,
            self::RecordTrash, self::DealTrash, self::QuoteDelete                                                                                    => CrmApiCapability::Trash,
            default                                                                                                                                  => CrmApiCapability::Read,
        };
    }

    /**
     * The grant ticks the operation may use: `amounts` (values shown or written only with it), `consents`,
     * `destructive`.
     *
     * @return list<string>
     */
    public function ticks(): array
    {
        return match ($this) {
            self::CompanyGet, self::ContactGet, self::DealSearch, self::DealGet, self::FunnelStats, self::DealCreate, self::DealUpdate,
            self::ProductSearch, self::ProductGet, self::ProductCreate, self::ProductUpdate, self::LineItemsList, self::LineItemAdd, self::LineItemUpdate, self::LineItemRemove,
            self::QuotesList, self::QuoteGet, self::QuoteCreate, self::QuoteUpdate, self::QuoteRevise, self::QuoteSend,
            self::ForecastGet, self::ForecastDeals, self::GoalsList, self::GoalGet, self::GoalCreate, self::GoalUpdate => ['amounts'],
            self::QuoteDelete                                                                                          => ['amounts', 'destructive'],
            self::ConsentsGet                                                                                          => ['consents'],
            self::RecordTrash, self::DealTrash, self::GoalDelete                                                       => ['destructive'],
            default                                                                                                    => [],
        };
    }

    /**
     * `read`, `additive` or `destructive`.
     */
    public function kind(): string
    {
        return match (true) {
            $this->capability() === CrmApiCapability::Trash, $this === self::GoalDelete => self::KIND_DESTRUCTIVE,
            $this->isWrite()                                                            => self::KIND_ADDITIVE,
            default                                                                     => self::KIND_READ,
        };
    }

    /**
     * Whether the operation writes (and needs an idempotency key).
     */
    public function isWrite(): bool
    {
        return in_array($this->capability(), [CrmApiCapability::Create, CrmApiCapability::Edit, CrmApiCapability::Trash, CrmApiCapability::ManageGoals], true);
    }

    /**
     * Whether repeating the same call has the same effect (every write is, by its key; reads are).
     */
    public function idempotent(): bool
    {
        return true;
    }

    /**
     * `required`, `optional` or `none`: the base version (HTTP `If-Match`, MCP `base_version`).
     */
    public function needsBaseVersion(): string
    {
        return match ($this) {
            self::CompanyUpdate, self::ContactUpdate, self::DealUpdate, self::ProductUpdate, self::LineItemUpdate, self::QuoteUpdate,
            self::DealForecastSet, self::GoalUpdate, self::GoalDelete, self::ForecastPeriodReopen            => self::VERSION_REQUIRED,
            self::RecordTrash, self::DealTrash, self::DealMoveStage, self::LineItemRemove, self::QuoteDelete => self::VERSION_OPTIONAL,
            default                                                                                          => self::VERSION_NONE,
        };
    }

    /**
     * Whether the operation belongs to the funnels (unavailable while `pipeline.enabled` is false).
     */
    public function pipeline(): bool
    {
        return in_array($this, [self::DealSearch, self::DealGet, self::FunnelStats, self::DealCreate, self::DealUpdate, self::DealMoveStage, self::DealTrash, self::FunnelsList], true) || $this->catalog() || $this->quotes() || $this->forecast();
    }

    /**
     * Whether the operation belongs to the catalogue (0.14.0; unavailable while `catalog.enabled` is false, which needs
     * `pipeline.enabled`).
     */
    public function catalog(): bool
    {
        return in_array($this, [self::ProductSearch, self::ProductGet, self::ProductCreate, self::ProductUpdate, self::LineItemsList, self::LineItemAdd, self::LineItemUpdate, self::LineItemRemove], true);
    }

    /**
     * Whether the operation belongs to the quotes (0.16.0; unavailable while `quotes.enabled` is false, which needs
     * `catalog.enabled`).
     */
    public function quotes(): bool
    {
        return in_array($this, [self::QuotesList, self::QuoteGet, self::QuoteCreate, self::QuoteUpdate, self::QuoteRevise, self::QuoteSend, self::QuoteDelete], true);
    }

    /**
     * Whether the operation belongs to the forecast, goals and teams (0.17.0; unavailable while `forecast.enabled` is
     * false, which needs `pipeline.enabled`).
     */
    public function forecast(): bool
    {
        return in_array($this, [
            self::ForecastGet, self::ForecastDeals, self::DealForecastGet, self::DealForecastHistory, self::DealForecastSet, self::GoalsList, self::GoalGet,
            self::GoalCreate, self::GoalUpdate, self::GoalDelete, self::TeamsList, self::ForecastPeriodClose, self::ForecastPeriodReopen,
        ], true);
    }

    /**
     * Whether the operation belongs to the logged activities (0.21.0; unavailable while `activities.enabled` is false).
     */
    public function activities(): bool
    {
        return $this === self::ActivityLog;
    }

    /**
     * Whether a grant covers the operation only when the host lists it explicitly ({@see CrmApiGrant::$operations};
     * 0.17.0: the period close and reopen, never in the default token capabilities).
     */
    public function explicitOnly(): bool
    {
        return $this === self::ForecastPeriodClose || $this === self::ForecastPeriodReopen;
    }

    /**
     * Whether the operation reads a keyset-paged list.
     */
    public function paged(): bool
    {
        return in_array($this, [self::Search, self::Timeline, self::NotesList, self::DealSearch, self::AffiliationsList, self::ProductSearch, self::ForecastDeals, self::DealForecastHistory, self::GoalsList, self::TenantsList], true);
    }

    /**
     * The release that brought the operation.
     */
    public function since(): string
    {
        return match (true) {
            $this === self::TenantsList => '0.22.0',
            $this->activities()         => '0.21.0',
            $this->forecast()           => '0.17.0',
            $this->quotes()             => '0.16.0',
            $this->catalog()            => '0.14.0',
            default                     => '0.3.0',
        };
    }

    /**
     * The refusal codes the operation can answer.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        if ($this === self::TenantsList) {
            // 0.22.0: a tenant that fails a check is left out of the list, never refused (ACCESS_001: the JSON API found
            // no principal).
            return [CrmApiCode::NOT_FOUND, CrmApiCode::INPUT_MALFORMED, CrmApiCode::SERVER, CrmApiCode::INPUT_CURSOR];
        }
        $codes = [CrmApiCode::NOT_FOUND, CrmApiCode::TOKEN, CrmApiCode::DENIED, CrmApiCode::INPUT_MALFORMED, CrmApiCode::SERVER];
        if ($this->paged()) {
            $codes[] = CrmApiCode::INPUT_CURSOR;
        }
        if ($this->isWrite()) {
            $codes = [...$codes, CrmApiCode::INPUT_MISSING, CrmApiCode::INPUT_REFUSED, CrmApiCode::IDEMP_MISMATCH, CrmApiCode::IDEMP_INVALID, CrmApiCode::IDEMP_STORE, CrmApiCode::IDEMP_MISSING, CrmApiCode::WRITE_CONFLICT, CrmApiCode::CONFLICT_UNCOMMITTED, CrmApiCode::CONFLICT_COMMITTED];
        }
        if ($this->needsBaseVersion() !== self::VERSION_NONE) {
            $codes[] = CrmApiCode::STALE;
        }
        if ($this->needsBaseVersion() === self::VERSION_REQUIRED) {
            $codes[] = CrmApiCode::VERSION_MISSING;
        }

        return [...$codes, ...match ($this) {
            self::CompanyCreate                                     => [CrmApiCode::LIMIT, CrmApiCode::TRASHED, CrmApiCode::MERGED],
            self::ContactCreate                                     => [CrmApiCode::LIMIT, CrmApiCode::TRASHED, CrmApiCode::HIDDEN_DUPLICATE, CrmApiCode::MERGED],
            self::DealCreate                                        => [CrmApiCode::LIMIT, CrmApiCode::STAGE],
            self::DealMoveStage                                     => [CrmApiCode::LOST_REASON, CrmApiCode::STAGE],
            self::DealUpdate                                        => [CrmApiCode::STAGE],
            self::NextActionSet                                     => [CrmApiCode::MERGED, CrmApiCode::TASK_UNAVAILABLE, CrmApiCode::TASK_REFUSED],
            self::QuoteUpdate, self::QuoteRevise, self::QuoteDelete => [CrmApiCode::QUOTE_LOCKED],
            self::QuoteSend                                         => [CrmApiCode::QUOTE_LOCKED, CrmApiCode::QUOTE_SEND_UNAVAILABLE, CrmApiCode::QUOTE_NUMBER_TAKEN],
            self::DealForecastSet                                   => [CrmApiCode::FORECAST_NOT_OPEN, CrmApiCode::PERIOD_CLOSED],
            self::GoalCreate                                        => [CrmApiCode::LIMIT, CrmApiCode::PERIOD_CLOSED],
            self::GoalUpdate, self::GoalDelete                      => [CrmApiCode::PERIOD_CLOSED],
            self::CompanyGet, self::ContactGet, self::Timeline, self::NotesList, self::ConsentsGet, self::LinksList, self::AffiliationsList,
            self::CompanyUpdate, self::ContactUpdate, self::AffiliationSet, self::AffiliationRemove, self::NoteAdd, self::TagAdd, self::TagRemove, self::RecordTrash, self::ActivityLog => [CrmApiCode::MERGED],
            default                                                                                                                                                                     => [],
        }];
    }
}
