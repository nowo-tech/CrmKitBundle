<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\HubSpot;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\CrmContext;
use Nowo\CrmKitBundle\Application\Forecast\ForecastSupport;
use Nowo\CrmKitBundle\Application\WriteSupport;
use Nowo\CrmKitBundle\Domain\Enum\RowOutcome;
use Nowo\CrmKitBundle\Domain\Exception\TeamProvisionDenied;
use Nowo\CrmKitBundle\Domain\Model\Forecast\HubSpot\TeamMap;
use Nowo\CrmKitBundle\Domain\Port\CrmActorDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamProvisionerInterface;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotTeam;
use Nowo\CrmKitBundle\Domain\Value\ActorProfile;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\HubSpotMapping;
use Nowo\CrmKitBundle\Domain\Value\TeamName;
use Nowo\CrmKitBundle\Domain\Value\TeamProvisionRequest;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Throwable;

use function array_chunk;
use function array_values;
use function mb_substr;

/**
 * The HubSpot teams stage (0.17.0, T061, contract §12.3): the host provisioner's calls (`ensureTeam()` for "create",
 * `addMembers()` with the members whose HubSpot user maps to an actor the directory knows in the tenant, both with
 * `confirmedBy` = the person who confirmed the import, B-4) happen between units, outside any kit transaction; a
 * {@see TeamProvisionDenied} is a row outcome and the run goes on, any other failure pauses the import
 * (`hubspot_team_provision_failed`); the team map rows are written in the page's unit. The goal targets import is G-2
 * (later, Q-G-19). Ids and counts only in rows. Stateless.
 *
 * @internal
 */
