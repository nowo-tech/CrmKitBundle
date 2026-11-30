<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;

/**
 * Whom a forecast line is about (0.17.0): one rep (an owner), one team, or the tenant. `id()` is the stored scope id
 * (`''` for the tenant and the unassigned deals).
 */
final readonly class ForecastScope
{
    private function __construct(public ForecastScopeKind $kind, public ?ActorRef $actor = null, public ?TeamRef $team = null)
    {
    }

    /**
     * One rep.
     */
    public static function rep(ActorRef $actor): self
    {
        return new self(ForecastScopeKind::Rep, $actor);
    }

    /**
     * The deals without an owner (a rep line with no actor; `forecast_view` only).
     */
    public static function unassigned(): self
    {
        return new self(ForecastScopeKind::Rep);
    }

    /**
     * One team.
     */
    public static function team(TeamRef $team): self
    {
        return new self(ForecastScopeKind::Team, null, $team);
    }

    /**
     * The whole tenant.
     */
    public static function tenant(): self
    {
        return new self(ForecastScopeKind::Tenant);
    }

    /**
     * The stored scope id: the actor or team id, `''` for the tenant.
     */
    public function id(): string
    {
        return $this->actor instanceof ActorRef ? $this->actor->value : ($this->team instanceof TeamRef ? $this->team->value : '');
    }

    /**
     * `kind:id`, unique per line.
     */
    public function key(): string
    {
        return $this->kind->value . ':' . $this->id();
    }
}
