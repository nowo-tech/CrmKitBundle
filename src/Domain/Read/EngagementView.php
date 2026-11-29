<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;

/**
 * A logged call, meeting or e-mail (0.11.0). Text values are plain text (print them escaped).
 */
final readonly class EngagementView
{
    /**
     * @param string|null $subjectLabel the primary record's label when it is not the record the feed is about
     * @param list<AttendeeView> $attendees a meeting's people the viewer may see (members by name, contacts they may view)
     * @param ActivityVisibility $visibility (0.15.0) who sees the details
     * @param bool $redacted (0.15.0) the viewer is not the author of a non-`shared` activity: `title` (unless
     *                       `subject_shared`), `body` and `place` are null; show the neutral row
     *                       `activity_log.private.<kind>_<direction>`
     * @param bool $systemAuthor (0.15.0) a system actor logged it: `authorName` is its label
     */
    public function __construct(
        public string $id,
        public ActivityKind $kind,
        public SubjectType $subjectType,
        public string $subjectId,
        public ?string $subjectLabel,
        public DateTimeImmutable $occurredAt,
        public ?DateTimeImmutable $endsAt,
        public ?string $timezone,
        public ?string $title,
        public ?string $body,
        public ?ActivityDirection $direction,
        public ?string $outcome,
        public ?int $durationMinutes,
        public ?string $place,
        public bool $placeIsUrl,
        public bool $cancelled,
        public int $sequence,
        public array $attendees,
        public ?string $authorId,
        public ?string $authorName,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ActivityVisibility $visibility = ActivityVisibility::Shared,
        public bool $redacted = false,
        public bool $systemAuthor = false,
    ) {
    }
}
