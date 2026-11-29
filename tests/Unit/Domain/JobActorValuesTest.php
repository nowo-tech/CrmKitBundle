<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Access\CrmCallerInterface;
use Nowo\CrmKitBundle\Application\Access\JobCaller;
use Nowo\CrmKitBundle\Application\CrmAccess;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\CrmPermission;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Port\CrmAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmFeatureGateInterface;
use Nowo\CrmKitBundle\Domain\Port\CrmTenantResolverInterface;
use Nowo\CrmKitBundle\Domain\Read\ActivityView;
use Nowo\CrmKitBundle\Domain\Value\ActivityActor;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceKey;
use Nowo\CrmKitBundle\Domain\Value\ActivitySourceMatch;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SubjectRef;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_fill;
use function mb_strlen;
use function str_repeat;

/**
 * 0.15.0: the job actor values (system actor, activity actor, source keys and matches, visibility) and the job caller.
 */
final class JobActorValuesTest extends TestCase
{
    public function testSystemActors(): void
    {
        $actor = new SystemActor('mail_linker', "  Mail\u{200B}\n linker  ");
        self::assertSame(['mail_linker', 'Mail linker', 'system:mail_linker'], [$actor->key, $actor->label, $actor->id()]);
        self::assertSame(100, mb_strlen((new SystemActor('a', str_repeat('x', 150)))->label));
        self::assertTrue(SystemActor::isSystemId('system:x'));
        self::assertFalse(SystemActor::isSystemId(null));
        self::assertFalse(SystemActor::isSystemId('ana'));
        self::assertTrue(ActorRef::isReserved('system:x'));
        self::assertTrue(ActorRef::isReserved(ActorRef::ANONYMISED));
        self::assertFalse(ActorRef::isReserved('systems'));
        foreach ([['Mail', 'x'], ['', 'x'], ['a b', 'x'], ['a', ' '], ['a', "\u{200B}"], ['a', "\xFF"]] as [$key, $label]) {
            try {
                new SystemActor($key, $label);
                self::fail($key . '/' . $label);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testActivityActorsSourceKeysAndMatches(): void
    {
        $system = ActivityActor::system(new SystemActor('linker', 'Linker'));
        self::assertTrue($system->isSystem());
        self::assertSame('system:linker', $system->id());
        $person = ActivityActor::person(new ActorRef('bob'), new SystemActor('linker', 'Linker'));
        self::assertFalse($person->isSystem());
        self::assertSame(['bob', 'linker'], [$person->id(), $person->system?->key]);
        self::assertSame('mail:AB_1-2.x', (new ActivitySourceKey('mail:AB_1-2.x'))->value);
        foreach (['', 'a b', str_repeat('a', 129), 'é'] as $bad) {
            try {
                new ActivitySourceKey($bad);
                self::fail($bad);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(['mbx:', []], [ActivitySourceMatch::prefix('mbx:')->prefix, ActivitySourceMatch::prefix('mbx:')->keys]);
        $keys = ActivitySourceMatch::keys([new ActivitySourceKey('a'), new ActivitySourceKey('b'), new ActivitySourceKey('a')]);
        self::assertSame([null, ['a', 'b']], [$keys->prefix, $keys->keys]);
        $this->expectException(InvalidArgumentException::class);
        ActivitySourceMatch::keys(array_fill(0, ActivitySourceMatch::MAX_KEYS + 1, new ActivitySourceKey('a')));
    }

    public function testTimelineActorLabels(): void
    {
        self::assertNull(ActivityView::actorLabel(null, ['token' => 'x'], []));
        self::assertSame('Mail linker', ActivityView::actorLabel('system:mail_linker', ['via' => 'job', 'token' => 'Mail linker'], ['system:mail_linker' => 'Not this']));
        self::assertNull(ActivityView::actorLabel('system:mail_linker', [], []));
        self::assertSame('Ana', ActivityView::actorLabel('ana', ['token' => 'Token'], ['ana' => 'Ana']));
        self::assertNull(ActivityView::actorLabel('bob', [], ['ana' => 'Ana']));
    }

    public function testVisibilityAndTheEntity(): void
    {
        self::assertSame([true, true, true, false, false, false], [ActivityVisibility::Shared->showsTitle(), ActivityVisibility::Shared->showsBody(), ActivityVisibility::SubjectShared->showsTitle(), ActivityVisibility::SubjectShared->showsBody(), ActivityVisibility::OwnerOnly->showsTitle(), ActivityVisibility::OwnerOnly->showsBody()]);
        $at = new DateTimeImmutable('2026-11-29 10:00');
        $e  = new Engagement('0190a000-0000-7000-8000-000000000001', 'acme', ActivityKind::Email, SubjectType::Contact, '0190a000-0000-7000-8000-000000000002', $at, 'bob', $at);
        self::assertSame([ActivityVisibility::Shared, null, null], [$e->getVisibility(), $e->getAuthorLabel(), $e->getSourceKey()]);
        $later = $at->modify('+1 hour');
        $e->changeVisibility(ActivityVisibility::Shared, $later);
        self::assertEquals($at, $e->getUpdatedAt(), 'no change, no new time');
        $e->changeVisibility(ActivityVisibility::OwnerOnly, $later);
        self::assertEquals($later, $e->getUpdatedAt());
        $e->markJob('Linker', 'k');
        self::assertSame(['Linker', 'k'], [$e->getAuthorLabel(), $e->getSourceKey()]);
    }

    public function testTheJobCaller(): void
    {
        $tenant  = new TenantRef('acme');
        $subject = SubjectRef::of(SubjectType::Contact, '0190a000-0000-7000-8000-000000000002');
        $plain   = $this->createStub(CrmAccessCheckerInterface::class);
        $person  = new JobCaller($tenant, ActivityActor::person(new ActorRef('bob')), $plain);
        self::assertFalse($person->isGranted(CrmPermission::Edit, $tenant, $subject), 'a checker without the explicit-actor check refuses');
        self::assertSame([], $person->visibleOwners($tenant, new ActorRef('bob')));
        self::assertNull($person->origin());
        $explicit = $this->createMock(CrmActorAccessCheckerInterface::class);
        $explicit->method('isGrantedTo')->willReturnCallback(static fn (ActorRef $a, CrmPermission $p): bool => $a->value === 'bob' && $p === CrmPermission::Edit);
        $person = new JobCaller($tenant, ActivityActor::person(new ActorRef('bob')), $explicit);
        self::assertTrue($person->isGranted(CrmPermission::Edit, $tenant, $subject));
        self::assertFalse($person->isGranted(CrmPermission::Manage, $tenant, $subject));
        self::assertFalse($person->isGranted(CrmPermission::Edit, new TenantRef('beta'), $subject), 'another tenant');
        self::assertSame([$subject->key() => true], $person->grantedSubjects(CrmPermission::Edit, $tenant, [$subject]));
        self::assertSame([], $person->grantedSubjects(CrmPermission::Manage, $tenant, [$subject]));

        $system = new JobCaller($tenant, ActivityActor::system(new SystemActor('linker', 'Linker')));
        self::assertTrue($system->isGranted(CrmPermission::Manage, $tenant));
        self::assertNull($system->visibleOwners($tenant, new ActorRef('x')));
        self::assertSame([], $system->visibleOwners(new TenantRef('beta'), new ActorRef('x')));
        self::assertSame(['job', 'linker', 'Linker'], [$system->origin()?->channel, $system->origin()?->tokenId, $system->origin()?->tokenName]);
        self::assertSame(['acme', 'system:linker'], [$system->tenant()->value, $system->actor()->value]);
        self::assertNull($system->hostContext());
        self::assertNull($system->selfOwners($tenant));
        $system->beginUnit();
        $system->endUnit(null);

        // The job context: only a bound job caller, never the anonymised placeholder, the gate checked.
        $gate = $this->createStub(CrmFeatureGateInterface::class);
        $gate->method('isEnabled')->willReturn(true);
        $access = new CrmAccess($this->createStub(CrmTenantResolverInterface::class), $gate, $plain, new MockClock('2026-11-29 10:00:00'));
        self::assertSame('system:linker', $access->bind($system)->job()->actor->value);
        foreach ([$access, $access->bind($this->createStub(CrmCallerInterface::class))] as $wrong) {
            try {
                $wrong->job();
                self::fail('no job caller');
            } catch (NotAvailableException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
