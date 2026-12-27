<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\SystemActor;

use function is_string;

/**
 * A timeline entry.
 */
final readonly class ActivityView
{
    /**
     * @param string|null $subjectLabel the record when the entry is about another record than the page
     * @param array<string, bool|int|string|null> $params
     * @param bool $systemActor (0.15.0) the actor is a system actor: `actorName` is its label
     * @param string|null $authorId (0.22.0) the person id of the entry's actor; null for a system actor, an anonymised
     *                              person or no actor ({@see self::authorOf()})
     */
    public function __construct(
        public string $id,
        public SubjectType $subjectType,
        public string $subjectId,
        public ?string $subjectLabel,
        public ActivityKind $kind,
        public ?string $actorName,
        public array $params,
        public DateTimeImmutable $occurredAt,
        public bool $systemActor = false,
        public ?string $authorId = null,
    ) {
    }

    /**
     * The person id behind an entry's stored actor (0.22.0): the actor itself when it is a host person; null for no
     * actor, a system actor (`system:<key>`) and the anonymised placeholder. A host hides the entries of the authors
     * whose processing is restricted (GDPR Art. 18) by this id.
     */
    public static function authorOf(?string $actor): ?string
    {
        return $actor === null || ActorRef::isReserved($actor) ? null : $actor;
    }

    /**
     * The display name of an entry's actor (0.15.0): the directory's name of a person, the label a system actor's write
     * carried (its job origin's `token`), null when nobody is known.
     *
     * @param array<string, bool|int|string|null> $params
     * @param array<string, string|null> $names person id => name
     */
    public static function actorLabel(?string $actor, array $params, array $names): ?string
    {
        if ($actor === null) {
            return null;
        }
        $label = $params['token'] ?? null;

        return SystemActor::isSystemId($actor) ? (is_string($label) ? $label : null) : ($names[$actor] ?? null);
    }
}
