<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Security;

use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Port\CrmTeamDirectoryInterface;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Event\RecordVisibilityEvent;

use function array_chunk;
use function array_values;

/**
 * `teams.record_visibility` (0.17.0, FR-070 "a team manager sees the records of their teams"): with
 * `security.resource_scoping` on, a person who is a `TeamRole::Manager` of teams in the directory also sees the records
 * their members own. Listens to `nowo_crm_kit.record_visibility`; asks the directory on every dispatch (one
 * `teamsOf()` and, for a manager, `membersOf()` per 100 managed teams), keeps nothing (worker mode). Member ids are
 * re-checked byte for byte against the requested teams.
 */
final readonly class TeamRecordVisibilityListener
{
    /**
     * Wires the directory.
     */
    public function __construct(private CrmTeamDirectoryInterface $directory)
    {
    }

    /**
     * Adds the members of the managed teams to the visible owners.
     */
    public function onVisibility(RecordVisibilityEvent $event): void
    {
        if (!ExactId::isValid($event->getTenantKey()) || !ExactId::isValid($event->getActorId()) || ActorRef::isReserved($event->getActorId())) {
            return;
        }
        $tenant  = new TenantRef($event->getTenantKey());
        $managed = [];
        foreach ($this->directory->teamsOf($tenant, new ActorRef($event->getActorId())) as $membership) {
            if ($membership instanceof TeamMembership && $membership->role === TeamRole::Manager) {
                $managed[$membership->team->value] = $membership->team;
            }
        }
        foreach (array_chunk(array_values($managed), CrmTeamDirectoryInterface::MAX_REFS) as $chunk) {
            /** @var list<TeamRef> $chunk */
            foreach ($this->directory->membersOf($tenant, $chunk) as $team => $members) {
                if (!isset($managed[(string) $team])) {
                    continue;
                }
                foreach ($members as $member) {
                    if ($member instanceof TeamMember && !ActorRef::isReserved($member->actor->value)) {
                        $event->addOwner($member->actor->value);
                    }
                }
            }
        }
    }
}
