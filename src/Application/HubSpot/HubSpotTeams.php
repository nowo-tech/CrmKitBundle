<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\HubSpot;

use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotReaderInterface;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotTeam;
use Nowo\CrmKitBundle\Domain\Value\HubSpotCursor;
use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;
use Nowo\CrmKitBundle\Domain\Value\HubSpotToken;

use function array_slice;
use function array_values;
use function count;
use function in_array;
use function strcmp;
use function strlen;
use function usort;

/**
 * The HubSpot teams of an account (0.17.0, T061, contract §12.1): `GET /settings/v3/users/teams` when the connection
 * holds `settings.users.teams.read` (names and members), else the owners' `teams` (each owner's HubSpot user is a member
 * of each of its teams). Sorted by id, at most 500 teams and 1 000 users per team. HTTP only; never inside a
 * transaction. Stateless.
 *
 * @internal
 */
final class HubSpotTeams
{
    /** The scope of the teams endpoint. */
    public const SCOPE = 'settings.users.teams.read';

    /** The scope of goal targets. */
    public const GOALS_SCOPE = 'crm.objects.goals.read';

    /** Most owner pages read for the teams. */
    private const OWNER_PAGES = 50;

    /**
     * The account's teams.
     *
     * @param list<string> $scopes the connection's scopes
     *
     * @throws HubSpotException
     *
     * @return list<HubSpotTeam>
     */
    public static function read(HubSpotReaderInterface $reader, HubSpotToken $token, array $scopes, int $pageSize): array
    {
        if (in_array(self::SCOPE, $scopes, true)) {
            return self::sorted($reader->teams($token));
        }
        /** @var array<string, array{HubSpotObjectId, string, array<string, HubSpotObjectId>}> $found */
        $found = [];
        $after = null;
        for ($page = 0; $page < self::OWNER_PAGES; ++$page) {
            $owners = $reader->owners($token, $after, $pageSize);
            foreach ($owners->owners as $owner) {
                foreach ($owner->teams as $team) {
                    $found[$team->id->value] ??= [$team->id, $team->name, []];
                    if ($owner->userId instanceof HubSpotObjectId && count($found[$team->id->value][2]) < HubSpotTeam::MAX_USERS) {
                        $found[$team->id->value][2][$owner->userId->value] = $owner->userId;
                    }
                }
            }
            $after = $owners->next;
            if (!$after instanceof HubSpotCursor) {
                break;
            }
        }
        $teams = [];
        foreach ($found as [$id, $name, $users]) {
            $teams[] = new HubSpotTeam($id, $name, array_values($users));
        }

        return self::sorted($teams);
    }

    /**
     * By id (numerically), the first 500.
     *
     * @param list<HubSpotTeam> $teams
     *
     * @return list<HubSpotTeam>
     */
    private static function sorted(array $teams): array
    {
        usort($teams, static fn (HubSpotTeam $a, HubSpotTeam $b): int => strlen($a->id->value) <=> strlen($b->id->value) ?: strcmp($a->id->value, $b->id->value));

        return array_slice($teams, 0, HubSpotTeam::MAX_TEAMS);
    }
}
