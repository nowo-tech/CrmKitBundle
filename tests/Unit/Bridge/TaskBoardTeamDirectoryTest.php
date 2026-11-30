<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Bridge;

use Closure;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use Nowo\CrmKitBundle\Bridge\TaskBoard\CrmTaskBoardUserResolverInterface;
use Nowo\CrmKitBundle\Bridge\TaskBoard\TaskBoardCrmTeamDirectory;
use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmTeam;
use Nowo\CrmKitBundle\Domain\Value\TeamMember;
use Nowo\CrmKitBundle\Domain\Value\TeamMembership;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\IdentifierActorResolver;
use Nowo\TaskBoardBundle\Entity\Team;
use Nowo\TaskBoardBundle\Entity\TeamMember as TaskBoardTeamMember;
use Nowo\TaskBoardBundle\Enum\TeamRole as TaskBoardTeamRole;
use Nowo\TaskBoardBundle\Repository\TeamMemberRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Stringable;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function is_int;
use function is_string;
use function mb_strlen;
use function method_exists;
use function str_repeat;
use function strlen;

/**
 * The TaskBoard team directory (0.17.0, F-1, Q-G-1 (a)): TaskBoard's teams and roles one to one, actor ids through
 * the kit's actor resolver, the actor's own teams through its TaskBoard user, answers re-checked byte for byte, at
 * most 500 teams and 1 000 members per team with a warning, and only valid ids and names.
 */
final class TaskBoardTeamDirectoryTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    public function testTeamsMembersAndLookups(): void
    {
        $sales   = new Team('Sales');
        $support = new Team('Support');
        $bad     = new Team("Bad\u{0007}name");
        $oddId   = new Team('Odd id');
        (new ReflectionProperty(Team::class, 'id'))->setValue($oddId, ' edge space');
        $ana     = $this->user('u1', 'ana');
        $leo     = $this->user('u2', 'leo');
        $odd     = $this->user('u3', 'anonymised');
        $members = [
            new TaskBoardTeamMember($sales, $ana, TaskBoardTeamRole::Manager),
            new TaskBoardTeamMember($sales, $leo, TaskBoardTeamRole::Member),
            new TaskBoardTeamMember($sales, $odd, TaskBoardTeamRole::Member),
            new TaskBoardTeamMember($sales, new class {
            }, TaskBoardTeamRole::Member),
            new TaskBoardTeamMember($support, $leo, TaskBoardTeamRole::Manager),
            new TaskBoardTeamMember($oddId, $leo, TaskBoardTeamRole::Manager),
        ];
        $directory = $this->directory([$support, $sales, $bad, $oddId], $members, ['ana' => $ana, 'leo' => $leo]);
        $tenant    = TenantRef::default();

        self::assertSame(['Sales', 'Support'], array_map(static fn (CrmTeam $t): string => $t->name->value, $directory->teams($tenant)));
        self::assertEquals([new TeamMembership(new TeamRef($sales->getId()), TeamRole::Manager)], $directory->teamsOf($tenant, new ActorRef('ana')));
        self::assertEquals([new TeamMembership(new TeamRef($sales->getId()), TeamRole::Member), new TeamMembership(new TeamRef($support->getId()), TeamRole::Manager)], $directory->teamsOf($tenant, new ActorRef('leo')));
        self::assertSame([], $directory->teamsOf($tenant, new ActorRef('nobody')), 'no TaskBoard user');

        $answer = $directory->membersOf($tenant, [new TeamRef($sales->getId()), new TeamRef($support->getId())]);
        self::assertEquals([new TeamMember(new ActorRef('ana'), TeamRole::Manager), new TeamMember(new ActorRef('leo'), TeamRole::Member)], $answer[$sales->getId()], 'reserved ids and non-security users left out');
        self::assertEquals([new TeamMember(new ActorRef('leo'), TeamRole::Manager)], $answer[$support->getId()]);
        self::assertSame([], $directory->membersOf($tenant, []));

        $found = $directory->teamsByRefs($tenant, [new TeamRef($sales->getId()), new TeamRef('missing')]);
        self::assertSame([$sales->getId()], array_keys($found));
        self::assertSame([], $directory->teamsByRefs($tenant, []));
    }

    public function testLookAlikeAnswersAreDropped(): void
    {
        $sales = new Team('Sales');
        $ana   = $this->user('u1', 'ana');
        // A database comparing without case answers a look-alike of the requested id.
        $upper     = new Team('Upper');
        $directory = $this->directory([$upper], [new TaskBoardTeamMember($upper, $ana, TaskBoardTeamRole::Member)], ['ana' => $ana], true);
        self::assertSame([], $directory->teamsByRefs(TenantRef::default(), [new TeamRef('x' . $sales->getId())]));
        self::assertSame([], $directory->membersOf(TenantRef::default(), [new TeamRef('x' . $sales->getId())]));
        // The member rows of another user (a look-alike user id) are not the actor's.
        $other     = $this->user('u1', 'leo');
        $directory = $this->directory([$sales], [new TaskBoardTeamMember($sales, $other, TaskBoardTeamRole::Manager)], ['ana' => $ana]);
        self::assertSame([], $directory->teamsOf(TenantRef::default(), new ActorRef('ana')));
        // A user without an id, or with an empty one.
        $directory = $this->directory([], [], ['ana' => new class {
        }, 'leo' => $this->user('', 'leo'), 'mia' => $this->user(7, 'mia')]);
        self::assertSame([], $directory->teamsOf(TenantRef::default(), new ActorRef('ana')));
        self::assertSame([], $directory->teamsOf(TenantRef::default(), new ActorRef('leo')));
        self::assertSame([], $directory->teamsOf(TenantRef::default(), new ActorRef('mia')));
        $stringable = $this->user(new class implements Stringable {
            public function __toString(): string
            {
                return 'u9';
            }
        }, 'max');
        $team      = new Team('Nine');
        $directory = $this->directory([$team], [new TaskBoardTeamMember($team, $stringable, TaskBoardTeamRole::Member)], ['max' => $stringable]);
        self::assertCount(1, $directory->teamsOf(TenantRef::default(), new ActorRef('max')));
    }

    public function testTheLimitsTruncateWithAWarning(): void
    {
        $teams = [];
        for ($i = 0; $i < 502; ++$i) {
            $teams[] = new Team('T' . str_repeat('0', 4 - strlen((string) $i)) . $i);
        }
        $long    = new Team(str_repeat('é', 200));
        $members = [];
        for ($i = 0; $i < 1002; ++$i) {
            $members[] = new TaskBoardTeamMember($teams[0], $this->user('u' . $i, 'p' . $i), TaskBoardTeamRole::Member);
        }
        $directory = $this->directory([...$teams, $long], $members, []);
        $answer    = $directory->teams(TenantRef::default());
        self::assertCount(500, $answer);
        self::assertCount(1000, $directory->membersOf(TenantRef::default(), [new TeamRef($teams[0]->getId())])[$teams[0]->getId()]);
        self::assertCount(2, $this->warnings);
        $named = $this->directory([$long], [], []);
        self::assertSame(120, mb_strlen($named->teams(TenantRef::default())[0]->name->value), 'a long TaskBoard name is cut to the kit\'s 120 characters');
    }

    /**
     * @param list<Team> $teams
     * @param list<TaskBoardTeamMember> $members
     * @param array<string, object> $users actor id => TaskBoard user
     */
    private function directory(array $teams, array $members, array $users, bool $loose = false): TaskBoardCrmTeamDirectory
    {
        $teamRepository = $this->createMock(ObjectRepository::class);
        $teamRepository->method('findBy')->willReturnCallback(static function (array $criteria) use ($teams, $loose): array {
            if (!isset($criteria['id'])) {
                return $teams;
            }

            return $loose ? $teams : array_values(array_filter($teams, static fn (Team $t): bool => in_array($t->getId(), (array) $criteria['id'], true)));
        });
        $memberRepository = $this->createMock(ObjectRepository::class);
        $memberRepository->method('findBy')->willReturnCallback(static fn (array $criteria): array => $loose ? $members : array_values(array_filter($members, static fn (TaskBoardTeamMember $m): bool => in_array($m->getTeam()->getId(), (array) $criteria['team'], true))));
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getRepository')->willReturnCallback(static fn (string $class): ObjectRepository => $class === Team::class ? $teamRepository : $memberRepository);
        $byUser = new class($members) implements TeamMemberRepositoryInterface {
            /**
             * @param list<TaskBoardTeamMember> $members
             */
            public function __construct(private array $members)
            {
            }

            public function findByUserId(string $userId): array
            {
                return array_values(array_filter($this->members, static function (TaskBoardTeamMember $m) use ($userId): bool {
                    $user = $m->getUser();
                    $id   = method_exists($user, 'getId') ? $user->getId() : null;

                    return (is_string($id) || is_int($id) || $id instanceof Stringable) && (string) $id === $userId;
                }));
            }

            public function findMembersManagedBy(string $managerUserId): array
            {
                return [];
            }

            public function isManagerOf(string $managerUserId, string $memberUserId): bool
            {
                return false;
            }
        };
        $resolver = new class($users) implements CrmTaskBoardUserResolverInterface {
            /**
             * @param array<string, object> $users
             */
            public function __construct(private array $users)
            {
            }

            public function user(TenantRef $tenant, ActorRef $actor): ?object
            {
                return $this->users[$actor->value] ?? null;
            }
        };
        $warnings = &$this->warnings;
        $logger   = new class(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        }) extends AbstractLogger {

            /**
             * @param Closure(string): void $record
             */
            public function __construct(private Closure $record)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->record)((string) $message);
            }
        };

        return new TaskBoardCrmTeamDirectory($doctrine, $byUser, $resolver, (new IdentifierActorResolver())->idOf(...), $logger);
    }

    private function user(int|string|Stringable $id, string $identifier): UserInterface
    {
        return new class($id, $identifier) implements UserInterface {
            public function __construct(private int|string|Stringable $id, private string $identifier)
            {
            }

            public function getId(): int|string|Stringable
            {
                return $this->id;
            }

            public function getRoles(): array
            {
                return ['ROLE_USER'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return $this->identifier === '' ? 'x' : $this->identifier;
            }
        };
    }
}
