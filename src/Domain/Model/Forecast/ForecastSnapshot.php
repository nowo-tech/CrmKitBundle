<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Model\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ForecastScopeKind;

/**
 * The figures of one line of a closed period in one currency (0.17.0, table `crm_forecast_snapshot`, insert only, one
 * close sequence kept per period): count and minor-unit sum per category, the weighted value, and for a team line its
 * name and member count at the close (R-3: the minimum size of member aggregates applies to snapshots too). Actor ids
 * only, never names.
 */
class ForecastSnapshot
{
    private int $pipelineCount;

    private int|string $pipelineMinor; // @phpstan-ignore property.unusedType (DBAL 3 hydrates BIGINT as a string)

    private int $bestCaseCount;

    private int|string $bestCaseMinor; // @phpstan-ignore property.unusedType (DBAL 3 hydrates BIGINT as a string)

    private int $commitCount;

    private int|string $commitMinor; // @phpstan-ignore property.unusedType (DBAL 3 hydrates BIGINT as a string)

    private int $closedCount;

    private int|string $closedMinor; // @phpstan-ignore property.unusedType (DBAL 3 hydrates BIGINT as a string)

    private int $omittedCount;

    /**
     * A new snapshot line.
     *
     * @param array<string, array{0: int, 1: int}> $figures category value => [count, minor sum] (omitted: count only)
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $periodKey,
        private int $closeSeq,
        private ForecastScopeKind $scopeKind,
        private string $scopeId,
        private string $currency,
        array $figures,
        private int|string $weightedMinor,
        private ?string $label,
        private ?int $memberCount,
        private DateTimeImmutable $createdAt,
    ) {
        [$this->pipelineCount, $this->pipelineMinor] = $figures['pipeline'] ?? [0, 0];
        [$this->bestCaseCount, $this->bestCaseMinor] = $figures['best_case'] ?? [0, 0];
        [$this->commitCount, $this->commitMinor]     = $figures['commit'] ?? [0, 0];
        [$this->closedCount, $this->closedMinor]     = $figures['closed'] ?? [0, 0];
        $this->omittedCount                          = ($figures['omitted'] ?? [0, 0])[0];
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

    /** The period key. */
    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    /** The close sequence it belongs to. */
    public function getCloseSeq(): int
    {
        return $this->closeSeq;
    }

    /** Rep, team or tenant. */
    public function getScopeKind(): ForecastScopeKind
    {
        return $this->scopeKind;
    }

    /** The rep or team id (`''`: the tenant or the unassigned deals of the rep kind). */
    public function getScopeId(): string
    {
        return $this->scopeId;
    }

    /** The currency. */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /**
     * Count and minor sum per category (omitted: sum 0).
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function getFigures(): array
    {
        return [
            'pipeline'  => [$this->pipelineCount, (int) $this->pipelineMinor],
            'best_case' => [$this->bestCaseCount, (int) $this->bestCaseMinor],
            'commit'    => [$this->commitCount, (int) $this->commitMinor],
            'closed'    => [$this->closedCount, (int) $this->closedMinor],
            'omitted'   => [$this->omittedCount, 0],
        ];
    }

    /** The weighted value of the open categories in minor units. */
    public function getWeightedMinor(): int
    {
        return (int) $this->weightedMinor;
    }

    /** A team line's name at the close. */
    public function getLabel(): ?string
    {
        return $this->label;
    }

    /** A team line's member count at the close. */
    public function getMemberCount(): ?int
    {
        return $this->memberCount;
    }

    /** When it was frozen. */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
