# Usage

## Table of contents

- [What phase A does](#what-phase-a-does)
- [Set it up](#set-it-up)
- [Ports to implement](#ports-to-implement)
  - [Tenant resolver](#tenant-resolver)
  - [Access checker](#access-checker)
  - [Feature gate](#feature-gate)
  - [Plan limits](#plan-limits)
  - [Actor directory](#actor-directory)
  - [Actor resolver (0.2.1)](#actor-resolver-021)
  - [Audit sink](#audit-sink)
  - [Panel providers](#panel-providers)
  - [Host object resolvers](#host-object-resolvers)
  - [Link picker (0.7.0, optional)](#link-picker-070-optional)
- [Services a host calls](#services-a-host-calls)
  - [Searching notes (0.5.0)](#searching-notes-050)
  - [Creating and editing a record](#creating-and-editing-a-record)
  - [Linking from a host page](#linking-from-a-host-page)
- [Events](#events)
- [A person's references (export and anonymisation)](#a-persons-references-export-and-anonymisation)
- [Batch lookups for host jobs](#batch-lookups-for-host-jobs)
  - [Deals of a roll-up (0.14.0)](#deals-of-a-roll-up-0140)
- [Errors](#errors)
- [Roles and affiliation purposes](#roles-and-affiliation-purposes)
- [Pages and routes](#pages-and-routes)
  - [Page layout options (0.6.0, 0.6.1, 0.7.0, 0.8.0)](#page-layout-options-060-061-070-080)
- [Imports](#imports)
  - [Browser console](#browser-console)
- [HubSpot import (0.10.0)](#hubspot-import-0100)
  - [Credential and scopes](#credential-and-scopes)
  - [How the credential is checked](#how-the-credential-is-checked)
  - [Steps and rules](#steps-and-rules)
  - [Activities: notes, calls, meetings, tasks (0.12.0)](#activities-notes-calls-meetings-tasks-0120)
  - [Background runs (Messenger)](#background-runs-messenger)
- [The API (0.3.0)](#the-api-030)
- [Activities (0.11.0)](#activities-0110)
  - [Logging and the feed](#logging-and-the-feed)
  - [Activities written by jobs (0.15.0)](#activities-written-by-jobs-0150)
  - [Private activities (0.15.0)](#private-activities-0150)
  - [Pinned notes and @mentions](#pinned-notes-and-mentions)
  - [Host activity source](#host-activity-source)
- [E-mail templates and Write e-mail (0.13.0)](#e-mail-templates-and-write-e-mail-0130)
  - [Templates and their consent purpose](#templates-and-their-consent-purpose)
  - [Placeholders](#placeholders)
  - [Write e-mail](#write-e-mail)
  - [Meetings: TaskBoard's calendar and .ics](#meetings-taskboards-calendar-and-ics)
- [Quotes (0.16.0)](#quotes-0160)
  - [Make, edit, send](#make-edit-send)
  - [In code](#in-code)
  - [Series, number formats and evidence retention per organisation](#series-number-formats-and-evidence-retention-per-organisation)
  - [Totals by series](#totals-by-series)
  - [Public routes](#public-routes)
  - [Behind a proxy, links and old browsers](#behind-a-proxy-links-and-old-browsers)
  - [A brand per organisation](#a-brand-per-organisation)
- [Forecast and goals (0.17.0)](#forecast-and-goals-0170)
  - [Forecast categories and overrides](#forecast-categories-and-overrides)
  - [The forecast page and period close](#the-forecast-page-and-period-close)
  - [Goals](#goals)
  - [In code](#in-code-1)
  - [Permissions](#permissions)
  - [Teams: the directory and its rules](#teams-the-directory-and-its-rules)
  - [Team removal and tenant deletion (system APIs)](#team-removal-and-tenant-deletion-system-apis)
  - [Reports (ReportKit)](#reports-reportkit)
  - [HubSpot teams](#hubspot-teams)
  - [Through the API and MCP](#through-the-api-and-mcp)
- [Knowledge-base suggestions (port, 0.16.0)](#knowledge-base-suggestions-port-0160)
- [Product catalogue and line items (0.14.0)](#product-catalogue-and-line-items-0140)
  - [Products](#products)
  - [Line items](#line-items)
  - [Pages](#pages)
  - [Through the API and MCP](#through-the-api-and-mcp-1)
  - [HubSpot products and line items](#hubspot-products-and-line-items)
- [SearchKit](#searchkit)
- [UiKit context menus and focus mode](#uikit-context-menus-and-focus-mode)

## What phase A does

Phase A (0.1.0) gives a tenant **companies** and **contacts** with owners, tags, custom fields, notes, an activity
timeline, affiliations (contact ↔ company with a role, one primary company), host links and host panels on a 360°
page, CSV / vCard import, duplicate hints and merging, CSV / vCard export, GDPR consent / export / erasure /
retention, trash with restore, plan-limit counters and a SearchKit provider. 0.2.0 adds **party roles** (customer,
supplier, partner, … several per record, also on a contact without a company), the company's **primary contact** and
**affiliation purposes** (billing, orders, technical, general). The host owns tenants, people, who may do
what, the plan, the brand and its own modules; the bundle asks the host through ports on every call.

## Set it up

1. Install the bundle and its entity manager ([INSTALLATION.md](INSTALLATION.md)), register
   `NowoTransactionDoctrineBundle`, generate the migration with `doctrine:migrations:diff --em=nowo_crm_kit`.
2. Implement the ports your host needs (below) and point the configuration at their service ids
   ([CONFIGURATION.md](CONFIGURATION.md#ports)). The defaults are a single tenant `default`, a role map that denies
   everything until roles are mapped, the CRM on for every tenant, no plan limit, a directory that only knows the
   signed-in user and a PSR log audit line.
3. Opt in to the pages (`ui.enabled: true`) and import the routes:

   ```yaml
   # config/routes/nowo_crm_kit.yaml
   nowo_crm_kit:
       resource: .
       type: nowo_crm_kit_ui
       prefix: /admin
   ```

4. Schedule `nowo:crm-kit:purge` (daily) and `nowo:crm-kit:import:resume` (every few minutes).

## Ports to implement

All ports live in `Nowo\CrmKitBundle\Domain\Port` and take and return the bundle's value objects
(`Domain\Value\*`). They are asked **per call** and must not cache tenant, actor or permission data in service
properties (FrankenPHP worker mode). Host references (`TenantRef`, `ActorRef`, host ids) are opaque strings of 1–128
bytes, compared byte for byte: never trimmed or case folded.

### Tenant resolver

```php
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

final readonly class OrganizationTenantResolver implements CrmTenantResolverInterface
{
    public function __construct(private CurrentOrganization $organizations) {}

    public function current(): ?TenantRef
    {
        $id = $this->organizations->currentId();   // null outside an organisation

        return $id === null ? null : new TenantRef($id);
    }
}
```

`null` means no tenant: every page and service call answers 404. Configure: `nowo_crm_kit.tenant_resolver:
App\Crm\OrganizationTenantResolver`.

### Access checker

0.2.0 follows the house shape of the Nowo admin UIs (REQ-UI-002; [CONFIGURATION.md](CONFIGURATION.md#security-req-ui-002)).

**Areas.** The roles of `security.*_roles` decide by default. For other rules, implement
`Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface` (or its tenant-aware variant, which
receives the tenant of the call) and set `security.access_checker` to your service:

```php
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\TenantAwareCrmKitAccessCheckerInterface;

final readonly class OrganizationCrmAreas implements TenantAwareCrmKitAccessCheckerInterface
{
    public function __construct(private Memberships $members) {}

    public function canAccess(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.view'); }
    public function canCreate(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.edit'); }
    public function canEdit(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.edit'); }
    public function canDelete(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.edit'); }
    public function canImport(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.edit'); }
    public function canExport(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.manage'); }
    public function canManageSettings(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.manage'); }
    public function canErase(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.manage'); }
    public function canViewAmounts(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.amounts.view'); }
    public function canSendCampaigns(?object $user, ?string $tenantKey = null): bool { return $this->has($user, $tenantKey, 'crm.campaigns.send'); }

    private function has(?object $user, ?string $tenant, string $permission): bool
    {
        return $user !== null && $tenant !== null && $this->members->has($tenant, $user->getUserIdentifier(), $permission);
    }
}
```

**The actor** is the security user's identifier (1–128 bytes, compared exactly); the actor directory port gives the
names. Deny by default: return `false` for anything you do not grant.

**The deprecated 0.1.0 port.** A `Domain\Port\CrmAccessCheckerInterface` service set in the root key `access_checker`
still replaces all of this in 0.2.0; it is asked `create`, `delete` and `import` as `edit`, `export` and `erase` as
`manage`. Move to the area checker and a record listener; the key is removed in 0.3.0.

<a id="record-access-listeners"></a>
**Records.** After the area check, a decision on one company or contact dispatches
`CrmKitEvents::RECORD_ACCESS_CHECK` (`nowo_crm_kit.record_access_check`). The default is "open" (a shared CRM) or,
with `security.resource_scoping: true`, "owner, ownerless record or `settings_roles` only". A listener grants or
denies; a deny always wins:

```php
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\{CrmKitEvents, RecordAccessCheckEvent};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: CrmKitEvents::RECORD_ACCESS_CHECK)]
final readonly class TeamRecordAccess
{
    public function __construct(private Teams $teams) {}

    public function __invoke(RecordAccessCheckEvent $event): void
    {
        // getAction(): view, edit, create, delete, import, export, manage, erase, ...
        $owner = $event->getOwnerId();
        if ($owner !== null && $this->teams->sameTeam($event->getTenantKey(), $event->getActorId(), $owner)) {
            $event->grant();
        }
        if ($event->getAction() === 'erase' && $this->teams->isLegalHold($event->getTenantKey(), $event->getSubjectId())) {
            $event->deny();
        }
    }
}
```

**Lists under resource scoping.** With `security.resource_scoping: true`, every read that returns several records
(lists and totals, search, duplicates, CSV exports, the related records of a page, `subjectsLinkedTo()`) shows only
ownerless records, the person's own and the owners a `CrmKitEvents::RECORD_VISIBILITY` listener adds, in SQL; the
same set is the default of the record decision above, so a team rule belongs here:

```php
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\{CrmKitEvents, RecordVisibilityEvent};

#[AsEventListener(event: CrmKitEvents::RECORD_VISIBILITY)]
final readonly class TeamVisibility
{
    public function __construct(private Teams $teams) {}

    public function __invoke(RecordVisibilityEvent $event): void
    {
        foreach ($this->teams->teammates($event->getTenantKey(), $event->getActorId()) as $id) {
            $event->addOwner($id);
        }
        // $event->allowAll() opens every record of the tenant (e.g. a supervisor).
    }
}
```

Lists follow only `RECORD_VISIBILITY` (owner-based); `RECORD_ACCESS_CHECK` decides single-record pages and writes. To
hide a record from lists, give it an owner the person does not see. A visibility above 1 000 owners is refused: use
`allowAll()` and record checks instead. The GDPR export of a contact lists every company it is affiliated to (also
companies the person exporting may not see), since it is the person's own data.

**In your own controllers**, `Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitGuard` answers the same
questions: `requireGranted(CrmPermission, ?SubjectRef)` (404 when the CRM is not available, 403 when refused),
`isGranted()` and `grants()` (every permission's decision, for menus).

### Feature gate

```php
final readonly class PlanFeatureGate implements CrmFeatureGateInterface
{
    public function __construct(private Plans $plans) {}

    public function isEnabled(TenantRef $tenant): bool
    {
        return $this->plans->includes($tenant->value, 'crm');
    }
}
```

Off: every route and service answers 404 and nothing is rendered.

### Plan limits

```php
final readonly class PlanCrmLimits implements CrmPlanLimitsInterface
{
    public function __construct(private Plans $plans) {}

    public function limit(TenantRef $tenant, CrmResource $resource): ?int
    {
        return match ($resource) {
            CrmResource::Companies => $this->plans->limit($tenant->value, 'crm_companies'),
            CrmResource::Contacts  => $this->plans->limit($tenant->value, 'crm_contacts'),
        };   // null = unlimited
    }
}
```

The limit counts **active** records. The bundle enforces it with an atomic counter per tenant and resource, so two
creates at the limit can never both pass ([CONCURRENCY.md](CONCURRENCY.md#plan-limit-counters)).

### Actor directory

```php
final readonly class MemberDirectory implements CrmActorDirectoryInterface
{
    public function __construct(private Memberships $members) {}

    public function actor(TenantRef $tenant, ActorRef $actor): ?ActorProfile
    {
        $member = $this->members->find($tenant->value, $actor->value);

        // Must return exactly the requested ref: the bundle checks it with ===.
        return $member === null ? null : new ActorProfile($actor, $member->displayName(), $member->email());
    }

    public function owners(TenantRef $tenant): array
    {
        return array_map(
            static fn (Member $m): ActorProfile => new ActorProfile(new ActorRef($m->id()), $m->displayName()),
            $this->members->withPermission($tenant->value, 'crm.edit'),
        );
    }
}
```

`owners()` fills the owner pickers, and every owner a write stores is checked against it (an unknown owner is the form
error `error.owner_unknown`). `actor()` names note authors, owners and timeline actors.

### Actor resolver (0.2.1)

The actor id the CRM stores (owner, note author, created_by / updated_by, timeline, consent, import, merge and audit
actor) comes from `CrmActorResolverInterface::idOf()`. The default keeps `getUserIdentifier()`. When that identifier
can change (an e-mail), register a resolver that returns a stable id, and name people for the pages in one call:

```php
use Nowo\CrmKitBundle\Domain\Value\{ActorProfile, ActorRef};
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmActorResolverInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class UuidActorResolver implements CrmActorResolverInterface
{
    public function __construct(private Users $users) {}

    public function idOf(UserInterface $user): string
    {
        return $user instanceof AppUser ? $user->uuid() : $user->getUserIdentifier();
    }

    public function resolve(array $ids): array   // one query per page
    {
        $profiles = [];
        foreach ($this->users->byUuids($ids) as $u) {
            $profiles[$u->uuid()] = new ActorProfile(new ActorRef($u->uuid()), $u->displayName(), $u->email());
        }

        return $profiles;
    }
}
```

```yaml
nowo_crm_kit:
    security:
        actor_resolver: App\Crm\UuidActorResolver
```

Each profile's ref must be exactly its key; ids the resolver leaves out are named by the actor directory. Switching an
existing installation to new ids needs a data migration: see [UPGRADING.md](UPGRADING.md#to-021).

- The resolver feeds the default access checker (`SecurityCrmAccessChecker`) and the default directory. A host
  `access_checker` of its own (or a 0.1.0 checker under `LegacyCrmAccessChecker`) must return `idOf($user)` from
  `currentActor()` itself.
- `nowo_crm_kit.record_visibility` and `record_access_check` listeners compare owners with these ids: add the new ids.
- `anonymised` (`ActorRef::ANONYMISED`, what anonymisation writes) is reserved: never return it from a checker,
  resolver, directory or listener. The bundle refuses it anyway (no actor, no owner, no visible owner), and a
  signed-in person is never the demo's shared actor `anonymous`.

### Audit sink

```php
final readonly class CrmAudit implements CrmAuditSinkInterface
{
    public function __construct(private UserActionRecorder $recorder) {}

    public function record(AuditEntry $entry): void
    {
        $this->recorder->record($entry->tenant->value, $entry->actor?->value, $entry->action, [
            'subject_type' => $entry->subjectType,
            'subject_id'   => $entry->subjectId,
        ] + $entry->details);
    }
}
```

Called after the commit. `action` is a `crm.*` key; `details` carry ids, counts and codes only, never names, e-mails
or note text. Keys written in 0.1.0: `crm.company.{created,updated,trashed,restored,purged}`, the same for
`crm.contact.*`, `crm.contact.exported`, `crm.contact.erased`, `crm.records.merged`, `crm.consent.recorded`,
`crm.note.deleted`, `crm.tag.{created,changed,deleted}`, `crm.field.{defined,changed,archived,restored}`,
`crm.import.{uploaded,completed,cancelled}`, `crm.settings.changed`, `crm.retention.purged` (no actor).

### Panel providers

A panel shows your own read model on a company or contact page. Implement the interface; autoconfiguration adds the
tag `nowo_crm_kit.panel`.

```php
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Port\CrmPanelProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\{Panel, PanelContext, PanelItem};

final readonly class ProjectsPanel implements CrmPanelProviderInterface
{
    public function __construct(private ProjectReader $projects) {}

    public function key(): string
    {
        return 'projects';   // ^[a-z0-9_-]{1,40}$, otherwise the panel is dropped
    }

    public function supports(SubjectType $type): bool
    {
        return $type === SubjectType::Company;
    }

    public function panel(PanelContext $context): ?Panel
    {
        $ids = [];
        foreach ($context->links as $link) {           // the host objects linked to the record
            if ($link->type === 'project') {
                $ids[] = $link->id;
            }
        }
        // Check your own permissions for $context->actor in $context->tenant.
        $rows = $this->projects->visible($context->tenant->value, $context->actor?->value, $ids);

        return new Panel(
            'crm.panel.projects',                       // translation key ...
            array_map(static fn ($p): PanelItem => new PanelItem($p->name, '/projects/' . $p->id, $p->client, $p->status, 'info'), $rows),
            domain: 'messages',                         // ... of this domain (null: the title is plain text)
            total: count($rows),
            moreUrl: '/projects?company=' . $context->subject->id,
            position: Panel::SIDE,                      // or Panel::MAIN
        );
    }
}
```

Return `null` to show nothing. Item URLs are rendered only when they are local paths or http(s) URLs; `moreUrl` only
when it is a local path. A provider that throws is logged (provider class and exception class only) and skipped; a
transient storage failure is rethrown so the write unit can replay. Every text is rendered escaped.

### Host object resolvers

Host links store `(record, host type, host id, label)`. A resolver per host type turns ids into labels and URLs on
every view and decides what the actor may see. Autoconfiguration adds the tag `nowo_crm_kit.host_object`.

```php
use Nowo\CrmKitBundle\Domain\Port\CrmHostObjectResolverInterface;
use Nowo\CrmKitBundle\Domain\Value\{HostObjectView, TenantRef};

final readonly class ProjectResolver implements CrmHostObjectResolverInterface
{
    public function __construct(private ProjectReader $projects) {}

    public function type(): string
    {
        return 'project';    // ^[a-z][a-z0-9_.-]{0,63}$
    }

    public function resolve(TenantRef $tenant, array $ids): array
    {
        $views = [];
        foreach ($this->projects->visibleByIds($tenant->value, $ids) as $p) {
            $views[$p->id] = new HostObjectView($p->id, $p->name, '/projects/' . $p->id);   // key === requested id
        }

        return $views;
    }

    public function search(TenantRef $tenant, string $text, int $limit): array
    {
        return [];   // called only when the resolver also implements CrmHostObjectSearchInterface (0.7.0)
    }
}
```

Rules on the 360° page:

- a type **with** a resolver: a link the resolver returns (same id, byte for byte) shows its label and URL; a link it
  does not return (deleted, other tenant, no permission) is **hidden**;
- a type **without** a resolver: the link shows its stored label (or "type id") **without** a URL;
- the UI's "add link" form offers only the types that have a resolver (the host id is typed, or picked: see "Link
  picker" below); the service `HostLinkServiceInterface::link()` accepts any valid type.

Return only `http(s)` URLs or local paths from `resolve()`: the template renders the URL as given.

### Link picker (0.7.0, optional)

Two optional capabilities turn the *Link to* form's raw type and bare id field into a named type and a search. They
are separate interfaces a resolver **may** also implement; CrmKit checks them with `instanceof` on every call
(nothing is cached, worker-safe). A resolver that implements neither keeps the form exactly as before.

```php
use Nowo\CrmKitBundle\Domain\Port\{CrmHostObjectResolverInterface, CrmHostObjectSearchInterface, CrmHostObjectTypeLabelInterface};
use Nowo\CrmKitBundle\Domain\Value\{HostObjectView, HostTypeLabel, TenantRef};

final readonly class ProjectResolver implements CrmHostObjectResolverInterface, CrmHostObjectTypeLabelInterface, CrmHostObjectSearchInterface
{
    // type() and resolve() as above

    public function typeLabel(): HostTypeLabel
    {
        return HostTypeLabel::trans('crm.host.project', 'messages');   // or HostTypeLabel::text('Project')
    }

    public function search(TenantRef $tenant, string $text, int $limit): array
    {
        $views = [];
        foreach ($this->projects->searchVisible($tenant->value, $text, $limit) as $p) {   // your query, your matching
            $views[] = new HostObjectView($p->id, $p->name);
        }

        return $views;   // list<HostObjectView>, best first, at most $limit
    }
}
```

- **Label.** `typeLabel()` returns a `HostTypeLabel`: a translation key and domain (translated with the request's
  locale), or a plain text. Without the capability the form shows `type()`. Two types with the same label keep their
  type in brackets.
- **Search.** With `CrmHostObjectSearchInterface` the id field becomes a UiKit combobox (the form loads the
  `combobox` runtime). It calls `GET <ui.path>/{type}/{id}/links/search?q=<text>` (route
  `nowo_crm_kit_link_search`), lists the matches grouped by type label, and puts the picked `<type>:<id>` in the
  hidden `crm_link[hostRef]`; typing again clears it. **Without JavaScript**, or when nothing is picked, the field
  submits the typed text as the id of the type chosen in the select, as before, so the form always works.
- **What CrmKit guarantees around your `search()`.** It is called only after the actor passed the link action's own
  access decision (`edit` on the active record through the CRM gate: the feature gate, your access checker and the
  `nowo_crm_kit.record_access_check` listeners), with the actor's tenant, a text trimmed and nothing else (1–100
  characters; an empty or longer text never reaches you) and a `limit` of 1–20. Every answer is passed back through
  your `resolve()` and kept only when it returns the same id byte for byte, so the picker never lists an object the
  link would refuse, and the label shown is `resolve()`'s. A refused actor gets 404 / 403 (409 for a trashed record)
  and you are not asked.
- **What your `search()` must do.** Scope to `$tenant` and to what the actor may see (as `resolve()` does), match the
  way you want (case, accents, prefix or infix: CrmKit compares nothing, REQ-SEC-006), honour `$limit`, keep it
  stateless (FrankenPHP worker mode). The endpoint has no rate limit of its own: put the CRM path under your usual
  request throttling if your search is costly.
- **On submit** a picked value is accepted only for a type whose resolver has the search capability, and `link()`
  still asks `resolve()` to confirm the id; anything else is the "invalid" / "unknown object" flash, never a free link.
- `Domain\Service\HostObjectPickerInterface` (`searchableTypes()`, `search()`) is the same search as a service, for a
  host page of its own.

## Services a host calls

Interfaces in `Nowo\CrmKitBundle\Domain\Service` (public container aliases). Ids are lowercase UUID strings. Every call
resolves the tenant and the actor and checks the permission itself (404 / 403); writes are write units.

| Service | Methods |
| --- | --- |
| `RecordServiceInterface` | `create(RecordInput): string`, `update(string $id, RecordInput, int $expectedVersion): int`, `trash(SubjectType, string $id, int $expectedVersion)`, `restore(SubjectType, string $id)`, `purge(SubjectType, string $id)` (`manage`), `affiliate(string $contactId, string $companyId, ?string $role, bool $primary, ?bool $primaryContact = null, ?list $purposes = null): string`, `unaffiliate(string $affiliationId)`, `setPrimaryContact(string $companyId, ?string $contactId)`, `setRoles(SubjectType, string $id, list<string> $roles)` |
| `CrmCatalogueInterface` | `roles(): list<string>`, `purposes(): list<string>` (the configured keys) |
| `CrmReaderInterface` | `record(SubjectType, id): RecordView`, `list(ListQuery): ListResult`, `timeline(SubjectType, id, int $limit = 50, ?string $before)`, `duplicates`, `notes`, `searchNotes(string $query, int $limit = 20): list<NoteHit>` (0.5.0), `notesOf(list<SubjectRef>, int $perSubject = 5): array<key, list<NoteView>>` (0.5.0), `links`, `panels`, `consents(contactId)`, `tags()`, `fields(SubjectType, bool $withArchived)`, `owners()`; see [Searching notes](#searching-notes-050) |
| `TagServiceInterface` | `create(name, colour): string`, `change(id, name, colour, int $v)`, `delete(id)` (`manage`); `assign(SubjectType, id, list<tagId>)` (`edit`, set semantics) |
| `FieldServiceInterface` | `define(SubjectType, key, label, FieldType, choices, required, position): string`, `change(id, label, choices, required, position, int $v)`, `archive(id, bool $archived, int $v)` (`manage`) |
| `NoteServiceInterface` | `add(SubjectType, subjectId, body, pinned): string`, `edit(id, body, pinned, int $v)`, `delete(id)` |
| `HostLinkServiceInterface` | `link(SubjectType, subjectId, HostObjectRef, ?label): string` (idempotent), `unlink(linkId)`, `subjectsLinkedTo(HostObjectRef): list<SubjectRef>` ("companies of project 42") |
| `TimelineInterface` | `record(SubjectType, subjectId, labelKey, params, ?url)`: a host entry (`labelKey` of the host's `messages` domain, `^[a-z0-9_.-]{1,120}$`; ≤ 20 scalar params with keys `^[a-z][a-z0-9_]{0,39}$`, strings ≤ 200; `url` a local path) |
| `ConsentServiceInterface` | `record(contactId, purpose, bool $granted, ConsentSource, ?evidence): string`, `current(contactId): array<purpose, bool>` |
| `ImportServiceInterface` | `upload(SubjectType, ImportFormat, fileName, bytes): string`, `preview(id, rows = 20): ImportView`, `previewMapping(id, mapping, rows = 20): ImportView` (0.4.0, stored nowhere), `unfinished(limit = 5): array{total, imports}` (0.4.0), `confirm(id, mapping, DuplicatePolicy, int $v)`, `run(id, ?int $maxChunks): bool`, `cancel(id)` |
| `MergeServiceInterface` | `preview(SubjectType, survivorId, otherId): MergePreview`, `merge(SubjectType, survivorId, otherId, list<field> $takeFromOther, int $survivorVersion, int $otherVersion)` |
| `CrmExporterInterface` | `csv(ListQuery): iterable<string>` (`manage`), `vcard(contactId): string` (`view`) |
| `CrmPersonalDataInterface` | `export(contactId): array`, `erase(contactId)` (`manage`, idempotent) |
| `CrmSettingsInterface` | `get(): array{trash_days, timeline_years, import_keep_days, merge_keep_days, version}`, `update(int ×4, int $expectedVersion)` (`manage`) |
| `CrmBatchLookupInterface` (0.2.1) | a **system API without access checks** for the host's backend jobs: see [Batch lookups for host jobs](#batch-lookups-for-host-jobs) |
| `CrmActorPersonalDataInterface` (0.2.1) | a **system API without tenant scope or access checks**: `exportActor()`, `anonymiseActor()`; see [A person's references](#a-persons-references-export-and-anonymisation) |

### Searching notes (0.5.0)

For a host feature that reads across records (Beacon's *Ask AI* over the CRM, a global search), `CrmReaderInterface`
has two reads of notes beside `notes(SubjectType, id)`:

```php
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;

// Notes of the tenant's active companies and contacts that contain the text, newest first.
foreach ($reader->searchNotes('renewal budget', 20) as $hit) {
    $hit->subjectType;   // SubjectType::Company or SubjectType::Contact
    $hit->subjectId;     // the record's id (ids, never entities)
    $hit->excerpt;       // up to 200 characters around the first match, '…' on each cut side
    $hit->note;          // NoteView: id, body, pinned, author id and name, version, createdAt, updatedAt
}

// The latest notes of several records at once (pinned first, then newest), keyed by SubjectRef::key().
$notes = $reader->notesOf([
    SubjectRef::of(SubjectType::Company, $companyId),
    SubjectRef::of(SubjectType::Contact, $contactId),
], perSubject: 5);
$notes['company:' . $companyId]; // list<NoteView>, or no key at all
```

- **Access.** Both need `view` in the tenant (`AccessDeniedException` / `NotAvailableException` otherwise, as `list()`).
  Every record a note is on goes through the same per-record check as `notes()` (the access checker, so every
  `nowo_crm_kit.record_access_check` listener) and through the owner scoping of the lists
  (`nowo_crm_kit.record_visibility`), decided for each batch of rows **before** a row counts towards the limit: a
  hidden record shows nowhere, not in the hits, their number or an excerpt.
- **Which records.** `searchNotes()` reads active records only (not trashed, merged or erased ones, as the lists).
  `notesOf()` answers active and trashed records (as their page does); an unknown, erased, merged or hidden record, a
  deal reference or another tenant's id gets no key, with no hint which. An erased contact has no notes left (erasure
  deletes them); a note whose author was anonymised shows the placeholder author id and no name, as on the record's
  page.
- **Search.** A case-insensitive portable `LIKE` on the note text: `%`, `_`, `\` and the escape character are literal.
  The text is trimmed and cut to 200 characters; under 2 characters nothing is searched (`[]`). `$limit` is clamped to
  1–50. Matching notes are read in rounds of 50, at most 10 rounds (500 matches looked at): a search whose first 500
  matches are all on hidden records returns fewer hits than the limit.
- **Cost.** `searchNotes()`: per round one note query and one record query per type. `notesOf()`: per 100 records one
  record query per type, one query for the note ids (`ROW_NUMBER()`, MySQL 8 / MariaDB 10.2 / PostgreSQL / SQLite
  3.25) and one for the notes, plus one author-name lookup; `$perSubject` is clamped to 1–50. Nothing is kept between
  calls (FrankenPHP worker mode).

### Creating and editing a record

```php
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\{RecordInput, RecordServiceInterface};

$companyId = $records->create(new RecordInput(SubjectType::Company, [
    'name'    => 'Acme Ltd',
    'website' => 'https://www.acme.example',
    'tax_id'  => 'B-12.345.678',
], owner: $userId));

$contactId = $records->create(new RecordInput(SubjectType::Contact, [
    'first_name' => 'Ana',
    'last_name'  => 'Ruiz',
    'email'      => 'ana@acme.example',
], custom: ['vat_regime' => 'general'], tagIds: [$tagId]));

$records->affiliate($contactId, $companyId, 'Buyer', primary: true);

// Edit: only the keys given change; setOwner: false keeps the owner; custom/tagIds null keep them.
$view = $reader->record(SubjectType::Contact, $contactId);
$records->update($contactId, new RecordInput(SubjectType::Contact, ['job_title' => 'Head of purchasing'], setOwner: false), $view->version);
```

Core fields: companies `name` (required), `legal_name`, `tax_id`, `website` (http(s)), `email`, `phone`, `industry`,
`street`, `postal_code`, `city`, `region`, `country` (ISO 3166-1 alpha-2), `description`; contacts `first_name`,
`last_name` (one of the two required), `email`, `phone`, `mobile`, `job_title`, the address fields and (0.19.0)
`language`. Values are trimmed, empty strings become null, and every error is collected into one
`InvalidInputException` (field ⇒ translation key).

### A contact's preferred language (0.19.0)

`language` is a BCP 47 tag stored in canonical case (`ES` ⇒ `es`, `pt_pt` ⇒ `pt-PT`; `LocaleCode`), null when not set.
With `contact_locales` configured only those tags are accepted (`error.language_not_allowed`; a malformed tag is
`error.language`); a stored tag that is no longer offered stays on edit. The contacts list filters by it
(`?language=es`, `?language=none`), the API returns it in `values.language` and the HubSpot import maps `hs_language`.

A host job that writes to contacts in their language (greetings, closure notices) reads the languages in one query per
500 contacts, optionally only of the contacts that consent to a purpose now; it is a system API (no permission or
visibility check, never with request input):

```php
use Nowo\CrmKitBundle\Domain\Service\CrmBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/** @var CrmBatchLookupInterface $lookup */
$languages = $lookup->contactLanguagesOf(new TenantRef($tenantId), $contactIds, 'marketing_email');
foreach ($languages as $contactId => $language) {
    $notice = $templates->closureNotice($language ?? $defaultLanguage);   // the host's own choice of template
}
// Contacts that are not active, not of the tenant or not consenting are not in $languages.
```

### Linking from a host page

```php
$links->link(SubjectType::Company, $companyId, new HostObjectRef('project', '42'), 'Website relaunch');

foreach ($links->subjectsLinkedTo(new HostObjectRef('project', '42')) as $subject) {
    $view = $reader->record($subject->type, $subject->id->value);   // active records of the current tenant only
}

$timeline->record(SubjectType::Company, $companyId, 'crm.timeline.invoice_sent', ['number' => 'F-2026-0042'], '/invoices/77');
```

## Events

Plain classes in `Nowo\CrmKitBundle\Domain\Event`, dispatched through the Symfony event dispatcher **after the
commit** (a rollback or a replay drops them). Each extends `CrmEvent` (`tenant`, nullable `actor`, `occurredAt`) and
carries ids and VOs only.

| Event | Extra data |
| --- | --- |
| `RecordCreated`, `RecordTrashed`, `RecordRestored`, `RecordPurged` | `type`, `id` |
| `RecordsPurged` (0.2.1) | `subjects` (`list<SubjectRef>`, type + id, no owner); `actor` is null |
| `RecordUpdated` | `type`, `id`, `changed` (field names) |
| `RecordsMerged` | `type`, `survivorId`, `mergedId` |
| `ContactErased` | `contactId` |
| `NoteAdded` | `type`, `subjectId`, `noteId` |
| `ConsentRecorded` | `contactId`, `purpose`, `granted` |
| `ImportCompleted` | `type`, `importId`, `counts` (per outcome) |
| `TagsChanged` | `type`, `id`, `added`, `removed` (tag ids) |
| `RolesChanged` (0.2.0) | `type`, `id`, `added`, `removed` (role keys) |
| `HostLinkAdded`, `HostLinkRemoved` | `type`, `id`, `hostType`, `hostId` |

```php
#[AsEventListener]
final readonly class ProjectClientSync
{
    public function __invoke(RecordsMerged $event): void
    {
        // Point your own references at $event->survivorId.
    }
}
```

The event names are the class names; `Infrastructure\Symfony\Event\CrmKitEvents` has a constant for each (0.2.1):
`RECORD_CREATED`, `RECORD_UPDATED`, `RECORD_TRASHED`, `RECORD_RESTORED`, `RECORD_PURGED`, `RECORDS_MERGED`,
`CONTACT_ERASED`, `NOTE_ADDED`, `CONSENT_RECORDED`, `IMPORT_COMPLETED`, `TAGS_CHANGED`, `ROLES_CHANGED`,
`HOST_LINK_ADDED`, `HOST_LINK_REMOVED` (e.g. `#[AsEventListener(event: CrmKitEvents::CONTACT_ERASED)]`).

What a host that keeps its own copy of links, e-mails or affiliations listens to:

| Change | Event | Notes |
| --- | --- | --- |
| A link removed by `unlink()` | `HostLinkRemoved` | record `type` + `id`, `hostType` + `hostId` |
| A record merged into another | `RecordsMerged` | `type`, `survivorId` (to), `mergedId` (from); the merged record's links, roles, tags and affiliations moved to the survivor (no `HostLinkRemoved` / `HostLinkAdded` for them) |
| A contact erased (GDPR) | `ContactErased` | `contactId`; its links, tags, roles and affiliations are deleted with it (no `HostLinkRemoved` for them) |
| A record trashed | `RecordTrashed` | it leaves every batch lookup at once (except `rolesAndTagsOf()`); `RecordRestored` brings it back |
| A trashed record purged with `purge()` | `RecordPurged` | one event per record; its links, tags, roles and affiliations are deleted with it |
| Records deleted by the scheduled retention purge (`nowo:crm-kit:purge`) | `RecordsPurged` (0.2.1) | one event per committed batch (at most 200 records of one type: trashed records past `trash_days`, merge tombstones past `merge_keep_days`), after that batch's commit; a batch that rolls back announces nothing. Delete the rows you derived from these ids (GDPR) |

There is no `CompanyErased`: companies hold no personal data and are not erased; a company leaves through the trash
(`RecordTrashed`, then `RecordPurged` or `RecordsPurged`). As a safety net for missed events, a nightly sweep can
pass the ids it holds to `CrmBatchLookupInterface::existing()` and drop those that are gone.

## A person's references (export and anonymisation)

`CrmActorPersonalDataInterface::exportActor($actorId)` (its own service, so the tenant-scoped
`CrmPersonalDataInterface` stays safe for GDPR pages) lists every CRM reference to a host person **in every tenant**
(tenant ⇒ kind such as `company.owner`, `note.author`, `activity.actor` ⇒ row keys); `anonymiseActor($actorId)`
replaces each with `anonymised` in batches of 200 rows, one transaction each, and returns how many it replaced (0
when run again). **(0.15.0)** With `pipeline.enabled` the kinds include `deal.owner`, `deal.created_by`,
`deal.updated_by`, `stage_change.actor` and `next_action.created_by`; with `import.hubspot.enabled`
`hubspot_connection.created_by` / `updated_by`. **(0.17.0)** With `forecast.enabled`:
`forecast_override.overridden_by`, `forecast_change.actor`, `forecast_period.closed_by` / `reopened_by`,
`forecast_settings.updated_by`, `stage_forecast.updated_by`, `goal.assignee`, `goal.created_by` / `updated_by` and
`forecast_snapshot.rep`; the export then adds `details` (tenant ⇒ kind ⇒ row key ⇒ the goal's metric, period, target
and attained value, the override's deal, categories, reason and time, the rep snapshot line). Anonymisation deletes
the person's own goals (`goal.assignee`) and rep snapshot
lines, and blanks the reasons the person wrote on overrides and history unless `gdpr.keep_member_reasons: true`; team
and tenant lines and team goals stay. System actor ids (`system:<key>`) are not persons: both calls refuse
them, and rows a system actor wrote are never exported or replaced. Records, notes and everyone else's data stay. After the commits it dispatches `ActorAnonymised`
(`CrmKitEvents::ACTOR_ANONYMISED`: tenant and count, never the id) and audits `crm.actor.anonymised` per tenant.

> **System API.** No tenant, no actor and no permission check: call it only from trusted server-side code (an
> account-deletion job), never from a page, an API endpoint or an agent tool (MCP) a person can reach. Audit entries
> your sink already stored are yours to anonymise.

## Batch lookups for host jobs

`CrmBatchLookupInterface` (0.2.1, public alias) answers a host's backend jobs ("which customers does this e-mail
thread, domain or issue concern?") with **one read query per call** (per chunk of `CrmBatchLookupInterface::CHUNK` =
500 inputs; a longer list runs one query per chunk, never one per input).

> **System API.** Every method takes the `TenantRef` explicitly and is scoped to it, but it does **not** resolve the
> tenant, the feature gate or the actor, and checks **no permission** and **no record visibility**
> (`security.resource_scoping`). It is meant for trusted server-side code (queue consumers, cron jobs). Never pass it a
> tenant or input taken from a request, and never show its results to a person, without your own checks
> ([SECURITY.md](SECURITY.md#host-extension-points)). For per-user reads use `CrmReaderInterface` /
> `HostLinkServiceInterface`.

| Method | Result |
| --- | --- |
| `contactsByEmails(TenantRef, list<string> $emails)` | `array<emailKey, list<contactId>>`. Keys are the inputs trimmed and lowercased (`EmailAddress::lookupKey()`, the stored contact e-mail key). The key is unique per tenant, so a list holds at most one id today; it stays a list. |
| `companiesByDomains(TenantRef, list<string> $domains)` | `array<domainKey, list<companyId>>` (ascending). Keys are `CompanyDomain::key()`: the lowercase host without `www.`, as stored from the website; a URL is accepted. Several companies may share a domain. No free-mail filter: that is the caller's concern. |
| `subjectsLinkedToMany(TenantRef, list<HostObjectRef>)` | `array<hostKey, list<SubjectRef>>`, the batch form of `subjectsLinkedTo()`. `hostKey` is `HostObjectRef::key()`: `<type>:<id>` (the type never holds `:`, so the first `:` splits it). Link creation order; each `SubjectRef` carries the owner. |
| `affiliationsOf(TenantRef, list<string> $contactIds)` | `array<contactId, list<companyId>>`: the primary affiliation first, then by affiliation date, then company id. |
| `existing(TenantRef, list<SubjectRef>)` | `list<SubjectRef>`: the given records whose row still exists in the tenant, **whatever its status** (active, trashed, merge tombstone, erased contact); purged or unknown ids are left out. Input order, first occurrence, the input objects as given. For reconciliation sweeps: what is missing is gone for good. |
| `rolesAndTagsOf(TenantRef, list<SubjectRef>)` | `array<subjectKey, RolesAndTags>`; `subjectKey` is `SubjectRef::key()` (`company:<id>` / `contact:<id>`); `RolesAndTags::$roles` holds the configured role keys in catalogue order, `$tags` the tag name keys (lowercase) in byte order. |

Shapes: every usable input is a key of the result, with an empty list (or empty `RolesAndTags`) when nothing matched;
duplicates collapse; unusable inputs (an empty or invalid address, a host-less domain, an id that is not a lowercase
UUID) are left out. Only **active** records are returned: trashed records, merge tombstones and erased contacts never
are (an affiliation counts when both the contact and the company are active). `rolesAndTagsOf()` and `existing()` read
the rows of the given records whatever their status. Read-only: no write unit, no event, no lock; stateless (worker mode).

```php
use Nowo\CrmKitBundle\Domain\Service\CrmBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Value\{HostObjectRef, TenantRef};

final readonly class AffectedCustomersJob
{
    public function __construct(private CrmBatchLookupInterface $crm)
    {
    }

    public function __invoke(string $organisationId, array $senderEmails, array $issueIds): void
    {
        $tenant   = new TenantRef($organisationId);                    // from the job's own trusted payload
        $contacts = $this->crm->contactsByEmails($tenant, $senderEmails);
        $linked   = $this->crm->subjectsLinkedToMany($tenant, array_map(
            static fn (string $id): HostObjectRef => new HostObjectRef('issue', $id),
            $issueIds,
        ));
        $companies = $this->crm->affiliationsOf($tenant, array_merge(...array_values($contacts)));
        // …
    }
}
```

### Deals of a roll-up (0.14.0)

`CrmDealBatchLookupInterface` (public alias of the same service; a separate interface so that hosts implementing
`CrmBatchLookupInterface` keep working) has the same system-API rules:

| Method | Result |
| --- | --- |
| `companiesOfDeals(TenantRef, list<string> $dealIds)` | `array<dealId, list<SubjectRef>>`: the deal's company (with its owner) when it is active, else an empty list. Only the tenant's deals that exist and are not in the trash are keys: an unknown, foreign or trashed deal, or an id that is not a lowercase UUID, is **absent** (never an error). One query per 500 deals (a 200-deal roll-up is one query). `[]` without `pipeline.enabled`. |

The tenant is a `TenantRef` like every other method of the batch lookups (built from the job's own trusted organisation
id), not a bare string.

## Errors

| Exception (`Domain\Exception`, or `Application\Shared`) | Meaning | HTTP on the bundle's routes |
| --- | --- | --- |
| `NotAvailableException` | no tenant, feature off, no actor, unknown id or another tenant's record | 404 |
| `AccessDeniedException` | permission refused inside an enabled tenant | 403 |
| `ConflictException` (`errorCode`) | domain conflict: `crm_record_stale`, `crm_record_merged` (`recordId` = survivor), `crm_record_trashed`, `crm_merge_stale`, `crm_import_running`, `crm_limit_reached`, `crm_settings_stale`, `crm_write_conflict` (a racing writer's unique row that one more attempt did not settle; nothing committed, a retry is safe) | 409, no `Retry-After`, no `X-Conflict-Code` |
| transaction-doctrine's `ConcurrencyConflict` | a lock conflict: another writer held the rows and the replays did not settle it | 409 `CONFLICT_001` + `Retry-After` + `X-Conflict-Code` (`CONFLICT_002` when the request already committed part of its work) |
| `LogicException` | a write called inside a transaction that is already open, or with pending host changes on a shared entity manager | 500 (a programming error: call the CRM outside your transaction) |
| `InvalidInputException` (`errors`: field ⇒ key) | input refused | form errors; 422 (JSON) / 400 |
| `ImportFileException` | file refused at upload (size, encoding, header, rows) | form error |

Forms of the UI handle the expected cases themselves: a stale record form is shown again with the current values,
a flash and status 409; POST actions (trash, restore, notes, tags, links, consent) flash the conflict and redirect.

## Roles and affiliation purposes

Since 0.2.0 ([CONFIGURATION.md](CONFIGURATION.md#roles-and-affiliation-purposes), contract section 6.8).

- **Roles** say what a party is to the tenant: a company or a contact holds any number of them (`customer`,
  `supplier`, `partner` built in; `distributor` and keys of your own by configuration). One entity serves customers
  and suppliers: a supplier that also buys is a company with both roles. A private customer is a contact with the
  `customer` role and no company. Prospect and former customer are lifecycle stages of the customer role (funnels,
  0.3.0); a competitor is a tag.
- **The company's primary contact**: at most one per company, set from the company page ("Make primary contact",
  "Remove as primary contact"), in the affiliation form of the contact (an unticked box keeps it), through `setPrimaryContact()` / `affiliate(…, primaryContact: true)` or by an
  import column; the previous one is cleared.
- **Purposes** say what a contact is the company's contact for (several per affiliation).

```php
use Nowo\CrmKitBundle\Domain\Service\ListQuery;

$supplierId = $records->create(new RecordInput(SubjectType::Company, ['name' => 'Parts Ltd'], roles: ['supplier']));
$records->setRoles(SubjectType::Company, $supplierId, ['supplier', 'customer']);   // set semantics

$records->affiliate($contactId, $supplierId, 'Accounts', primary: true, primaryContact: true, purposes: ['billing']);
$records->setPrimaryContact($supplierId, $otherContactId);                          // clears the previous one

$suppliers = $reader->list(new ListQuery(SubjectType::Company, role: 'supplier'));
$billing   = $reader->list(new ListQuery(SubjectType::Contact, companyId: $supplierId, purpose: 'billing'));
$primaries = $reader->list(new ListQuery(SubjectType::Contact, role: 'customer', primaryContactOnly: true));
```

`RecordView::$roles` holds the configured role keys of a record (catalogue order) and every `AffiliationView` its
`primaryContact` flag and `purposes`. A key removed from the configuration stays in the database but is hidden; the
GDPR export lists every stored role. The list pages filter by `role` (and, for contacts, `purpose` and
`primary_contact=1`); unknown keys in the URL are ignored, while `ListQuery` itself refuses a string that is not a
valid key (`InvalidInputException`). An affiliation edit replaces only the configured purposes; stored ones no longer
configured stay.

## Pages and routes

Under the import prefix and `ui.path` (default `/crm`); names `nowo_crm_kit_<name>`; `{type}` is `companies` or
`contacts`. Every POST carries a CSRF token.

| Name | Path | Methods | Permission |
| --- | --- | --- | --- |
| `home` | `/` | GET | redirect to companies |
| `list` | `/{type}` (`q`, `tag`, `role`, `owner`, `status=trashed`, `sort=name\|created\|updated`, `direction`, `page`, `per_page`; contacts also `purpose`, `primary_contact=1`) | GET | view |
| `new` | `/{type}/new` | GET, POST | edit |
| `show` | `/{type}/{id}` (a merged id redirects to the survivor) | GET | view |
| `edit` | `/{type}/{id}/edit` | GET, POST | edit |
| `trash`, `restore` | `/{type}/{id}/trash`, `/{type}/{id}/restore` | POST | edit |
| `purge` | `/{type}/{id}/purge` | POST | manage |
| `merge` | `/{type}/{id}/merge` (pick; `?other=<id>` preview and confirm) | GET, POST | edit on both |
| `export` | `/{type}/export.csv` (the list's filters) | GET | manage |
| `note_add` | `/{type}/{id}/notes` | POST | edit |
| `note_edit`, `note_delete` | `/notes/{id}/edit`, `/notes/{id}/delete` | POST | edit (own) / manage |
| `tags_assign` | `/{type}/{id}/tags` | POST | edit |
| `link_add`, `link_remove` | `/{type}/{id}/links`, `/links/{id}/remove` | POST | edit |
| `affiliate`, `unaffiliate` | `/contacts/{id}/affiliations`, `/affiliations/{id}/remove` | POST | edit |
| `primary_contact`, `primary_contact_clear` (0.2.0) | `/companies/{id}/primary-contact/{contact}`, `/companies/{id}/primary-contact/clear` (action token) | POST | edit on the company |
| `consent` | `/contacts/{id}/consent` | POST | edit |
| `vcard` | `/contacts/{id}/vcard` | GET | view |
| `gdpr_export`, `erase` | `/contacts/{id}/gdpr-export` (JSON download), `/contacts/{id}/erase` | POST (both with the action token `crm_action[_token]`) | manage |
| `import`, `import_show` | `/import` (`?subject=contact\|company`), `/import/{id}` (preview, confirm; `do=preview` re-checks the rows with the posted mapping, `do=run` continue, `do=cancel`); 0.4.0: also the import modal's steps | GET, POST | import |
| `tags`, `tag_edit` | `/admin/tags`, `/admin/tags/{id}` (rename, recolour, delete) | GET, POST | manage |
| `fields`, `field_edit` | `/admin/fields`, `/admin/fields/{id}` (change, archive) | GET, POST | manage |
| `settings` | `/admin/settings` | GET, POST | manage |

**(0.20.0)** `/admin` in these tables is `ui.admin_segment` (default `admin`), and with any other segment the Settings
page is `/<segment>/general`: `admin_segment: settings` gives `/settings/tags`, `/settings/fields`, `/settings/funnels`,
`/settings/general`. The route names stay; the old `/admin/…` addresses redirect (301 for GET / HEAD, 308 for POST)
unless `ui.admin_redirects: false` ([CONFIGURATION.md](CONFIGURATION.md#admin-segment-0200)).

Templates live under `@NowoCrmKit/` and extend UiKit's page templates; a host overrides one through Symfony's bundle
template path (`templates/bundles/NowoCrmKitBundle/…`) if it must, but the brand comes from UiKit tokens.

### Page layout options (0.6.0, 0.6.1, 0.7.0, 0.8.0)

Beacon's UX review 1.171 (UX-002, 003, 005, 006, 010, 026 – 031). Every option lives under `nowo_crm_kit.ui` and keeps
the 0.5.0 behaviour unless it says otherwise:

| Option | Values (default) | Effect |
| --- | --- | --- |
| `row_actions` | `buttons` (default) \| `menu` | `menu`: *Open* and *Edit* stay icon buttons; *Restore* and *Move to trash* go into the UiKit row-actions menu (the kebab), *Delete* last. The bundle registers its own `row_actions` partial for `NowoCrmKitBundle` in the UiKit theme (`theme.bundles.NowoCrmKitBundle.partials.row_actions`); a host entry of the same name wins. |
| `header_actions` | `toolbar` (default) \| `split` | The list header actions (*New*, *Export CSV*, *Import*) are always `View\Action` objects in `page.header.actions` of the UiKit `ListPage`, passed to the template as `page`: a host with the UiKit compact header (`header.compact_actions: bar`) reads them from there and shows its own page-actions menu, so **the bundle never renders a second menu** under the header. `split` uses UiKit's split layout (one primary button, the rest in the more menu) for hosts without the compact header. |
| `record_actions` | `split` (default) \| `toolbar` | Record page header. `split`: *Edit* is an icon button, *Merge*, *vCard*, *Export personal data*, *Move to trash* and *Erase personal data* are in the more menu, destructive last (with their confirmation). `toolbar`: every action is a button, as in 0.5.0. |
| `record_tabs` | `true` (default) \| `false` | `false` hides the list tabs (Companies, Contacts, Tags…) on record pages. |
| `filters_fold` | `false` (default) \| `true` | The UiKit fold toggle on the filters card of the lists. |
| `filters_slot` | `null` (default) \| a Twig template | A host template that wraps the filters region, e.g. Beacon's `shared/_filters_collapse` bottom sheet for phones. It receives `page`, `form` (the filter `FormView`) and `filters` (the rendered UiKit filters, print it with `{{ filters }}`). |
| `list_tabs` (0.6.1) | `true` (default) \| `false` | `false` hides the area tabs (Companies, Contacts, Deals, Tags, Custom fields, Settings, Funnels) on every page but the company / contact record page: the lists, the admin pages, the import, deal and funnel pages and the forms (`PageHeader::tabs` is null). The record page follows `record_tabs`; set both to `false` to hide the tabs everywhere. |
| `admin_create` (0.6.1, 0.8.0) | `inline` (default) \| `dialog` \| `dialog_inline` (deprecated) | Create on **Tags** and **Custom fields**. `inline`: the create form in a card under the list (0.6.0). `dialog` (**on demand since 0.8.0**): a `View\Action` (kind `create`) in `page.header.actions` — *New tag*, or *New field for companies* and *New field for contacts* — that is a real `<a href>` to the page with `?new=1` (`?for=<subject>&new=1`) carrying UiKit's remote form opener attributes (`data-nowo-ui-dialog-open`, `-src`, `-form`, `-title`, `aria-haspopup="dialog"`); the page renders one empty `remote_form_dialog` shell (`dialog#crm-tag-dialog`, `dialog#crm-field-dialog`) and no create form. On open UiKit's `js/nowo-ui-dialog.js` fetches the href with `X-Nowo-Dialog: 1`: the route answers the fragment `_dialog_form.html.twig` (200), an invalid submission **422** re-rendered in the dialog, success **204** + `X-Nowo-Redirect` (`<ui.path>/admin/tags`, `<ui.path>/admin/fields?for=<subject>`). Without JavaScript `?new=1` (and an invalid submission, 422) shows the form in a card under the list (`crm-tag-form`, `crm-field-form`); a valid one redirects (303). Every answer carries `Vary: X-Nowo-Dialog`. Same routes, form names (`crm_tag`, `crm_field`), CSRF tokens and access checks (`manage`, the access checker and the `*_ACCESS_CHECK` events; 403 on the fragment too). `dialog_inline` (**deprecated since 0.8.0, removed in 1.0**): the 0.6.1 – 0.7 behaviour, a UiKit `confirm_dialog` with the form rendered in the page (`admin/_create.html.twig`, `crm_create`), for hosts whose template overrides still rely on it. |
| `settings_width` (0.6.1) | `form` (default) \| `full` | `form`: the Settings form in UiKit's form panel, whose width is the host's form column (`form_panel` slot). `full`: the form in the bundle's card at the full content width, like the lists and the other CRM forms. |
| `tab_icons` (0.7.0) | `{}` (default: the built-in Tabler set) \| area ⇒ icon name | The icon of each area tab, shown when the host's tab style (`data-tab-style` `icon-text` or `icon`) asks for icons and its UiKit icon set draws the name. Merged over the defaults (`companies: tabler:building`, `contacts: tabler:users`, `deals: tabler:briefcase`, `tags: tabler:tags`, `fields: tabler:forms`, `settings: tabler:settings`, `funnels: tabler:filter`): name only the areas you change; `""` or `null` removes an icon. See CONFIGURATION, "Area tab icons". |
| `list_per_page` (0.8.0) | `[]` (default) \| a list such as `[10, 25, 50, 100]` | A **Rows per page** select (`select[name=per_page]`, label *Rows per page*) in the filter card of the company and contact lists, Tags and Custom fields, submitted with the other filters (no auto-submit). `per_page` is checked against the list (else `page_size`; without the option: UiKit's 10, 25, 50, 100 and `page_size`); `page_size` must be one of the values. The pager (`[data-nowo-ui-region="pagination"]`, "Showing x–y of z") renders under every list with rows, a single page included. |
| `pipeline_forms` (0.9.0) | `inline` (default, deprecated) \| `dialog` | The forms and confirms of the funnel pages (`pipeline.enabled`). `dialog`: each is its own page — deal *Move to a stage* (`GET`/`POST <ui.path>/deals/{id}/stage`), *Add a next action* (`<ui.path>/{companies\|contacts\|deals}/{id}/next-actions`), *Set stage* (`<ui.path>/{companies\|contacts}/{id}/lifecycle`, 404 without a lifecycle funnel of the type), *Move to trash* / *Delete for good* (`<ui.path>/deals/{id}/trash`, `/purge`: the question, a CSRF post, a danger submit, Cancel focused first), *New funnel* (`<ui.path>/admin/funnels/new`), *New stage* (`<ui.path>/admin/funnels/{id}/stages/new`), *Edit stage* (`<ui.path>/admin/stages/{id}?funnel=<funnel id>`, 404 without it) — opened by real `<a href>` links (`data-nowo-ui-dialog-open="crm-pipeline-dialog"`, `-src`, `-form`, `-title`, `aria-haspopup="dialog"`) into the page's one empty `remote_form_dialog` shell (`dialog#crm-pipeline-dialog`, printed only when the page has an opener). With `X-Nowo-Dialog: 1` the routes answer the fragment `_dialog_form.html.twig` (200), an invalid submission, a stale version or a refused task **422** with the message in place, success **204** + `X-Nowo-Redirect` (route-generated); without the header the full form page `pipeline/form.html.twig` (a stale version **409**, success 303 + flash). Every answer carries `Vary: X-Nowo-Dialog`. Same access checks (deny by default; 404 outside the tenant or for a hidden deal / record, 403 without `edit`, `delete` or `manage` — on the fragments too), CSRF tokens (`crm_stage_move`, `crm_next_action`, `crm_lifecycle`, `crm_funnel`, `crm_stage`, `crm_action`) and versions as the inline forms; lock conflicts keep their 409. `inline`: the 0.3 – 0.8 forms in the pages (the routes answer `GET` with the full form page too). |
| `record_create` (0.8.0) | `page` (default) \| `dialog` | *New company* / *New contact* (header action `crm-record-new`, empty state `crm-record-new-empty`). `dialog`: the action stays a real `<a href="…/{companies\|contacts}/new">` (the no-JS fallback and deep link) and carries UiKit's remote form opener attributes (`data-nowo-ui-dialog-open="crm-record-dialog"`, `data-nowo-ui-dialog-src`, `data-nowo-ui-dialog-form`, `data-nowo-ui-dialog-title`, `aria-haspopup="dialog"`); the list renders one empty `remote_form_dialog` shell (`dialog#crm-record-dialog`). On open UiKit's `js/nowo-ui-dialog.js` fetches the form page with `X-Nowo-Dialog: 1`: the route answers the fragment `record/_form_dialog.html.twig` (200), an invalid submission **422** re-rendered in the dialog (a plan limit too, with its message on top), success **204** + `X-Nowo-Redirect: <ui.path>/{companies\|contacts}/<id>` (generated from the route, same origin; the flash shows on the record page). Every answer of the route carries `Vary: X-Nowo-Dialog`. The header selects only the template and the success answer: the same access checks (`create`, the access checker and the `*_ACCESS_CHECK` events, 403 on the fragment too), tenant and CSRF token (`crm_record[_token]`) as the page. |

Tags and Custom fields (0.8.0) always have a filter card (the name search `q`: the tag name, or the field label or key,
case-insensitive, at most 100 characters; plus *Rows per page* with `list_per_page`) and the pager; *Nothing matches
the search.* when the search finds nothing.

#### Templates (0.8.0)

| Template | Variables | Notes |
| --- | --- | --- |
| `record/list.html.twig` | `page` (`ListPage`), `crm_import_dialog`, `crm_record_dialog` (`{id, title}` or null) | With `record_create: dialog`, includes UiKit's `remote_form_dialog` partial once (id `crm-record-dialog`, `data-testid="crm-record-dialog"`). |
| `_dialog_form.html.twig` | `form` (`FormView`), `action` (the URL it posts to), `dialog` (the dialog id), `testid`, `submit` (translation key, default `form.save`) | The fragment of every create dialog: the form named by the dialog title (`aria-labelledby="<dialog>-title"`, id `<dialog>-form`), the form errors in a `role="alert"` block (`<testid>-errors`), the fields, and the Save (`type="submit"`, `<testid>-submit`) / Cancel (`type="button"`, `data-nowo-ui-dialog-close`, `<testid>-cancel`) row marked `data-nowo-ui-dialog-actions`, which UiKit moves into the dialog footer. Test ids: `crm-record-dialog-form`, `crm-tag-form-dialog-form`, `crm-field-form-<subject>-dialog-form`. |
| `admin/tags.html.twig`, `admin/fields.html.twig` | `page` (with `filters` and `pagination`), `form`, `crm_create`, `crm_create_remote` (0.8.0: `{id, title, fallback}` or null) | With `admin_create: dialog` they include `admin/_create_remote.html.twig` (the shell and, for `?new=1` or a 422 without JavaScript, the form card); `crm_create` is then null and `form` stays set, so a 0.7 override still renders the inline form. |
| `admin/_create.html.twig` | `create` | **Deprecated since 0.8.0** (removed in 1.0): only with `admin_create: dialog_inline`. |
| `_dialog_form.html.twig` (0.9.0) | adds `intro` (text or null) and `variant` (default `btn_primary`) | `btn_danger` for a destructive confirm: Cancel gets `autofocus`. |
| `pipeline/form.html.twig` (0.9.0) | `page` (`FormPage`) | The full page of a pipeline form (no-JS fallback, deep link); prints the form's own errors above the fields. |
| `pipeline/_dialog.html.twig` (0.9.0) | `crm_dialog` (`{id, title}` or null) | The page's one remote form dialog shell (`crm-pipeline-dialog`). |
| `pipeline/deal.html.twig`, `pipeline/_record.html.twig`, `pipeline/funnels.html.twig`, `pipeline/funnel.html.twig` (0.9.0) | `openers` / `pipeline.openers`, `stages[].edit`, `add_opener`, `crm_dialog` | With `pipeline_forms: dialog` the inline form variables are empty / null (deprecated with `inline`). |

Always on (visual fixes): every filter field has a label, a placeholder or an empty option that names it (*Any tag*,
*Any role*, *Any owner*…), the search field has a label and a placeholder; checkboxes no longer take the text input
class, so the host form theme draws them (they were a tall empty box); *Remove* (unlink a company, remove a host
link) is a secondary icon `×` (UiKit kind `close`), not a red trash; the tag colour is a swatch in the tag list and a
swatch radio in the tag form (markup `crm-kit-swatch`, `crm-kit-tag--<colour>`; the optional stylesheet
`asset('css/nowo-crm-kit.css', 'nowo_crm_kit')` draws them and reads `--crm-kit-colour-<name>` tokens); the empty
blocks of the record page (contacts, notes, consent, timeline, panels, deals, next actions) render through UiKit's
`empty` partial. 0.6.1: the empty Tags and Custom fields lists say one sentence (UiKit `empty` message only), the
inline create card sits after the list section with the list page's bottom margin as the gap, and the Custom fields
subject switch is a secondary UiKit tab bar inside that card.

## Imports

0.4.0: the lists open the import in a **modal** from their page action **Import** (shown only to someone who may
import; its href is the import page, which stays the no-JS fallback). The modal is UiKit's `confirm_dialog` with its
anatomy at the wide size (0.4.1: a full-screen sheet on phones, the steps in its header); the steps below run inside it (file → mapping → preview → result), errors show in place, and
an expired session shows a reload notice instead of the login page. An unfinished import (still running after
`import.sync_rows`, waiting for a person, or stopped by a conflict) stays reachable: the result step and the conflict /
expired notices link its page, and the lists show the person a notice linking their unfinished imports
(`ImportServiceInterface::unfinished()`, the acting person's running imports in the tenant). The lists load `js/nowo-crm-import.js` themselves
(`asset(…, 'nowo_crm_kit')`; run `assets:install`). Wire protocol, for a host that drives the modal itself:

- request header `X-Nowo-Crm-Dialog: import` on the import routes ⇒ the step fragment (`import/dialog.html.twig`,
  response header `X-Nowo-Crm-Fragment: import-step`, `[data-part="steps"]` (0.4.1, the header's steps),
  `[data-part="body"]` and `[data-part="footer"]`) instead of the
  page; 422 / 409 answer the fragment with the errors;
- a step that would redirect answers 204 + `X-Nowo-Crm-Dialog-Location: <next step>`;
- nobody signed in ⇒ 401 `{"error": "session_expired", "reload": true}`; lock conflicts ⇒ 409 JSON with
  `CONFLICT_001` / `CONFLICT_002` and `X-Conflict-Code` ([CONCURRENCY.md](CONCURRENCY.md)).

1. **Upload** (`import`): a CSV (UTF-8, BOM stripped, `,` or `;`, header row, unique non-empty column names) or a vCard
   3.0 / 4.0 file (contacts only; `N`, `FN`, `EMAIL`, `TEL` (`CELL` ⇒ mobile), `TITLE`, `ORG`, `ADR`, first value of
   each). At most `import.max_rows` rows and `import.max_bytes` bytes. Cells are text; nothing is evaluated.
2. **Preview**: the first 20 rows checked against the detected mapping (field names and common aliases such as
   `e-mail`, `surname`, `zip`, `vat`), errors per row and, for contacts, the existing contact with the same e-mail.
   The mapping is editable: a core field, `custom.<key>`, `tags` (comma-separated names of **existing** tags) or, for
   contacts, `company` (affiliates to an existing active company with exactly that name, case-insensitive), or skip.
   0.2.0: `roles` (role keys separated by `,` or `;`, both types; added to the stored ones), and for contacts
   `purposes` (purpose keys of the affiliation to the named company, added to the stored ones) and `primary_contact`
   (`yes` / `no`, also `1`, `true`, `x` / empty, `0`, `false`: makes the contact the company's primary contact; a row
   that changes it needs `edit` on that company, else it is `invalid` with `error.forbidden`).
   Keys must equal configured keys exactly; an unknown key or an unreadable yes / no makes the row `invalid`.
3. **Confirm** with the duplicate policy: `skip` (a contact whose e-mail exists becomes `duplicate`) or `update` (the
   existing active contact is updated; a trashed one stays `duplicate`). Companies have no duplicate key: every valid
   row creates a company.
4. **Run**: the confirm request runs `import.sync_rows` rows in chunks of `import.chunk_rows`; a larger import shows
   "Continue" (`do=run`, the same amount again). A worker that stopped leaves the import `running`;
   `nowo:crm-kit:import:resume` takes over claims older than `import.stale_claim_seconds`; with nobody signed in it
   stops before a row that updates an existing contact or names a company, which waits for a person's "Continue". Rows end as `created`,
   `updated`, `duplicate`, `invalid` (with the first error key) or `limit` (plan limit reached). Each chunk first
   locks the existing contacts and the named companies of all its rows (contacts, then companies, each in id order),
   then settles the rows ([CONCURRENCY.md](CONCURRENCY.md#import)).

No Messenger handler ships in 0.1.0: imports always run in requests and in the resume command. **0.10.0**: an
optional one does, for every format ([Background runs](#background-runs-messenger)).

### Browser console

0.10.1 (REQ-ASSETS-005): `nowo-crm-import.js` logs one line when it loads, once per page even if a template loads it
twice, so you can tell which build a page runs (a stale `assets:install`, a CDN or the browser cache):

```
📦 [crm-kit/import] script loaded, build: 2026-11-24 08:55 UTC
```

The build time comes from the committed `build-info.json` (it changes only when the TypeScript sources or the lock
file change). Turn the line off with `<html data-nowo-console="quiet">` or `globalThis.NOWO_CONSOLE = 'quiet'` set
before the script runs. The script prints nothing else to the console.

## HubSpot import (0.10.0)

Opt-in: `import.hubspot.enabled: true` (needs a secret box and `symfony/http-client`;
[CONFIGURATION.md](CONFIGURATION.md#hubspot-import-0100)). It adds a third source to the import modal and page
("Import from HubSpot instead"). Slice H1 imports **companies, contacts, contact ↔ company associations, owners (as
record owners, matched by e-mail) and lists (as tags)**. Deals and pipelines come with H2 (0.11.0), OAuth with H3
(0.12.0). Nothing is ever written to HubSpot; there is no scheduled sync and no webhook.

### Credential and scopes

One credential per tenant, pasted by a CRM manager (`import` + `manage`): a HubSpot **service key** (HubSpot →
Development → Keys → Service keys; new accounts can no longer create private apps) **or a legacy private app token**.
Both are bearer tokens; the kit does not tell them apart by a prefix and refuses no format by its shape (only what an
HTTP header cannot carry: spaces, control characters, fewer than 8 or more than 4096 characters).

Tick only these read scopes. The **Endpoint** column is the call that needs the scope; associations need no scope of
their own.

| Scope | Needed from | Why | Endpoint |
| --- | --- | --- | --- |
| `crm.objects.companies.read` | H1 | Read companies | `GET /crm/v3/objects/companies`, `POST /crm/v3/objects/companies/search` (counts) |
| `crm.objects.contacts.read` | H1 | Read contacts and their company associations | `GET /crm/v3/objects/contacts`, `POST /crm/v4/associations/contacts/companies/batch/read` |
| `crm.objects.owners.read` | H1 | Owners and their e-mails, to set record owners | `GET /crm/v3/owners` |
| `crm.schemas.companies.read` | H1 | The company properties offered in the mapping step | `GET /crm/v3/properties/companies` |
| `crm.schemas.contacts.read` | H1 | The contact properties offered in the mapping step | `GET /crm/v3/properties/contacts` |
| `crm.lists.read` | H1, only to import lists | Lists and their members (→ tags) | `POST /crm/v3/lists/search`, `GET /crm/v3/lists/{id}/memberships` |
| `crm.objects.products.read` | 0.14.0, only to import products (`catalog.enabled`) | Products (→ catalogue) | `GET /crm/v3/objects/products`, `POST /crm/v3/objects/products/search` (counts) |
| `crm.objects.line_items.read` | 0.14.0, only to import line items (`catalog.enabled`) | Line items and their deal associations | `GET /crm/v3/objects/line_items?associations=deals`, `POST /crm/v3/objects/line_items/search` (counts) |
| `crm.objects.deals.read` | H2 | Deals | not called by H1 |
| `crm.schemas.deals.read` | H2 | Deal properties | not called by H1 |

0.12.0 (activities): no new scope. HubSpot's legacy v3 reference names `crm.objects.contacts.read` (already required)
for `GET /crm/v3/objects/{notes,calls,meetings,tasks}`; its date-versioned reference (`2026-09`) accepts any CRM read
scope, including the granular `crm.objects.notes.read`, `crm.objects.calls.read`, `crm.objects.meetings.read` and
`crm.objects.tasks.read`, which a credential may hold (they are read-only, so they are not refused). Checked on
2026-11-27.

Answers to the questions about the scopes. Source: HubSpot's developer documentation, read on 2026-11-23. Where
HubSpot does not state the scope of an endpoint, this table says so.

- **Required in H1:** the five scopes marked H1 above. `crm.lists.read` is needed only when an import reads lists;
  without it the start step offers no lists.
- **Schemas scopes:** they are needed. The mapping step reads the property list (Properties API), and HubSpot
  describes `crm.schemas.<object>.read` as the scope for "property settings". The checks below probe these
  endpoints directly, so a credential that can read properties passes whichever scope HubSpot actually checks.
- **Lists → tags:** this uses `crm.lists.read` ("View details about contact lists"). `crm.object_tags.read` is not in
  HubSpot's scope reference for these endpoints, and H1 does not need it.
- **Owner e-mails:** HubSpot's owners page says the response returns "each user's name, email, ID values".
  `crm.objects.owners.read` is the owners scope in the scope reference. The owners endpoint page does not show its
  scope requirement, so it does not say whether `settings.users.read` changes what is returned. H1 never asks for
  `settings.users.read`. An owner without an e-mail is simply not matched: the record keeps no owner on create, and
  its owner on update.
- **Deal pipelines and stages (H2):** HubSpot's pipelines page does not show the scope of `GET /crm/v3/pipelines/deals`
  (not verified). H2 will probe it the same way before the slice is built. Ticking `crm.objects.deals.read` and
  `crm.schemas.deals.read` now is harmless: they are read-only and H1 never calls a deal endpoint.
- **Sensitive data:** H1 never needs and never asks for the `.sensitive.read` or `.highly_sensitive.read` variants.
  Do not tick them (data minimisation). HubSpot answers 403 when a v3 request names a sensitive property without
  those scopes. So the mapping step never offers a property whose `dataSensitivity` is not `non_sensitive`, and the
  confirm refuses a mapping that names a property HubSpot does not offer.
- **Write scopes:** a credential that HubSpot reports with any non-read scope (anything not ending in `.read`, except
  `oauth`) is refused (Q-H2).

### How the credential is checked

Before anything is saved, outside any transaction, the same way for both kinds:

1. **Account.** `GET /account-info/v3/details` gives the account (portal) id. A 401 here means the credential is
   refused.
2. **Scopes, from HubSpot's own list when HubSpot knows the credential.**
   `POST /oauth/v2/private-apps/get/access-token-info` answers for a legacy private app token with its account and
   its scope list. That list must name the same account as step 1. Write scopes are refused, and missing H1 scopes
   are refused.
3. **Scopes, by probing, when HubSpot does not know the credential** (a service key). HubSpot documents no endpoint
   that lists a service key's scopes: they are shown only in HubSpot's UI. So each scope's endpoint is called once
   with the smallest request (`limit=1`), and a 403 counts as "scope missing". A missing H1 scope is refused.
   Probing cannot see write scopes, so the "read-only" rule (Q-H2) is enforced only where HubSpot lists the scopes.
   For a service key, the manager must tick read scopes only; the help text and this page say so. This is a known
   limit for the security audit.
4. A credential of **another account** than the connected one needs an explicit confirmation ("The key may belong to
   another HubSpot account"). An import that was running for the old account then fails with `hubspot_account_changed`.

Token checks are counted per tenant, valid or not (`import.hubspot.connect_rate_limit`, default 5 per 10 minutes).
Once that is exceeded the answer is 409 `crm_hubspot_rate_limited`. The HubSpot reads of the start and mapping pages
are counted per tenant as well (`import.hubspot.browse_rate_limit`, default 60 per 10 minutes, 0.10.1): beyond it the
page says to wait (`error.hubspot_browse_limited`) and HubSpot is not asked. The credential is sealed (see
[SECURITY.md](SECURITY.md#hubspot-credential)) and is shown only as `••••` + its last four characters, with the
account id, the label, the scopes and when it was checked.

### Steps and rules

`/crm/import/hubspot` shows the connection card: Start / Replace / Disconnect, or Connect. Then:

- **Start** (`/crm/import/hubspot/new`): pick objects (contacts bring their companies), lists (up to 50) and the
  duplicate policy. HubSpot's counts become the progress total.
- **Mapping** (`/crm/import/hubspot/{id}/mapping`): pick a CRM target for each property. The targets are the core
  fields, `custom.<key>`, the owner (`hubspot_owner_id`, matched by e-mail), and for companies a website built from
  the domain. Defaults are preselected; custom HubSpot properties default to skip. For each list, pick a tag: a new
  tag named after the list, an existing tag, or skip. Only the mapped properties are requested from HubSpot (data
  minimisation).
- **Run**: the same queue as CSV. A web request settles at most `import.hubspot.pages_per_request` pages. After that,
  "Continue", the resume command (`nowo:crm-kit:import:resume`, for example every minute from cron) or the
  background handler carry the run.

Each page is settled in one write unit ([CONCURRENCY.md](CONCURRENCY.md#hubspot-import-0100)). These rules apply to
every record:

- **Matching.** The HubSpot id first: a record imported earlier is updated, whatever the duplicate policy. A person
  erased under GDPR is skipped by re-runs of the same account (`error.record_erased`, a tombstone keeps the id; another
  account, a CSV import or a manual entry can still add the person). A trashed record is left alone. A
  merged record leads to its survivor. Then the duplicate key: contacts by e-mail, companies by a domain that exactly
  one active company has (several ⇒ `error.ambiguous_domain`). Under `update` such a record is updated and linked;
  under `skip` it is a `duplicate` and gets no link. Otherwise the record is created, under the plan limit.
- **An empty HubSpot value never clears a CRM value.** Associations and tags are only added. Too-long values make
  the row `invalid` (nothing is truncated). A country that is not an ISO 3166 alpha-2 code is left unset, with the
  row note `import.hubspot.country_unknown`. Lifecycle stages are not mapped in v1.
- **Rows** keep only the object kind and the HubSpot id: never a property value, never a response body.
- **Pauses.** HubSpot's answers pause the import with a reason (shown on the import page):
  - 429: the resume command and the handler wait out `Retry-After` up to `rate_limit.max_retry_after`, retrying
    `rate_limit.max_attempts` times. A web request never waits: it pauses until the given time. The daily limit
    pauses until the next UTC day.
  - 5xx or a timeout: the same backoff, then a pause of one minute.
  - 401: the connection becomes invalid; saving a new credential resumes the import.
  - 403: `hubspot_scope_missing`.
  - A redirect, an oversized or malformed body: `hubspot_bad_response`.
- **Failures.** A disconnect, an account change or more than `max_records` objects ends the import as `failed`, with
  the reason.
- **Permissions.** The person who confirms needs `import` and `edit`; unattended pages run as that person. When a person
  runs the pages ("Continue"), each existing record needs `edit` on it, each company of an affiliation `view` and each
  list member `edit`. Unattended under `security.resource_scoping`, a page that would write a record owned by someone
  else waits for a person (`hubspot_needs_person`); an unattended run never moves an owner (SECURITY).

`HubSpotConnectionServiceInterface` (`status()`, `connect()`, `disconnect()`) and `HubSpotImportServiceInterface`
(`lists()`, `start()`, `schema()`, `confirm()`) are public services. `ImportServiceInterface::run()`, `cancel()`,
`preview()` and `unfinished()` serve HubSpot imports unchanged. Events (after commit, ids only): `HubSpotConnected`
(account, replaced) and `HubSpotDisconnected`. Audit keys: `crm.hubspot.connected`, `.replaced`, `.disconnected`,
`.token_invalid` (counts only), `.import_started`, `.import_confirmed`, and the existing `crm.import.*`.

Optional host port `CrmActorEmailLookupInterface` (`actor_email_lookup`): the actors who may own records, keyed by
e-mail. Without it the kit filters `CrmActorDirectoryInterface::owners()` by `ActorProfile::$email`. Returned keys are
re-checked with `===` against the requested ones.

### Activities: notes, calls, meetings, tasks (0.12.0)

Beacon spec 254 FR-100 block A. The start step also offers **Activities** when the configuration imports them: notes,
calls and meetings with `activities.enabled`, tasks with `pipeline.enabled` too. No configuration key of its own, no new
table, no new scope. An import may read activities only: they attach to companies and contacts that an import of the
same HubSpot account made, now (the records are read first) or in an earlier run. A kind the configuration does not
import is refused at start (`error.hubspot_activities_off`); a kind switched off after the start is skipped at run
with one row `import.hubspot.activities_off` (or `import.hubspot.tasks_off`).

| HubSpot | CrmKit | Properties read (fixed, nothing else is asked for) |
| --- | --- | --- |
| note | a note (`NoteServiceInterface` model; written at HubSpot's time) | `hs_timestamp`, `hubspot_owner_id`, `hs_note_body` |
| call | a logged `call` activity | `hs_timestamp`, `hubspot_owner_id`, `hs_call_title`, `hs_call_body`, `hs_call_direction` (INBOUND / OUTBOUND), `hs_call_duration` (ms ⇒ minutes, rounded up, at most 1440) |
| meeting | a logged `meeting` activity (UTC; cancelled when HubSpot's outcome is `CANCELED`) | `hs_timestamp`, `hubspot_owner_id`, `hs_meeting_title`, `hs_meeting_body`, `hs_meeting_start_time`, `hs_meeting_end_time` (missing, before the start or more than 7 days later ⇒ 30 minutes), `hs_meeting_location` (text or an https link, else left out), `hs_meeting_outcome` |
| task | a next action on the built-in list (task type `crm`; never a host task), done when HubSpot's status is `COMPLETED` | `hs_timestamp` (due), `hubspot_owner_id`, `hs_task_subject`, `hs_task_status` |

Each page is one `GET /crm/v3/objects/{notes|calls|meetings|tasks}` with `associations=contacts,companies` (at most
25 items per page whatever `page_size`, so HTML bodies stay under `max_response_bytes`; at most 20 ids of each kind
per item used as records, every inline contact id checked against erased people; the association's own paging is not
followed), settled in one write unit like the records.

- **Where it lands.** The primary record is the first associated contact that has a live record of the same account,
  else the first company, that the run may write on (`edit` when a person runs the page; unattended under
  `security.resource_scoping`, ownerless or the confirming person's). A call or a meeting also shows on every other
  associated record the run may reach (subject rows; a meeting's contacts become its attendees, at most 50): `view`
  when a person runs the page, the owner rule unattended; the others are left out and counted as skipped. A note or a next action has one record: the other associations are
  counted as skipped. No associated record ⇒ row `invalid` with `import.hubspot.no_record`. Deals are not associated
  until the HubSpot deals import (H2) exists.
- **Content.** HTML bodies become plain text (scripts and styles dropped, block ends kept as line breaks, entities
  decoded, control and format characters removed), at most 10 000 characters with an ellipsis; titles are one line
  of at most 200 characters. Everything is shown escaped. A missing time ⇒ `activity_error.time`; an empty note body or
  task subject ⇒ `error.required`.
- **People.** The HubSpot owner becomes the author of a note or an activity and the assignee of a next action, by
  e-mail as for record owners (unmatched: none). A re-run changes an assignee only when a person runs the page.
- **Re-runs.** The HubSpot id is kept as an external reference (`object_type` `note`, `call`, `meeting`, `task`;
  `target_type` `note`, `engagement`, `next_action`), and a next action also carries the dedupe key
  `sha256("hubspot|<account>|task|<id>")`, so a re-run updates the same item and never creates a second one. An empty
  HubSpot value keeps the stored one, associations and attendees are only added, an item stays on its record, and a
  done next action is never reopened. HubSpot wins: a non-empty HubSpot value overwrites a CRM-side edit of an
  imported item. An item a person deleted is made again (its reference is kept). Trashed, erased and merged records are
  handled as for records (`error.record_trashed`, …). Timeline entries and per-item events are not written: the
  import's `ImportCompleted` event and `crm.import.completed` audit entry cover the run.
- **Permissions.** As for records: when no associated record is writable, the row is `error.forbidden` (a person runs
  the page) or the page waits for a person (`hubspot_needs_person`, unattended).
- **GDPR.** An item associated with an erased contact is never imported again, on any record (`error.record_erased`);
  erasing a contact also tombstones the references of its imported notes, activities and next actions. Imported
  notes and activities are personal data like logged ones: exported, erased with the contact and
  purged with the tenant's `timeline_years` (an old HubSpot call may be purged at the next `nowo:crm-kit:purge`).

### Background runs (Messenger)

With `import.messenger.enabled: true` (any format, needs `symfony/messenger` with a default bus), a confirmed import is
queued and "Continue" dispatches `Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImport` (import id and
tenant only) instead of running in the request. An import that waits for a person still runs in the request. Route the
message to an async transport:

```yaml
framework:
    messenger:
        transports:
            async: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            Nowo\CrmKitBundle\Infrastructure\Symfony\Messenger\RunCrmImport: async
```

The handler claims the import like the resume command and runs `import.messenger.units` chunks or pages. It then
dispatches the next message: at once when more is left, or with a `DelayStamp` until `resume_after` when HubSpot made
it wait. It never throws for a pause, so Messenger retries are not needed. Keep a failure transport for real errors.
A redelivered message finds the claim taken and stops. Without Messenger, keep the resume command in cron.

## The API (0.3.0)

The `Api\Operation` services and the `/crm/v1` JSON API are off by default. [API.md](API.md) covers:

- the principal, the grant and the order of checks;
- every operation and the duplicate check of creates;
- idempotency keys, base versions and the audit with the token name;
- sealed keyset cursors, untrusted text and the error codes;
- what is never exposed;
- that API company creates behave like the pages (a company the principal may not view is never a duplicate), and
  that every list, search, label and timeline hides records a `nowo_crm_kit.record_access_check` listener denies;
- the setup for a plain Symfony host and for an MCP host.

## Activities (0.11.0)

Opt in with `activities.enabled: true` ([CONFIGURATION.md](CONFIGURATION.md#activities-0110)) and create the three
tables (UPGRADING "To 0.11.0"). Everything below follows the CRM's gate: tenant, feature gate, actor, the permission on
the record (404 / 403), deny by default; every service is stateless (worker mode).

### Logging and the feed

```php
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\FeedKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\ActivityFeedInterface;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;
use Nowo\CrmKitBundle\Domain\Service\EngagementServiceInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\MeetingAttendee;
use Nowo\CrmKitBundle\Domain\Value\RecordId;
use Nowo\CrmKitBundle\Domain\Value\TimelineFilter;
use Nowo\CrmKitBundle\Domain\Value\TimelineWindow;

$id = $engagements->log(SubjectType::Contact, $contactId, new EngagementInput(
    ActivityKind::Call, new DateTimeImmutable('now'), 'Follow-up', 'Wants a demo', ActivityDirection::Out, 'connected', 12,
));
$engagements->log(SubjectType::Company, $companyId, new EngagementInput(
    ActivityKind::Meeting, $start, 'Quarterly review', endsAt: $end, timezone: 'Europe/Madrid',
    place: 'https://meet.example.test/q', attendees: [MeetingAttendee::member(new ActorRef('ana')), MeetingAttendee::contact(new RecordId($contactId))],
));
$engagements->edit($id, $input, $version);   // 409 crm_record_stale on an old version
$engagements->delete($id);

$page = $feed->feed(SubjectType::Company, $companyId, new TimelineFilter([FeedKind::Call, FeedKind::Meeting], new ActorRef('ana')), TimelineWindow::after($cursor, 30));
foreach ($page->items as $item) { /* $item->note, $item->engagement or $item->host */ }
$next = $page->next;   // the cursor of the next page, or null
```

- `edit` on the record to log; `manage` too to change or delete someone else's activity. Input errors come back per
  field (`InvalidInputException::$errors`: `occurred_at`, `ends_at`, `timezone`, `title`, `body`, `direction`,
  `outcome`, `duration`, `place`, `attendees`, `kind`).
- The feed's pages are read past activities the viewer may not view (up to five store pages per page); when they still
  hide more, the page ends early and "Show older" continues from the last row read, so older visible history is always
  reachable.
- Editing a meeting keeps its attendee contacts the editor may not view (the form does not show them).
- The GDPR export of a contact lists the activities logged on it in full and, for the meetings it attends on other
  records, only the meeting's title, time, place and record (not their notes).
- A contact's activity is associated, when it is logged, with the contact's companies and open deals (a company's with
  its open deals); it shows on their feeds too, but only to viewers who may view the contact (the primary record).
- Timeline entries `call`, `meeting`, `email`, `activity_edited`, `activity_deleted`; audit `crm.activity.logged`,
  `crm.activity.edited`, `crm.activity.deleted`; events `EngagementLogged`, `EngagementChanged`, `EngagementDeleted`
  (after the commit; `CrmKitEvents::ENGAGEMENT_*`).

### Activities written by jobs (0.15.0)

Server-side code without a session (a console command, a Messenger handler) logs calls and e-mails through
`EngagementJobLoggerInterface` (public service). Its tenant, actor and source key are **trusted input**: build them in
your code, never from a request.

```php
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;

$linker = new SystemActor('mail_linker', 'Mail linker');
$id = $jobs->logAs(
    new TenantRef($tenantId),
    ActivityActor::person(new ActorRef($ownerId), via: $linker),     // or ActivityActor::system($linker)
    SubjectType::Contact, $contactId,
    new EngagementInput(ActivityKind::Email, $receivedAt, $subject, $excerpt, ActivityDirection::In, visibility: ActivityVisibility::OwnerOnly),
    // 85 characters: a short namespace, 16 hex of the mailbox hash, 64 hex of SHA-256 (at most 128 in all).
    new ActivitySourceKey('mbx:' . substr(hash('sha256', $mailboxId), 0, 16) . ':' . hash('sha256', $internetMessageId)),
);
$mailbox = ActivitySourceMatch::prefix('mbx:' . substr(hash('sha256', $mailboxId), 0, 16) . ':');   // ends with ':'
$jobs->updateVisibility(new TenantRef($tenantId), $mailbox, ActivityVisibility::SubjectShared, $linker, author: new ActorRef($ownerId));
$jobs->removeBySource(new TenantRef($tenantId), ActivitySourceMatch::keys([new ActivitySourceKey($key)]), $linker, author: new ActorRef($ownerId));
```

- **Person actor**: needs `edit` on the record, asked through `CrmActorAccessCheckerInterface::isGrantedTo($actor, …)`.
  **(0.16.1)** The checker asked is, in this order: the service of `security.actor_access_checker`; the
  `security.access_checker` service when it implements `CrmActorAccessCheckerInterface`; the application access
  checker (`CrmAccessCheckerInterface`, for example a decorator of `nowo_crm_kit.default.access_checker`) when it
  implements it. When none does, every job write as a person is refused with `AccessDeniedException` (deny by
  default). The activity's author is the person; with `via` the timeline reads "… via
  Mail linker" and the audit origin is `job` / `mail_linker` / `Mail linker`.
- **System actor**: no permission check (like the batch lookups); stored as `system:<key>` with its label, shown as
  "Mail linker (automatic)" and never as a person or a link. Such an activity is someone else's for everybody: changing
  or deleting it from the pages needs `manage`. A system actor cannot log a non-`shared` activity.
- The tenant passes the feature gate; the record must be in it (404 otherwise); merged / trashed records answer 409.
  Calls and e-mails only (`kind` error for a meeting).
- **Idempotency**: with a source key, the same key on the same primary record returns the activity already logged
  (nothing written, its visibility kept). One message may land on several records with the same key.
- **Company fan-out (0.16.1)**: a contact's activity also shows on the contact's companies. Log one message once per
  matching contact with the same source key: a company where an activity with the same key, author and visibility
  already shows (as its primary record or fanned out from another contact) gets no second row, so the company feed
  shows the message once while each contact keeps its own activity. Another author or visibility keeps its own row
  (each viewer sees what they saw before); `removeBySource()` removes every row of the key. The company keeps showing
  the message for as long as one twin is left: when the activity it shows through is deleted, re-scoped by its author
  (`edit()` with another visibility) or goes with its contact (purge, erasure), a twin with the same key, author and
  former visibility, logged on a contact still in the company, shows there instead (same unit, company locked); an
  activity re-scoped into a visibility a twin already shows with leaves the company and stays on its contact. With
  `security.resource_scoping`, the feed shows a company row only to the viewers of its primary record (the contact),
  so the dedupe and a hand-off keep the message on the company per author and visibility, but change which viewers
  see it there: after a hand-off from Ada's activity to Bea's, viewers who may see Bea (and so already saw the
  message on her) see it on the company, viewers who may see only Ada no longer do (audit ZET-v-I2).
- **Source keys**: 1–128 characters of `[A-Za-z0-9._:-]`. Recommended: `<namespace>:<source hash, 16–32 hex>:<item
  hash, 64 hex>` (SHA-256), so one source (a mailbox) is addressed by its `<namespace>:<source hash>:` prefix.
- **Idempotency race**: should two writers store the same key on the same record at once (the record lock normally
  serialises them), the second gets `ConcurrencyConflict` (nothing committed; 409 `CONFLICT_001` with Retry-After at
  an HTTP edge); retrying returns the activity.
- **Bulk calls**: a prefix ending with `:` (at least 4 characters; one whole segment, so `mbx:12:` never matches
  `mbx:123:…`) or 1–500 keys, in one tenant and, with `author:`, of that person only (pass the mailbox owner for a
  per-mailbox call: two mailboxes never share rows), compared exactly. In batches of 200 rows read (one write unit
  each; a lock conflict is replayed, then reported, the committed batches stay); they return how many rows changed.
  `removeBySource()` deletes for good (with the association rows and an `activity_deleted` timeline entry on the
  primary record). `updateVisibility()` changes only rows whose author is a person: a missing, anonymised or system
  author is skipped and counted (`skipped` in the audit), so a private row is never re-shared. Audit `crm.activity.removed` / `crm.activity.visibility_changed` per batch, with counts only.

### Private activities (0.15.0)

`EngagementInput::$visibility` (calls and e-mails; meetings are always shared) is one of:

| Value | The author person | Everyone else who may view the record |
|---|---|---|
| `shared` (default) | everything | everything |
| `subject_shared` | everything | the title (subject); never the body / excerpt or a link |
| `owner_only` | everything | a neutral row "E-mail received (private)" (`activity_log.private.<kind>_<direction>`) |

- The rule is the same on every read the bundle has: the activity feed (`EngagementView::$redacted`), the record
  timeline (which never carries titles), SearchKit's activity group (an `owner_only` title matches only for its author;
  bodies are never searched), the edit dialog and `edit()` (403 for anyone but the author on a non-`shared` row; only
  the author may change the visibility), a contact's GDPR export (hidden fields are null). Neutral rows still count in
  counts and filters. Events and audit entries carry ids and kinds, never titles or bodies.
- Override the neutral texts with your own translations of `activity_log.private.email_in`, `email_out`, `call_in`,
  `call_out` (domain `NowoCrmKitBundle`).
- An activity whose author was anonymised (or a system actor) reveals to nobody: it stays neutral for everyone.
  Anonymising the author (`anonymiseActor()`) also empties the title, body and place of their non-`shared` activities:
  the neutral rows and their counts stay.

### Pinned notes and @mentions

`PinnedNotesInterface::pin($noteId, true, $version)` pins a note (`edit` on the record); with `activities.max_pinned`
(default 1) the oldest pinned notes beyond the limit are unpinned in the same write (`NotePinned`).

With MilkdownEditor (>= 1.19) installed, the note field of the 360° page is MilkdownEditor's, with
`suggestions['@']` = `GET <crm>/{companies|contacts}/{id}/mentions?q=` (`[{id: <handle>, label: <name>}]`, at most 10)
and `user_title_url` = `.../mentions/names?handles=a,b` (`mention_display: name`). Candidates are the tenant's members
(`CrmActorDirectoryInterface::owners()`) whose name contains the query, or whose e-mail is exactly the query (no part of
an address is ever matched), and who may view the record (`CrmRecordAudienceInterface`, see CONFIGURATION). Both
endpoints count against a per-person limit (`activities.mentions.rate_limit`, 429 with `Retry-After` beyond it). A
handle is `u` + 24 hexadecimal characters of an HMAC (kernel secret, tenant, actor): the note's text never holds an id
or an address, and the page shows `@Name`. **Rotating `kernel.secret` changes every handle:** mentions written before
show as the raw `@u…` text and notify nobody again (there is no migration). When a member's account is anonymised
(`anonymiseActor()`), their handles in note text become `@anonymised`.

When a note is saved, the members newly mentioned in it (not the author, at most `mentions.max_per_note`, re-checked
inside the write) are announced after the commit (`NoteMentioned`) and handed to `CrmNotifierInterface`. With
NotifyKit (>= 0.3) installed the bridge sends a personal notification of type `crm.mention` (category `crm`, title
`notify.mention.title` of the `NowoCrmKitBundle` domain: "‹actor› mentioned you in a CRM note") with the record page
as its URL, no params and the mentioned people as `involved`. It never carries the record's name or the note's text;
opening it runs the page's own access check.

### Host activity source

```php
use Nowo\CrmKitBundle\Domain\Port\CrmHostActivitySourceInterface;
use Nowo\CrmKitBundle\Domain\Value\HostActivityItem;

final class TasksOnTheFeed implements CrmHostActivitySourceInterface
{
    public function items(TenantRef $tenant, ActorRef $viewer, SubjectRef $subject, TimelineWindow $window): array
    {
        // Only what $viewer may see, of this record, newest first, before $window->before (at most $window->limit).
        return [new HostActivityItem($subject, 'task-42', 'Send the contract', $doneAt, '/tasks/42', new ActorRef('ana'), 'tabler:checkbox')];
    }
}
```

`activities.host_source: App\Crm\TasksOnTheFeed`. The kit drops any item of another record, outside the page or of
another person when the feed is filtered; titles are printed escaped, URLs linked only when local or https.

### Meetings: TaskBoard's calendar and .ics

With TaskBoard (>= 2.24) installed and `activities.taskboard_calendar` (default), the source `crm-meetings` puts on
a board's calendar the meetings the signed-in person logged or attends (not cancelled) on records they may view,
read-only, linked to the record's feed. It runs the CRM's own gate for the session; a board whose tenant key is not
the CRM's tenant gets nothing (a board without tenancy gets the CRM tenant's meetings).

Every meeting has "Add to calendar (.ics)": `GET <crm>/activities/{id}/meeting.ics` (`view` on its record),
`METHOD:PUBLISH`, UID `<id>@<host>`, a SEQUENCE that moves when its time, place, title or cancellation changes,
`STATUS:CANCELLED` once cancelled, no notes and no addresses. The UID's host and the `URL` come from the request's
host when it is a plain host name (`[a-z0-9.-]`), else `crm.invalid` and no `URL`: set `framework.trusted_hosts`. Invites by e-mail (`METHOD:REQUEST` / `CANCEL`) wait for
MailKit's invite part (MailKit 2.3, follow-up).

## E-mail templates and Write e-mail (0.13.0)

Opt in with `templates.enabled: true` next to `activities.enabled: true`, install MailKit **>= 2.8** with its stored
templates on, point MailKit's permission port at the CRM's ([CONFIGURATION.md](CONFIGURATION.md#e-mail-templates-0130))
and create the table (UPGRADING "To 0.13.0"). The templates and snippets are MailKit's rows; the CRM adds the
`contact.*`, `company.*`, `deal.*` and `me.*` placeholders, a consent purpose per template and *Write e-mail*.

### Templates and their consent purpose

```php
use Nowo\CrmKitBundle\Domain\Enum\EmailTemplateKind;
use Nowo\CrmKitBundle\Domain\Service\EmailTemplateInput;
use Nowo\CrmKitBundle\Domain\Service\EmailTemplatesInterface;

// Personal (false) or the organisation's (true, needs manage); purpose null = a service message.
$id = $templates->create(new EmailTemplateInput(EmailTemplateKind::Template, true, 'offer', 'Spring offer', 'en',
    'An offer for {{ company.name }}', "Hello {{ contact.first_name }},\n…\n{{ me.name }}", 'marketing_email'));
$templates->create(new EmailTemplateInput(EmailTemplateKind::Snippet, false, 'signature', 'Signature', 'en', '', "--\n{{ me.name }}"));

$rows = $templates->list();                      // EmailTemplateView: personal first, then shared
$one  = $templates->get($id);                    // with its text; $one->purpose, $one->classified, $one->manageable
$templates->update($id, $input, $one->version);  // 409 crm_record_stale on an old version; kind and scope never change
$templates->delete($id, $one->version);          // its classification goes with MailKit's TemplateDeletedEvent

$text = $templates->compose($id, $contactId, $dealId);   // ComposedText: subject, text, unresolved placeholders
```

- Every call acts as the session's CRM tenant and person (`edit` tenant-wide); MailKit's permission port decides
  personal / shared (`manage` for the organisation's rows with `nowo_crm_kit.template_permission`). A row the person
  may not see is 404, a shared row without `manage` 403. Input errors per field (`key`, `locale`, `name`, `subject`,
  `text`, `purpose`, `shared`, `kind`; `template_error.*` messages).
- The CRM's form edits the **text** body only: saving there replaces an HTML body written elsewhere (the edit form says
  so). Placeholders are text: MailKit refuses them in links and images.
- **Consent classification.** A template saved through the CRM is always classified: a `gdpr.purposes` key (a
  commercial template: the recipient must have granted that purpose) or a service message (`null`). A template written
  elsewhere (MailKit's API) is **unclassified** until a person who may manage it saves it in the CRM: it is not offered
  in *Write e-mail* and cannot be sent (deny by default). Snippets have no classification.
- Audit entries `crm.template.created`, `crm.template.saved` (with the purpose), `crm.template.deleted`.

### Placeholders

`{{ namespace.name }}` is replaced by MailKit's closed registry (pure substitution, never Twig, never re-expanded); a
placeholder without a value the person may see stays as its literal text and is listed in `unresolved` (*Write
e-mail* shows the list). The providers resolve only for the exact CRM tenant and person of the call, through the CRM's
readers (tenant, `view` and the host's `record_access_check` decisions):

| Namespace | Subject | Names |
| --- | --- | --- |
| `contact` | the contact written to | `first_name`, `last_name`, `full_name`, `email`, `phone`, `mobile`, `job_title`, `street`, `postal_code`, `city`, `region`, `country`, `owner_name` |
| `company` | the contact's primary company | `name`, `legal_name`, `tax_id`, `website`, `industry`, `email`, `phone`, `street`, `postal_code`, `city`, `region`, `country`, `owner_name` |
| `deal` | the deal picked in *Write e-mail* (`pipeline.enabled`) | `title`, `amount` (only with `amounts_view`), `expected_close`, `owner_name` |
| `me` | the person writing | `name`, `email` (when the actor directory shares it) |

Only active records resolve; custom fields are not offered. The labels of `PlaceholderDefinition` are
`NowoCrmKitBundle` translation keys. MailKit ships no provider: these four own their namespaces.

### Write e-mail

On a contact's 360° page "Write e-mail" (`edit` on the contact) opens its form on demand in the activity dialog
(`GET|POST <crm>/contacts/{id}/write-email`; a plain page without JavaScript):

- **Insert template** renders the chosen template for the contact (and the chosen deal) on the server and fills the
  subject and the text; **Insert snippet** appends a snippet. Only classified templates and the snippets the person may
  use are offered. Inserting the same template again does nothing. Pressing Enter in a field neither sends nor
  inserts: the form's first, visually hidden button only shows the form again.
- **Send** goes through `MailComposerInterface::send(MailDraft)`:

```php
use Nowo\CrmKitBundle\Domain\Service\MailComposerInterface;
use Nowo\CrmKitBundle\Domain\Service\MailDraft;

$outcome = $composer->send(new MailDraft($contactId, $subject, $text, $insertedTemplateId, MailDraft::newKey()));
$outcome->engagementId;   // the email activity, or null when the mail went out but logging it failed
```

  1. one write unit with the contact locked `FOR UPDATE`: `edit` on it, an active contact with an e-mail address
     (`to` error otherwise), the inserted template's consent purpose granted by the contact (the latest decision for
     that purpose; `template` error otherwise — an unclassified template is refused too), the per-person limit
     (`templates.send_rate_limit`, `RateLimitedException`), the send key claimed once (`crm_mail_already_sent` for a
     second submission of the same form) and the audit entry `crm.mail.claimed`;
  2. the message through `CrmMailSenderInterface`, **outside** any transaction (a deadlock replay never sends twice);
     a failure releases the key and answers `mail_error.not_sent`, nothing is logged;
  3. an `email` activity (direction out, the subject as title, the first 500 characters of the text as excerpt) on
     the contact, shown on its companies and open deals (A-1 fan-out); then `CrmMailSent` (`CrmKitEvents::MAIL_SENT`:
     contact, activity, template and purpose ids; no address or text).
- A message without a template is a service message (no consent needed). The template that applies is the one last
  inserted, not the picker's current value.
- The default sender sends plain text with Symfony Mailer (MailKit decorates it: From and Reply-To from its settings
  when missing, the sent-mail log with the tenant's tag `$mail->logTag`, the template key, or `crm` without one, as
  the tracking template id). Reply-To is the person's e-mail when the actor directory shares it. To send from the
  person's own mailbox, implement `CrmMailSenderInterface` and set `templates.mail_sender`. A host sender that sends
  through Symfony Mailer must call `MailHeaders::tag($email, $mail->logTag)`: the contact's export and erasure only
  find tagged rows of MailKit's sent-mail log.

## Quotes (0.16.0)

With `quotes.enabled` (see CONFIGURATION "Quotes"), a deal page shows a **Quotes** section.

### Make, edit, send

1. *New quote* copies the deal's line items as they are now (name, SKU, quantity, unit price, discount, tax rate,
   period) with each line's net, tax and gross, and the totals; title, validity date and terms are editable while the
   quote is a draft. *Copy line items again* refreshes the draft from the deal.
2. *Send* (`quotes_send`) asks for the recipient (default: the deal contact's e-mail), name, subject and message
   (translated defaults) and the PDF language. The quote gets its number (`Q000001` by default), the PDF is rendered,
   stored with its SHA-256 and mailed with a personal link. The quote page then offers the PDF sent, *Send again* (a new
   link; the older one stops) and *Make a new version* (a draft with the same number; sending it replaces the older
   version, whose link stops).
3. The customer opens the link without signing in, reads the quote, downloads the PDF and accepts (types their name and
   ticks the box) or rejects (optional reason). Accepted: the deal moves to its won stage and the deal's other open
   quotes are replaced. Rejected: the deal moves to lost (`quotes.lost_reason`, the reason as note) when no other sent
   quote of the deal is open. The answer and its evidence show on the quote page for those who may edit the deal.

### In code

```php
use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Application\Quote\QuoteService;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;

$id      = $quotes->create($dealId, new QuoteInput('Annual plan'));
$outcome = $quotes->send($id, new QuoteSendInput(new EmailAddress('buyer@example.com'), 'Ada', locale: 'es'));
// $outcome->number, $outcome->documentHash, $outcome->mailed
```

`QuoteReader::quotes($dealId)`, `quote($id)` (a `QuoteDetail`) and `pdf($id, $locale)` read them.

### Series, number formats and evidence retention per organisation

```php
use Nowo\CrmKitBundle\Domain\Port\CrmQuoteSettingsProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\QuoteSeries;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

final class OrganisationQuoteSettings implements CrmQuoteSettingsProviderInterface
{
    public function seriesFor(TenantRef $tenant): array
    {
        return [new QuoteSeries('main', 'Quotes', 'P-{YYYY}-{NUM:4}'), new QuoteSeries('export', 'Export', 'X{YY}{MM}-{NUM:3}')];
    }

    public function defaultSeriesKey(TenantRef $tenant): ?string
    {
        return 'main';
    }

    public function evidenceRetentionDaysFor(TenantRef $tenant): ?int
    {
        return 1825; // null: quotes.answer_evidence_retention_days
    }
}
```

Each series counts on its own; `P-{YYYY}-{NUM:4}` restarts every year, `{YYYY}{MM}` every month, and a changed format
starts a new counter without ever reusing a number. Check an organisation's format with
`CrmQuoteNumberFormatValidator::validate($format)` (violation keys, empty = valid). With several series the new and
edit dialogs show a series picker; the API takes `series_key`.

### Totals by series

```php
use Nowo\CrmKitBundle\Domain\Service\CrmQuoteTotalsBySeriesInterface;
use Nowo\CrmKitBundle\Domain\Service\QuoteTotalsQuery;
use Nowo\CrmKitBundle\Domain\Value\DateImmutable;

$rows = $totals->totals($tenant, new QuoteTotalsQuery(new DateImmutable('2026-01-01'), new DateImmutable('2026-12-31')));
// QuoteSeriesTotals: seriesKey, seriesLabel, count, perCurrency (currency, net, tax, total; empty without amounts_view)
```

### Public routes

```yaml
# config/routes/crm_public.yaml (outside the CRM's access control)
crm_public:
    resource: .
    type: nowo_crm_kit_public
```

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/quote/, roles: PUBLIC_ACCESS }
```

### Behind a proxy, links and old browsers

- **Proxies.** The public page's rate limit counts per client IP (IPv6 per /64). Behind a reverse proxy or CDN set
  `framework.trusted_proxies` (and `trusted_headers`), or every customer shares one window.
- **Link origin.** Set `quotes.public_base_url` (e.g. `https://crm.example.com`) so the e-mailed link never depends on
  the request's `Host`; otherwise set `framework.trusted_hosts`, and `framework.router.default_uri` for quotes sent from
  the console or a Messenger worker (else the link reads `http://localhost`).
- **Old browsers.** The stateless CSRF check relies on `Sec-Fetch-Site` (all current browsers send it). The page sends
  `Referrer-Policy: no-referrer`, so a browser without `Sec-Fetch-Site` sends neither a usable `Origin` nor a `Referer`:
  its answer is refused (422) and the customer answers from a current browser or replies by e-mail.

### A brand per organisation

```php
use Nowo\CrmKitBundle\Domain\Port\CrmBrandProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmBrand;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

final class OrganisationBrand implements CrmBrandProviderInterface
{
    public function brandOf(TenantRef $tenant): CrmBrand
    {
        return new CrmBrand('Acme Ltd', 'data:image/png;base64,…', '#0b5394', '#111111');
    }
}
```

## Forecast and goals (0.17.0)

With `forecast.enabled` (needs `pipeline.enabled`; see CONFIGURATION "Forecast, goals and teams") the CRM gains the
*Forecast* and *Goals* tabs. Contract: [design/PHASE_G_FORECAST_GOALS.md](design/PHASE_G_FORECAST_GOALS.md).

### Forecast categories and overrides

Every open deal has an **effective category**: `pipeline`, `best_case`, `commit` or `omitted`; won deals are `closed`;
lost and trashed deals are not in the forecast.

| Deal | Effective category | Source |
| --- | --- | --- |
| won | `closed` | outcome (never overridable) |
| open, with an override | the override | override |
| open, its stage mapped | the stage's category | stage |
| open, stage not mapped | `pipeline` | stage |

- **Stage mapping** (`manage`): *Funnels → Forecast categories* (`/<ui.admin_segment>/funnels/{id}/forecast`, default `/admin/…`) sets one category per
  open stage (never `closed`; won and lost stages have none). Audited `crm.forecast.stage_mapped`; not written to any
  deal's history.
- **Override** (`edit` on the deal and one of: the deal's owner; a manager of the owner's teams with
  `forecast_view_team`; `manage`): the deal page's *Forecast* row offers *Change* (dialog: category, reason) and
  *History*. Clearing the override goes back to the stage's category. A reason is optional unless the tenant setting
  *Reason required* is on. Every set or clear writes one history row (from / to, effective before / after, author,
  reason, `via` web / api / mcp / import / system, the API token id, the deal's month); setting the same category with
  the same reason again writes nothing.
- **Refused**: a won, lost or trashed deal (`crm_forecast_not_open`, API `CRM_014`); `closed` as a target; a deal whose
  period of any kind is closed (`crm_forecast_period_closed`, API `CRM_015`); a stale version (`crm_forecast_stale`).
- **Won or lost**: the stage move drops the override and writes a `system` history row in the same write unit; a
  reopened deal starts from its stage's category.
- **Who reads a deal's category, history and reasons (R-1)**: the deal's owner, a manager of the owner's teams with
  `forecast_view_team`, and people with `forecast_view`. Anyone else who may view the deal sees "from stage" only;
  `ForecastReaderInterface::dealForecast()` answers a restricted view and `history()` refuses (403).

### The forecast page and period close

`/forecast` shows one period (month, quarter or fiscal year of the tenant's calendar, with previous / next), a scope
(*Me*, *My teams*, *Everyone* with `forecast_view`), a funnel and a currency, and per rep and team: closed, commit,
best case, pipeline, weighted value, the goal, attainment and gap. Figures are per currency (never converted or summed
across currencies); weighted values use `amount × (deal probability, else stage probability, else 0) / 100`. Open
deals belong to the period of their expected close date, won deals to the period of their close instant in the
tenant's time zone; the page counts open deals without a close date and open deals with a past close date. The header
names the time zone and the fiscal start in use. A cell links to its drill-down list (`/forecast/deals`), which lists
only the deals the viewer may view (hidden ones are counted).

**(0.23.0)** *Forecast* and *Goals* share the period picker (`@NowoCrmKit/forecast/_period.html.twig`): the arrows, the
period in the person's language and *Current period* while another one shows. The scopes are links with UiKit's segmented
look. Zeros are muted and a cell without deals has no link. A cell opens exactly the deals it counts: same period, line,
funnel and currency, plus those without an amount, which count in every currency. In a closed period the figures are the
snapshot's and the list is live, so they can differ after later changes. Both pages need the bundle's stylesheet
(`asset('css/nowo-crm-kit.css', 'nowo_crm_kit')`). Amounts follow the person's language: with `ext-intl`, its own format
(`€1,234.50`, `1.234,50 €`); without it, for a language its ICU has no data for, or for an amount of more than 15 digits,
`1 234,50 EUR`. Both write the currency's number of decimals and never round. Exports, the API and MCP keep their format.
Where the names of the filters go is the host's choice (`nowo_ui_kit.theme.pages.list.filters.names`), here as in every
list of the bundle.

**Period close** (`goals_manage` **and** `forecast_view`; only a period that has ended in the tenant's zone): freezes
every rep, team (the directory's membership at that moment, with the team's name as `label` and its `member_count`)
and tenant line per currency in `crm_forecast_snapshot`, and freezes every goal of the period (`final_attained`).
While closed, the page shows the snapshot ("Closed on … by …"), overrides of its deals and edits of its goals are
refused. **Reopen** (same permissions, version checked) unfreezes the goals; the next close replaces the snapshot.
`nowo:crm-kit:forecast:close-due` (daily, with `forecast.auto_close_after_days`) closes ended periods as the system.

### Goals

A goal is a metric, an assignee (a rep or a team), a period, a target, an optional funnel (deal metrics) and an
optional name; one per metric, assignee, period, funnel and currency. Goals are created, edited and deleted with
`goals_manage` (`/goals`, dialogs on demand).

| Metric | Counts in the period (tenant's zone) | Attributed to |
| --- | --- | --- |
| `won_amount` | sum of won deals' amounts in the goal's currency (other currencies counted apart as "not counted") | the deal's owner |
| `deals_created` | deals created, not trashed | the deal's owner |
| `activities_logged` | calls, meetings not cancelled and e-mails logged by hand (no `source_key`); needs `activities.enabled` | the activity's author |
| `tickets_closed` | reserved until the tickets of block D-1 | — |

A team goal counts the deals of the team's **current** members (a rep in two teams counts for both; the tenant total
once). Progress shows attainment and, while the period runs, the pace (ahead / on track / behind, ±5 %). A team goal
whose team the directory no longer returns reads "team no longer exists", is never counted and can only be deleted.
Reading goals follows the forecast lines: own goals with `view`, the managed teams' with `forecast_view_team` and the
manager role, everyone's with `forecast_view`. `goals_manage` alone sets targets but shows no progress outside the
person's own line.

### In code

```php
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeFilter;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Enum\PeriodKind;
use Nowo\CrmKitBundle\Domain\Service\ForecastQuery;
use Nowo\CrmKitBundle\Domain\Service\GoalInput;

$view = $forecastReader->forecast(new ForecastQuery(PeriodKind::Quarter, scope: ForecastScopeFilter::MyTeams));
$deal = $forecastService->override($dealId, ForecastCategory::Commit, 'Signed PO expected', $expectedVersion);
$goal = $goalService->create(new GoalInput(GoalMetric::WonAmount, 'actor', 'ana', PeriodKind::Quarter, '2027-Q1', 5_000_000, 'EUR'));
```

`ForecastReaderInterface` (`forecast()`, `deals()`, `dealForecast()`, `history()`), `ForecastServiceInterface`
(`override()`, `mapStage()`, `closePeriod()`, `reopenPeriod()`, `settings()`, `updateSettings()`),
`GoalReaderInterface` (`goals()`, `goal()`), `GoalServiceInterface` (`create()`, `update()`, `delete()`) and
`CrmTeamReaderInterface` (`teams()`, `myTeams()`) act for the session's actor; each resolves tenant, feature gate,
actor and permission first (a deal, goal or period of another tenant is a 404). Money targets are in minor units.
Events after commit: `ForecastCategoryChanged`, `ForecastPeriodClosed`, `ForecastPeriodReopened`, `GoalCreated`,
`GoalUpdated`, `GoalDeleted`; audit keys `crm.forecast.*` and `crm.goal.*` (ids, kinds and counts only).

### Permissions

Checks run in the order tenant → feature gate and `forecast.enabled` → actor → `view` → the action's permission (403);
a hidden, trashed or foreign deal, goal or period is a 404. "Manager of X" means `TeamRole::Manager` in a team of the
directory that X belongs to.

| Action | Permission |
| --- | --- |
| Forecast page, own line (deals the person owns), own goals | `view` |
| Lines, totals and goals of the members of teams one manages | `forecast_view_team` **and** `TeamRole::Manager` in that team |
| Every line, team, the tenant total, unassigned deals | `forecast_view` |
| Own teams' team goals and totals as an aggregate (no teammates' lines) | `view`, only for teams of at least `teams.member_aggregates_min_size` members (default 3; 0 = never); no drill-down |
| Amounts (sums, weighted values, money targets, attained values, gaps) | additionally `amounts_view` (else counts and percentages) |
| Drill-down list of a cell | the line's rule **and** `view` on each deal |
| Override or clear a deal's category | `edit` on the deal **and** one of: owner; manager of the owner with `forecast_view_team`; `manage` |
| A deal's category, history and reasons (R-1) | `view` on the deal **and** one of: owner; manager of the owner with `forecast_view_team`; `forecast_view` |
| Stage → category mapping, forecast settings | `manage` |
| Create, edit, delete goals | `goals_manage` |
| Close, reopen a period | `goals_manage` **and** `forecast_view` |
| HubSpot teams import | `import`; creating teams through the provisioner also `manage` |
| Report types (built for the subscription's owner) | the explicit-actor port with `View`, `ForecastView`, `ForecastViewTeam`, `AmountsView` |

- **R-1.** The deal forecast read rule above also applies to the API (`deal.forecast.get` answers `category: null,
  restricted: true`; `deal.forecast.history` 403) and MCP.
- **R-2.** Team aggregates shown to plain members are never drill-down links; `forecast.deals` and `/forecast/deals`
  with a team scope refuse them (403).
- **R-3.** The minimum size also applies to the team lines of a closed period's snapshot (the member count frozen at
  close). It cannot stop differencing across overlapping teams or across periods (SECURITY "Forecast and goals").
- **Team managers.** The directory role alone grants nothing: a manager without `forecast_view_team` sees and
  overrides like a plain member.
- **Sales manager grant (R-6).** Grant `goals_manage`, `forecast_view` and usually `amounts_view` together (Beacon's
  *Sales manager*); inside it `forecast_view_team` is redundant (`forecast_view` covers every line), so it matters only
  for team managers who are not sales managers.
- **Fail closed (B-1).** The three permissions come from `CrmKitForecastAccessCheckerInterface` on the area checker
  (`canViewForecast()`, `canViewTeamForecast()`, `canManageGoals()`, always with the tenant key; answer `false` for a
  null one, R-4). A checker without it answers `false`, unless `security.forecast_fallback: manage`.

```php
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitForecastAccessCheckerInterface;

final class CrmAreaAccess implements CrmKitAccessCheckerInterface, CrmKitForecastAccessCheckerInterface
{
    // … the CrmKitAccessCheckerInterface methods …

    public function canViewForecast(?object $user, ?string $tenantKey = null): bool
    {
        return $tenantKey !== null && $this->grants($user, $tenantKey, 'crm.forecast.view');
    }

    public function canViewTeamForecast(?object $user, ?string $tenantKey = null): bool
    {
        return $tenantKey !== null && $this->grants($user, $tenantKey, 'crm.forecast.view_team');
    }

    public function canManageGoals(?object $user, ?string $tenantKey = null): bool
    {
        return $tenantKey !== null && $this->grants($user, $tenantKey, 'crm.goals.manage');
    }
}
```

### Teams: the directory and its rules

`teams.directory` names your `Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface`:

```php
public function teams(TenantRef $tenant): array;                         // list<CrmTeam>, sorted by name, ≤ 500
public function teamsOf(TenantRef $tenant, ActorRef $actor): array;      // list<TeamMembership> (team + role)
public function membersOf(TenantRef $tenant, array $teams): array;       // ≤ 100 refs ⇒ array<string, list<TeamMember>>
public function teamsByRefs(TenantRef $tenant, array $teams): array;     // ≤ 100 refs ⇒ array<string, CrmTeam>
```

Rules (the kit checks what it can):

- **Tenant-scoped.** Never return another tenant's team or member. Keys of `membersOf()` / `teamsByRefs()` are the
  requested team ids **byte for byte**; a foreign or unknown ref is left out (never an exception). The kit re-checks
  every returned ref with `===` against the requested ones and drops the rest.
- **Fresh per call.** The kit asks at most once per page or report build (in chunks of 100 refs) and keeps the answer
  in a local variable, never in a service property. Cache on your side if you need to (with invalidation); the kit
  never assumes it.
- **Limits.** More than 500 teams: the first 500 are used and a warning is logged; more than 1 000 members per team:
  the first 1 000 and a warning.
- **Members.** Leave inactive members out (a removed member stops counting for the team). Roles are
  `TeamRole::Manager` or `TeamRole::Member`. Only ids, names and roles cross the port: no e-mail addresses (display
  names come from `CrmActorProfilesInterface`).
- **Never reuse a `TeamRef`** for another team; announce a removed team through `teamRemoved()` (below).
- **Names.** `TeamName` is 1–120 characters without control characters. A team name may contain a person's name
  ("Ana's team"): pages always show the directory's current name; the name frozen in a snapshot is shown only for a
  team the directory no longer returns.

Defaults: `NullCrmTeamDirectory` (no teams: reps and the tenant total only; team goals cannot be created) and, for
**single-tenant hosts only**, `nowo_crm_kit.bridge.task_board.team_directory` (TaskBoard's teams and roles, actor ids
through `CrmTaskBoardUserResolverInterface`; any other tenant resolver fails the build because TaskBoard's teams have
no tenant).

**Provisioner (HubSpot teams, optional).** `teams.provisioner` names a `CrmTeamProvisionerInterface`:
`ensureTeam(TenantRef, TeamProvisionRequest, ActorRef $confirmedBy): TeamRef` returns the team for the external key
`hubspot:<account id>:<team id>`, creating it with that name when none exists (idempotent);
`addMembers(TenantRef, TeamRef, list<ActorRef> $actors, ActorRef $confirmedBy)` adds members (role member) and never
removes or demotes. Both are called by the HubSpot import only, between its write units (never inside a kit
transaction), after the person confirmed the mapping step; `$confirmedBy` is that person, so decide with your own
rules. The kit passes only actors that `CrmActorDirectoryInterface` knows in the tenant; re-check each is an active
member. Own your transaction and idempotency. Throw `Domain\Exception\TeamProvisionDenied` (a code only) to refuse: the
row outcome is `team_provision_denied` and the import continues; any other exception pauses the import with
`hubspot_team_provision_failed`.

**Calendar (optional).** `forecast.calendar` names a `CrmTenantCalendarInterface`: `timeZoneOf(TenantRef): ?TimeZoneId`
and `fiscalStartMonth(TenantRef): ?int` (1..12). Per value, your non-null answer wins, else the tenant's settings,
else `forecast.default_time_zone` / January; the settings page shows the field read-only ("set by the host") while you
answer it. A month outside 1..12 is a `LogicException` at first use. Quarters and years follow the fiscal start
(`fiscal_start_month = 4`: `2026-Q1` is April – June 2026, `FY2026` April 2026 – March 2027). Periods and goals store
their start and end dates, so a later change does not move them; a closed period keeps its zone.

### Team removal and tenant deletion (system APIs)

```php
use Nowo\CrmKitBundle\Domain\Port\CrmForecastTenantPurgeInterface;   // service nowo_crm_kit.forecast_tenant_purge
use Nowo\CrmKitBundle\Domain\Port\CrmTeamLifecycleInterface;         // service nowo_crm_kit.team_lifecycle

$deleted = $teamLifecycle->teamRemoved($tenant, $teamRef);   // open goals deleted
$rows    = $tenantPurge->purgeTenant($tenant);                // every forecast and goal row of the tenant
```

- `teamRemoved()` (after the commit that removed the team): in one write unit deletes the team's goals of **open**
  periods (audited `crm.goal.deleted`, `via = system`; the `goals` counter released), keeps closed periods, their
  snapshots and frozen goals, and un-maps the HubSpot team map rows pointing at the team. Idempotent (a second call
  returns 0). Until it runs, such goals read "team no longer exists" and are never counted.
- `purgeTenant()` (after the commit that deleted the tenant; also `nowo:crm-kit:forecast:purge-tenant <tenant>`):
  deletes the tenant's override history, overrides, stage mappings, snapshots (with their team labels), goals,
  periods, settings, HubSpot team map and the `goals` counter, in batches of 200 rows
  per write unit; audited `crm.forecast.tenant_purged` with the count; a second call returns 0. The tenant's other
  CRM tables stay yours to purge.
- **Durable retry (R-5).** Both may answer a lock conflict (`CONFLICT_001`). Call them **through a durable retry** —
  a Messenger message with retries, or an outbox row processed until it succeeds — never only inline in the request
  that removed the team or the tenant: a lost call leaves goals uncleaned (never wrong figures) or rows behind.
  Retries are safe.
- **System APIs.** No actor and no permission check: call them only from trusted server-side code, never from a page,
  an API endpoint or an agent tool. Both refuse to start inside an open transaction.

### Reports (ReportKit)

With ReportKit ^0.3 and `forecast.report_kit: true`, three report types register: `crm_forecast` (period kind and
offset, scope `me` / `teams` / `all`, currency), `crm_goals` (period kind and offset, metric, assignee kind) and
`crm_activity` (activities logged per person and kind in a 7 / 30 / 90-day window; with `activities.enabled`). The
funnel and team filters are not parameters yet (ReportKit ^0.3 has no free-text parameter): the reports cover every
funnel and team. Period boundaries use the tenant's zone whatever the recipient's.

Every build, interactive or scheduled, maps the ReportKit request to a tenant and an actor through
`Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface::subject(ReportRequest): ?CrmReportSubject`
and then applies the permissions above through the **explicit-actor port** (`security.actor_access_checker`,
`isGrantedTo()` for `View`, `ForecastView`, `ForecastViewTeam`, `AmountsView`):

- **B-13.** Without an explicit-actor port every type builds only "not available: actor access checker not
  configured". A recipient who lost access gets the "not available" report, never old figures.
- **B-14.** The default resolver takes the request's single context as the tenant and the owner's id as the actor,
  **only with the default single-tenant resolver**; with any other it refuses every request (the build logs a warning).
  A multi-tenant host registers its own service under the interface's id and maps its owner and organisation refs, so
  a project or other context is never read as a tenant.
- **Context id = tenant key (audit ZFE-I5).** The default resolver uses the ReportKit context id **as is** as the
  tenant key. A single-tenant host keeps all its CRM data under `TenantRef::default()` (the key `default`), so its
  ReportKit context id must be `default` too; any other id builds the reports of an empty tenant (it fails safe:
  nothing is shown, nothing of another tenant either). When the context ids are something else (a project id, an
  organisation slug), register your own resolver as below and return `TenantRef::default()` on a single-tenant host.

```php
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubject;
use Nowo\CrmKitBundle\Bridge\ReportKit\CrmReportSubjectResolverInterface;
use Nowo\ReportKitBundle\Contract\ReportRequest;

final class OrganisationReportSubjects implements CrmReportSubjectResolverInterface
{
    public function subject(ReportRequest $request): ?CrmReportSubject
    {
        $organisation = $this->organisationOf($request->parameters->context); // null for a project context
        $actor        = $this->actorOf($request->owner);

        return $organisation === null || $actor === null ? null : new CrmReportSubject($organisation, $actor);
    }
}
```

### HubSpot teams

With `import.hubspot.enabled`, `import.hubspot.teams` (default `true`) and `forecast.enabled`, the start step offers
the **teams** (a stage after the existing ones). No extra scope is needed: with the optional
`settings.users.teams.read` every team and all its members are read from `/settings/v3/users/teams`; without it the
teams come from the owners' `teams` (only members that are owners).

- **Mapping.** HubSpot's teams are matched to your teams by name (case-insensitive), or offered as "create" (with a
  provisioner and `manage`) or "skip"; the choice is kept in `crm_team_map` and offered again on the next run.
- **Run.** With a provisioner the run creates the team and adds the members whose HubSpot user maps to a known actor
  (`owner_unmatched` otherwise), as the person who confirmed the import; a refusal is a row
  (`team_provision_denied`) and the run goes on, any other failure pauses the import
  (`hubspot_team_provision_failed`). Without a provisioner, memberships are reported only
  (`team_membership_not_applied`). A second run creates no team.
- **Goals: G-2.** Importing HubSpot goal targets as goals is not in 0.17.0: it follows in G-2 (a later minor, scope
  `crm.objects.goals.read`) once HubSpot's goal properties are confirmed on a sandbox account (ROADMAP "G-2").

### Through the API and MCP

Thirteen operations under `{api.http.prefix}/crm/v1` (with `api.enabled`; the routes with `api.http.enabled`) and
eleven MCP tools: `forecast.get`, `forecast.deals`, `deal.forecast.get`, `deal.forecast.history`, `deal.forecast.set`
(`If-Match`), `goals.list`, `goal.get`, `goal.create`, `goal.update`, `goal.delete`, `teams.list` and, not offered to
agents and outside every default token capability, `forecast.period.close` / `.reopen`. Capabilities, codes
(`CRM_014`, `CRM_015`) and payloads: [API.md](API.md).

## Knowledge-base suggestions (port, 0.16.0)

`CrmArticleSuggesterInterface::suggest(TenantRef $tenant, string $subject, int $limit)` returns at most `$limit`
`CrmSuggestedArticle` (title, public URL, plain excerpt) of the tenant's published knowledge base. Point
`knowledge.article_suggester` at a host service; the default suggests nothing. Block D's ticket replies use it.

## Product catalogue and line items (0.14.0)

Opt in with `catalog.enabled: true` next to `pipeline.enabled: true` and create the tables (UPGRADING "To 0.14.0").

### Products

```php
use Nowo\CrmKitBundle\Application\Catalog\{ProductInput, ProductReader, ProductService};
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Value\{MinorMoney, TaxRate};

$price = MinorMoney::parse('49.90', 'EUR');                     // 4990 cents; never a float; null when malformed
$id    = $products->create(new ProductInput('Seat', 'SEAT-1', null, $price, TaxRate::parse('21'), RecurringPeriod::Monthly));
$view  = $reader->product($id);                                   // unitPrice null without amounts_view
$products->update($id, new ProductInput(archived: true, fields: ['archived']), $view->version);
```

Amounts are integer minor units of the currency's ISO 4217 decimals (`MinorMoney::exponent()`: JPY 0, EUR 2, KWD 3);
`MinorMoney::decimal()` prints them, `toMoney()` gives the 0.3.0 `Money` of a deal. A SKU is unique per organisation
(`error.sku_taken`). Archived products are not offered for new line items; lines keep their snapshot whatever happens to
the product.

### Line items

```php
use Nowo\CrmKitBundle\Application\Catalog\{LineItemInput, LineItemReader, LineItemService};
use Nowo\CrmKitBundle\Domain\Value\{Discount, Quantity};

$lines->add($dealId, new LineItemInput($productId, quantity: Quantity::parse('3'), discount: Discount::parsePercent('10'), fields: ['quantity', 'discount']));
$lines->add($dealId, new LineItemInput(null, 'Setup', null, MinorMoney::parse('500', 'EUR'), fields: ['name', 'unit_price']));
$items = $itemReader->items($dealId);   // lines, total, tax, mrr, arr (null without amounts_view), amountFromItems
```

A product line takes the product's name, SKU, price, currency, tax rate and period for every field not listed in
`fields`; a free line needs `name` and `unit_price`. Net = round(quantity × unit price) − discount, half up, in minor
units, never below 0 (`error.discount_too_large`). One currency per deal (`error.line_currency_mismatch`), at most 200
lines, a deal total of at most 99 999 999 999 999 minor units.

**MRR / ARR.** A recurring line counts its net divided by the months of its period (yearly 12, quarterly 3…); the deal's
MRR is that sum rounded once, its ARR twelve times the sum: a yearly line of 100.00 gives 8.33 a month and 100.00 a year.
They are on `DealView::$mrr` / `$arr` and per stage in `FunnelStatistics::stats()` (`StageStats::$recurring`).

**Deal amount from line items.** `FunnelAmountService::set($funnelId, true)` (`manage`) makes every deal of the funnel
with lines take their net total as its amount, right after the switch (in units of 200 deals) and on every line change; `DealService::update()` then refuses
a typed amount (`error.amount_from_items`) while the deal has lines. Removing the last line leaves the amount as it was
(typed from then on). Off again, amounts are typed.

### Pages

The Products tab (`/crm/products`), the "Line items" section of a deal page (add / edit dialogs, remove) and the
"Deal amounts" section of a deal funnel's page. Every form is its own page loaded on demand into one UiKit remote dialog
(`crm-catalog-dialog`).

- **(0.15.0)** The products list has numbered pages with the total, the `q` filter (name or SKU) and "Rows per page"
  (`ui.list_per_page`), like the other lists; `?archived=1` lists the archived ones too.
- **(0.15.0)** The line form's product field searches as you type (UiKit combobox, opt-in runtime `combobox`, loaded on
  the deal page) on `nowo_crm_kit_product_search` (`GET /crm/products/search?q=<text>[&limit=<n>]`): active products of
  the tenant whose name or SKU contains the text, at least 2 characters, at most 20, answered as the combobox's
  `{"groups": [...]}` JSON with `view` and `amounts_view` (prices are in the answer), never cached. Without JavaScript
  the field is a text input: a product id, an exact name or SKU, or text matching exactly one active product picks it;
  anything else is the error `line_item.product_unknown`. Empty means a free line.

### Through the API and MCP

`product.search`, `product.get`, `product.create`, `product.update`, `line_items.list`, `line_item.add`,
`line_item.update`, `line_item.remove` ([API.md](API.md#operations)). Amounts are decimal strings with a `currency`
(`{"unit_price": "49.90", "currency": "EUR"}`), never JSON numbers.

### HubSpot products and line items

With `import.hubspot.enabled` the start step offers *Products* and *Line items* (scopes `crm.objects.products.read`,
`crm.objects.line_items.read`; never the deprecated `e-commerce` scope). Products take the account's company currency;
line items attach to the deals an import brought in (their HubSpot `deal` reference, written by the deals import), with
the tax rate of their product. Starting such an import needs `manage` and `amounts_view`.

## SearchKit

With `nowo-tech/search-kit-bundle` **^1.9** installed (it needs PHP >= 8.3), `ui.enabled` and `search.enabled`
(default), the bundle registers three groups on SearchKit's entity provider base (`EntitySearchDefinition`, tag
`nowo_search_kit.entity_definition`): `crm_companies` (priority 60), `crm_contacts` (59), with
`pipeline.enabled` `crm_deals` (58) and, with `activities.enabled` (0.11.0), `crm_activities` (57: titles of calls,
meetings and e-mails whose company or contact is active and visible; sensitive, no recents, opens the record's feed). On every search each group:

- resolves the tenant and the feature gate of the CRM and checks `view` (any refusal: no group, no count, no hint);
- searches only rows of that tenant, in SQL: active companies (name, legal name, tax id key, website domain, e-mail),
  active contacts (sort and display name, e-mail key, phone and mobile as typed) or deals outside the trash (title,
  company name, stage name; never the amount), with escaped `LIKE` wildcards and the record visibility of
  `security.resource_scoping` (ownerless records and the visible owners);
- then asks `nowo_crm_kit.record_access_check` for every candidate (at most SearchKit's candidate window, 100), so a
  host deny hides the row and it is not counted; SearchKit's own `nowo_search_kit.item_visibility` event follows;
- shows a "see all" link to the filtered list (`/companies?q=`, `/contacts?q=`, `/deals?q=`) and the visible total.

A scope that is the id of an active company of the tenant narrows contacts to that company's; any other scope, and any
scope on companies or deals, finds nothing. A deal shows its stage, its company (only when the person may view the
company: a hidden company's name is neither shown nor used as a match) and, only with `amounts_view`, its amount.
Recents: with SearchKit's `nowo_search_kit.recent.safe` on (revalidated recents), a stored result is shown again only
while its record is still visible. `crm_contacts` is a sensitive group (contact names are personal data): SearchKit
runs it only while recents are revalidated or off, so contact names are never kept in the browser unchecked.
`crm_companies` and `crm_deals` are not sensitive. A host's `nowo_crm_kit.record_access_check` deny is decided after
the SQL filter, so a denied row can take a place in the candidate window: it is never shown or counted, but the total
is then marked inexact. Web-list totals are the SQL count minus the current page's denied rows: a denied row still takes its slot of the
page (the page is shorter), a page can be empty while the pager offers more, and the total can differ from page to
page. That reveals where denied rows sit in the order, never their content.

Switch one group off, or reorder the groups, with SearchKit's own `nowo_search_kit.groups.<key>` (`enabled`,
`priority`); `search.enabled: false` registers none.

## UiKit context menus and focus mode

Lists use UiKit's `ListPage` with row actions in a kebab and `responsive: cards` on phones; list and record pages put
UiKit's `focus_mode_toggle` partial in their toolbar. Both features are the host's choice in its UiKit configuration:

```yaml
# config/packages/nowo_ui_kit.yaml
nowo_ui_kit:
    theme:
        context_menus: true          # row actions also open on right-click, the ContextMenu key and long press
        focus_mode:
            enabled: true            # the toggle renders; false: it renders nothing
```
