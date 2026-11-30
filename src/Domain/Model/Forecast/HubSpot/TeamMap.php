<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot;

use DateTimeImmutable;

/**
 * A HubSpot team mapped to a host team (0.17.0, T061; table `crm_team_map`, mapped only while `forecast.enabled` and
 * `import.hubspot.enabled`): `team_id` null = skipped (or the host team was removed, B-6). Unique per
 * `(tenant, source, account, external id)`.
 */
class TeamMap
{
    private DateTimeImmutable $updatedAt;

    /**
     * A new mapping row.
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $source,
        private string $accountId,
        private string $externalId,
        private ?string $teamId,
        private string $name,
        private DateTimeImmutable $createdAt,
    ) {
        $this->updatedAt = $createdAt;
    }

    /** The row id. */
    public function getId(): string
    {
        return $this->id;
    }

    /** The tenant. */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    /** The source (`hubspot`). */
    public function getSource(): string
    {
        return $this->source;
    }

    /** The HubSpot account (portal) id. */
    public function getAccountId(): string
    {
        return $this->accountId;
    }

    /** The HubSpot team id. */
    public function getExternalId(): string
    {
        return $this->externalId;
    }

    /** The host team (null: skipped). */
    public function getTeamId(): ?string
    {
        return $this->teamId;
    }

    /** The HubSpot team's name. */
    public function getName(): string
    {
        return $this->name;
    }

    /** When it was created. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** When it changed last. */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Points the mapping at a host team (null: skip).
     */
    public function map(?string $teamId, string $name, DateTimeImmutable $now): void
    {
        $this->teamId    = $teamId;
        $this->name      = $name;
        $this->updatedAt = $now;
    }
}
