<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Port;

/**
 * Where the CRM stores a host person's id (0.2.1, contract section 16.5), across every tenant: one scan per kind of
 * reference, keyset-paged by the row key. Rows are re-checked exactly (`===`) after reading.
 *
 * @internal
 */
interface CrmActorDataStoreInterface
{
    /** Every kind of reference: `<table>.<role>`. */
    public const KINDS = [
        'company.owner', 'company.created_by', 'company.updated_by',
        'contact.owner', 'contact.created_by', 'contact.updated_by',
        'note.author', 'activity.actor', 'activity.owner', 'consent.recorded_by', 'host_link.created_by',
        'role.created_by', 'import.created_by', 'import.confirmed_by', 'merge.actor', 'merge.owner', 'settings.updated_by',
    ];

    /**
     * The kinds of the deals (0.15.0, only while `pipeline.enabled` maps their tables): a deal's owner, creator and
     * last editor, the person who moved it between stages, who created a next action.
     */
    public const PIPELINE_KINDS = ['deal.owner', 'deal.created_by', 'deal.updated_by', 'stage_change.actor', 'next_action.created_by'];

    /**
     * The kinds of the forecast and the goals (0.17.0, only while `forecast.enabled` maps their tables, §15): who
     * overrode a deal's category (its reasons blanked on anonymisation unless `gdpr.keep_member_reasons`), who changed
     * it in the history (same), who closed / reopened a period, who saved the settings or a stage mapping, a person's
     * goals and rep snapshot lines (deleted on anonymisation, Q-G-17), who created / changed a goal.
     */
    public const FORECAST_KINDS = [
        'forecast_override.overridden_by', 'forecast_change.actor', 'forecast_period.closed_by', 'forecast_period.reopened_by',
        'forecast_settings.updated_by', 'stage_forecast.updated_by', 'goal.assignee', 'goal.created_by', 'goal.updated_by', 'forecast_snapshot.rep',
    ];

    /** The kinds of the HubSpot connection (0.15.0, only while `import.hubspot.enabled` maps its table). */
    public const HUBSPOT_KINDS = ['hubspot_connection.created_by', 'hubspot_connection.updated_by'];

    /** The kinds of the logged activities (0.11.0, only while `activities.enabled` maps their tables). */
    public const ACTIVITY_KINDS = ['engagement.author', 'engagement_attendee.actor'];

    /**
     * The person's @mention handles in note text (0.11.0, with `activities.mentions.enabled`, audit ZCR-L4): the
     * handle is derived per tenant; a replacement rewrites `@<handle>` to `@<replacement>`.
     */
    public const MENTION_KIND = 'note.mention';

    /**
     * Up to `$limit` rows of `$kind` after the key `$after` that reference `$actorId` exactly, in key order; with
     * `$replacement`, those references are replaced in the same call (run it inside a write unit: the rows are locked
     * first, a versioned row's version moves). `next` is the key to continue from, null when the scan is complete.
     *
     * @return array{rows: list<array{tenant: string, key: string}>, next: string|null}
     */
    public function scan(string $kind, string $actorId, ?string $after, int $limit, ?string $replacement = null): array;

    /**
     * 0.17.0: what the person's rows of a forecast kind hold, for the export (goals: metric, period, target, attained;
     * overrides and history: deal, categories, reason, time; snapshot lines: period, currency, counts), by row key.
     * Other kinds: []. Only rows of `$tenant` (audit ZFE-I1: the keys are kit ids or the tenant id, the tenant predicate
     * is defence in depth).
     *
     * @param list<string> $keys
     *
     * @return array<string, array<string, int|string|null>>
     */
    public function details(string $tenant, string $kind, array $keys): array;
}