final readonly class HubSpotTeamsWriter
{
    /** The team map's source. */
    public const SOURCE = 'hubspot';

    /** Row message prefix. */
    private const ROW = 'import.hubspot.forecast.';

    /**
     * Wires the collaborators.
     */
    public function __construct(
        private WriteSupport $support,
        private ForecastSupport $forecast,
        private CrmActorDirectoryInterface $actors,
        private ?CrmTeamProvisionerInterface $provisioner = null,
    ) {
    }

    /**
     * Whether teams can be created (a host provisioner is configured).
     */
    public function canProvision(): bool
    {
        return $this->provisioner instanceof CrmTeamProvisionerInterface;
    }

    /**
     * The host's teams (one `teams()` call) and, for an account, its team map rows (the mapping step, 0.17.0).
     *
     * @return array{list<CrmTeam>, array<string, TeamMap>}
     */
    public function mappingData(TenantRef $tenant, ?string $account): array
    {
        $f = $this->forecast;

        return [$f->allTeams($tenant), $account === null ? [] : $this->support->read(static fn (): array => $f->store->teamMaps($tenant, $account))];
    }

    /**
     * The provisioner's calls for a chunk of teams (outside any transaction) and the outcome of each team.
     *
     * @param list<HubSpotTeam> $teams
     * @param array<array-key, string> $choices HubSpot team id => mapping choice
     * @param array<string, string> $owners the run's owner map (`u<user id>` => actor id)
     *
     * @throws HubSpotException `hubspot_team_provision_failed` (any provisioner failure but a refusal)
     *
     * @return list<array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}>
     */
    public function provision(TenantRef $tenant, string $account, array $teams, array $choices, array $owners, ActorRef $confirmedBy): array
    {
        $wanted = [];
        foreach ($teams as $team) {
            $host = HubSpotMapping::hostTeam($choices[$team->id->value] ?? '');
            if ($host !== null) {
                $wanted[] = new TeamRef($host);
            }
        }
        $known = $wanted === [] ? [] : $this->forecast->teamsByRefs($tenant, $wanted);
        $out   = [];
        foreach ($teams as $team) {
            $out[] = $this->team($tenant, $account, $team, $choices[$team->id->value] ?? HubSpotMapping::SKIP, $known, $owners, $confirmedBy);
        }

        return $out;
    }

    /**
     * Writes the team map rows of a chunk (inside the page's unit): one row per HubSpot team, its host team or null.
     *
     * @param list<array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}> $results
     */
    public function mapTeams(CrmContext $context, string $account, array $results): void
    {
        $maps = $this->forecast->store->teamMaps($context->tenant, $account);
        foreach ($results as $result) {
            $team = $result['team'];
            $name = mb_substr($team->name === '' ? $team->id->value : $team->name, 0, TeamName::MAX);
            $map  = $maps[$team->id->value] ?? null;
            if ($map instanceof TeamMap) {
                $map->map($result['ref'], $name, $context->now);
            } else {
                $this->support->store->add(new TeamMap($this->support->id(), $context->tenant->value, self::SOURCE, $account, $team->id->value, $result['ref'], $name, $context->now)); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
            }
        }
    }

    /**
     * One team: its host team (matched, created, unknown or skipped), then its members through the provisioner.
     *
     * @param array<string, mixed> $known the host teams `teamsByRefs()` returned
     * @param array<string, string> $owners
     *
     * @throws HubSpotException
     *
     * @return array{team: HubSpotTeam, ref: string|null, outcome: RowOutcome, message: string|null}
     */
    private function team(TenantRef $tenant, string $account, HubSpotTeam $team, string $choice, array $known, array $owners, ActorRef $confirmedBy): array
    {
        $row = static fn (?string $ref, RowOutcome $outcome, ?string $message): array => ['team' => $team, 'ref' => $ref, 'outcome' => $outcome, 'message' => $message === null ? null : self::ROW . $message];
        if ($choice === HubSpotMapping::SKIP) {
            return $row(null, RowOutcome::Duplicate, 'team_skipped');
        }
        $host        = HubSpotMapping::hostTeam($choice);
        $provisioner = $this->provisioner;
        if ($host !== null) {
            if (!isset($known[$host])) {
                return $row(null, RowOutcome::Invalid, 'team_unknown');
            }
            $ref     = new TeamRef($host);
            $outcome = RowOutcome::Updated;
        } else {
            if (!$provisioner instanceof CrmTeamProvisionerInterface) {
                return $row(null, RowOutcome::Invalid, 'team_membership_not_applied');
            }
            try {
                $name = new TeamName($team->name);
            } catch (InvalidArgumentException) {
                return $row(null, RowOutcome::Invalid, 'team_name_invalid');
            }

            try {
                $ref = $provisioner->ensureTeam($tenant, new TeamProvisionRequest('hubspot:' . $account . ':' . $team->id->value, $name), $confirmedBy);
            } catch (TeamProvisionDenied) {
                return $row(null, RowOutcome::Invalid, 'team_provision_denied');
            } catch (Throwable) {
                throw new HubSpotException(HubSpotException::TEAM_PROVISION_FAILED);
            }
            $outcome = RowOutcome::Created;
        }
        if (!$provisioner instanceof CrmTeamProvisionerInterface) {
            return $row($ref->value, $outcome, 'team_membership_not_applied');
        }
        [$members, $unmatched] = $this->members($tenant, $team, $owners);

        try {
            foreach (array_chunk($members, CrmTeamProvisionerInterface::MAX_ACTORS) as $batch) {
                $provisioner->addMembers($tenant, $ref, $batch, $confirmedBy); // @igor-ignore - a host port call on a stateless collaborator; nothing is kept on the service
            }
        } catch (TeamProvisionDenied) {
            return $row($ref->value, RowOutcome::Invalid, 'team_provision_denied');
        } catch (Throwable) {
            throw new HubSpotException(HubSpotException::TEAM_PROVISION_FAILED);
        }

        return $row($ref->value, $outcome, $unmatched > 0 ? 'owner_unmatched' : null);
    }

    /**
     * The actors of a team's HubSpot users that the directory knows in the tenant (exact ref), and how many users did
     * not map.
     *
     * @param array<string, string> $owners
     *
     * @return array{list<ActorRef>, int}
     */
    private function members(TenantRef $tenant, HubSpotTeam $team, array $owners): array
    {
        $actors    = [];
        $unmatched = 0;
        foreach ($team->userIds as $user) {
            $actor   = $owners['u' . $user->value] ?? null;
            $profile = $actor === null || ActorRef::isReserved($actor) ? null : $this->actors->actor($tenant, new ActorRef($actor));
            if (!$profile instanceof ActorProfile || $profile->ref->value !== $actor) {
                ++$unmatched;

                continue;
            }
            $actors[$actor] = $profile->ref;
        }

        return [array_values($actors), $unmatched];
    }
}
