<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Enum\ActivityDirection;
use Nowo\CrmKitBundle\Domain\Enum\ActivityKind;
use Nowo\CrmKitBundle\Domain\Enum\ActivityVisibility;
use Nowo\CrmKitBundle\Domain\Service\EngagementInput;

use function in_array;
use function is_string;

/**
 * A new logged activity (0.21.0, `crm_activity_log`): a call, a meeting or an e-mail with the values of the web's log
 * form. This class checks the shape only (types, known enum values, generous length caps); the activity rules are the
 * web's (EngagementService: required title of a meeting or an e-mail, direction of a call or an e-mail, `activities.
 * call_outcomes` keys, duration 0–1440, meeting slot and IANA zone, place, excerpt, visibility of calls and e-mails
 * only) and come back as 422 `INPUT_004` per field. `title`, `body` and `place` are untrusted text. No attendees in
 * this release.
 */
final readonly class CrmApiActivityDraft implements CrmApiInput
{
    /** The kinds the API logs. */
    public const KINDS = ['call', 'meeting', 'email'];

    /** The accepted fields. */
    public const FIELDS = ['kind', 'occurred_at', 'title', 'body', 'direction', 'outcome', 'duration_minutes', 'ends_at', 'timezone', 'place', 'visibility'];

    /**
     * Wires the draft.
     */
    public function __construct(
        public ActivityKind $kind,
        public DateTimeImmutable $occurredAt,
        public ?string $title = null,
        public ?string $body = null,
        public ?ActivityDirection $direction = null,
        public ?string $outcome = null,
        public ?int $durationMinutes = null,
        public ?DateTimeImmutable $endsAt = null,
        public ?string $timezone = null,
        public ?string $place = null,
        public ?ActivityVisibility $visibility = null,
    ) {
    }

    /**
     * From an input array (the {@see self::FIELDS}); the subject comes from the path or the tool's arguments.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, self::FIELDS);
        $kind = $data['kind'] ?? null;
        if ($kind === null) {
            throw CrmApiRefusal::missing('kind');
        }
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw CrmApiRefusal::malformed('kind');
        }

        return new self(
            ActivityKind::from($kind),
            CrmApiDealFields::instant($data, 'occurred_at') ?? throw CrmApiRefusal::missing('occurred_at'),
            CrmApiFields::text($data, 'title', 400),
            CrmApiFields::text($data, 'body', 20000),
            self::enum($data, 'direction', ActivityDirection::class),
            CrmApiFields::text($data, 'outcome', 64),
            CrmApiFields::int($data, 'duration_minutes', -2147483648, 2147483647),
            CrmApiDealFields::instant($data, 'ends_at'),
            CrmApiFields::text($data, 'timezone', 64),
            CrmApiFields::text($data, 'place', 400),
            self::enum($data, 'visibility', ActivityVisibility::class),
        );
    }

    /**
     * The service's input.
     */
    public function input(): EngagementInput
    {
        return new EngagementInput($this->kind, $this->occurredAt, $this->title, $this->body, $this->direction, $this->outcome, $this->durationMinutes, $this->endsAt, $this->timezone, $this->place, [], false, $this->visibility);
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return [
            'kind'             => $this->kind->value,
            'occurred_at'      => $this->occurredAt->format('Y-m-d\TH:i:s.uP'),
            'title'            => $this->title,
            'body'             => $this->body,
            'direction'        => $this->direction?->value,
            'outcome'          => $this->outcome,
            'duration_minutes' => $this->durationMinutes,
            'ends_at'          => $this->endsAt?->format('Y-m-d\TH:i:s.uP'),
            'timezone'         => $this->timezone,
            'place'            => $this->place,
            'visibility'       => $this->visibility?->value,
        ];
    }

    /**
     * A backed enum value, null when absent or null.
     *
     * @template T of ActivityDirection|ActivityVisibility
     *
     * @param array<array-key, mixed> $data
     * @param class-string<T> $enum
     *
     * @return T|null
     */
    private static function enum(array $data, string $key, string $enum): ActivityDirection|ActivityVisibility|null
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw CrmApiRefusal::malformed($key);
    }
}
