<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Service\EngagementJobLoggerInterface;

/**
 * Who a server-side job writes an activity as (0.15.0, {@see EngagementJobLoggerInterface}):
 *
 * - {@see self::person()}: a host person (the author, owner checks with `edit` through the explicit-actor access check),
 *   optionally `via` a system actor (the timeline and the audit then read "… via ‹label›");
 * - {@see self::system()}: a system actor (no person; shown by its label, trusted server-side input, no permission
 *   check).
 *
 * Built by host code only, never from HTTP input.
 */
final readonly class ActivityActor
{
    /**
     * Use the named constructors.
     */
    private function __construct(public ?ActorRef $person, public ?SystemActor $system)
    {
    }

    /**
     * A person, optionally acting through a system actor.
     *
     * @throws InvalidArgumentException when the id is reserved (the anonymised placeholder or a `system:` id)
     */
    public static function person(ActorRef $person, ?SystemActor $via = null): self
    {
        if (ActorRef::isReserved($person->value)) {
            throw new InvalidArgumentException('A reserved id is never an activity actor.');
        }

        return new self($person, $via);
    }

    /**
     * A system actor alone (no person).
     */
    public static function system(SystemActor $system): self
    {
        return new self(null, $system);
    }

    /**
     * Whether no person is behind the write.
     */
    public function isSystem(): bool
    {
        return !$this->person instanceof ActorRef;
    }

    /**
     * The stored author id: the person's, else `system:<key>`.
     */
    public function id(): string
    {
        return $this->person instanceof ActorRef ? $this->person->value : SystemActor::PREFIX . $this->system?->key;
    }
}
