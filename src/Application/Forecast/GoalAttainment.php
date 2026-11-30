<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Forecast;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Application\Pipeline\Decimal;
use Nowo\CrmKitBundle\Domain\Enum\GoalAssigneeKind;
use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\Model\Forecast\Goal;
use Nowo\CrmKitBundle\Domain\Service\ForecastMath;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * What a goal attained (0.17.0, §10.2): the period's rows of each metric read once (at most three queries: won deals,
 * created deals, logged activities; only for the metrics the goals use), then each goal counted from them. A team goal
 * counts its current members (Q-G-14); a deal of a rep in two teams counts for both. Stateless.
 *
 * @internal
 */
final readonly class GoalAttainment
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastSupport $forecast)
    {
    }

    /**
     * The rows of the metrics the goals use, for the period `[$from, $to)`.
     *
     * @param list<Goal> $goals
     *
     * @return array{won: list<array{owner: string|null, funnel: string, currency: string|null, count: int, sum: string|null}>, created: list<array{owner: string|null, funnel: string, count: int}>, activities: list<array{author: string|null, kind: string, count: int}>}
     */
    public function rows(TenantRef $tenant, array $goals, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $metrics = [];
        foreach ($goals as $goal) {
            $metrics[$goal->getMetric()->value] = true;
        }
        $store = $this->forecast->store;

        return [
            'won'        => isset($metrics[GoalMetric::WonAmount->value]) ? $store->wonBy($tenant, $from, $to) : [],
            'created'    => isset($metrics[GoalMetric::DealsCreated->value]) ? $store->createdBy($tenant, $from, $to) : [],
            'activities' => isset($metrics[GoalMetric::ActivitiesLogged->value]) && $this->forecast->activities ? $store->activitiesBy($tenant, $from, $to) : [],
        ];
    }

    /**
     * What one goal attained and how many won deals in other currencies were left out.
     *
     * @param array{won: list<array{owner: string|null, funnel: string, currency: string|null, count: int, sum: string|null}>, created: list<array{owner: string|null, funnel: string, count: int}>, activities: list<array{author: string|null, kind: string, count: int}>} $rows
     * @param array<string, list<TeamMember>> $members team id => members
     *
     * @return array{0: int, 1: int}
     */
    public static function attained(Goal $goal, array $rows, array $members): array
    {
        $owners = [];
        if ($goal->getAssigneeKind() === GoalAssigneeKind::Actor) {
            $owners[$goal->getAssigneeId()] = true;
        } else {
            foreach ($members[$goal->getAssigneeId()] ?? [] as $member) {
                $owners[$member->actor->value] = true;
            }
        }
        $funnel = $goal->getFunnelKey();

        return match ($goal->getMetric()) {
            GoalMetric::WonAmount        => self::won($rows['won'], $owners, $funnel, $goal->getCurrencyKey()),
            GoalMetric::DealsCreated     => [self::count($rows['created'], $owners, $funnel), 0],
            GoalMetric::ActivitiesLogged => [self::activities($rows['activities'], $owners), 0],
            GoalMetric::TicketsClosed    => [0, 0],
        };
    }

    /**
     * @param list<array{owner: string|null, funnel: string, currency: string|null, count: int, sum: string|null}> $rows
     * @param array<string, true> $owners
     *
     * @return array{0: int, 1: int}
     */
    private static function won(array $rows, array $owners, string $funnel, string $currency): array
    {
        $sum   = '0';
        $other = 0;
        foreach ($rows as $row) {
            if ($row['owner'] === null || !isset($owners[$row['owner']]) || ($funnel !== '' && $row['funnel'] !== $funnel)) {
                continue;
            }
            if ($row['currency'] === $currency) {
                $sum = Decimal::add($sum, Decimal::of($row['sum']) ?? '0');
            } elseif ($row['currency'] !== null) {
                $other += $row['count'];
            }
        }

        return [$currency === '' ? 0 : ForecastMath::minor($sum, $currency), $other];
    }

    /**
     * @param list<array{owner: string|null, funnel: string, count: int}> $rows
     * @param array<string, true> $owners
     */
    private static function count(array $rows, array $owners, string $funnel): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if ($row['owner'] !== null && isset($owners[$row['owner']]) && ($funnel === '' || $row['funnel'] === $funnel)) {
                $n += $row['count'];
            }
        }

        return $n;
    }

    /**
     * @param list<array{author: string|null, kind: string, count: int}> $rows
     * @param array<string, true> $owners
     */
    private static function activities(array $rows, array $owners): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if ($row['author'] !== null && isset($owners[$row['author']])) {
                $n += $row['count'];
            }
        }

        return $n;
    }
}
