<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotActivity;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;

use function array_values;
use function count;
use function in_array;
use function str_starts_with;
use function substr;

/**
 * What a HubSpot import reads (0.10.0): the objects (at least one; contacts imply companies, which are read first so
 * that a contact's company resolves) and up to 50 lists whose members get a tag. 0.12.0: the engagements too (notes,
 * calls, meetings, tasks), read after the objects; an import may read engagements only (they attach to records an
 * earlier run imported). 0.14.0: the catalogue (products, then line items) after the engagements; an import may read
 * the catalogue only.
 */
final readonly class HubSpotImportScope
{
    /** Most lists per import. */
    public const MAX_LISTS = 50;

    /** 0.17.0: the column of the teams. */
    public const TEAMS = 'forecast:teams';

    /** 0.17.0: the column of the goals. */
    public const GOALS = 'forecast:goals';

    /** @var list<HubSpotObject> in reading order (companies first) */
    public array $objects;

    /** @var list<HubSpotObjectId> */
    public array $lists;

    /** @var list<HubSpotActivity> in reading order (0.12.0) */
    public array $activities;

    /** @var list<HubSpotCatalog> in reading order (0.14.0: products first) */
    public array $catalog;

    /**
     * @param list<HubSpotObject> $objects
     * @param list<HubSpotObjectId> $lists distinct list ids
     * @param list<HubSpotActivity> $activities 0.12.0: the engagements to read
     * @param list<HubSpotCatalog> $catalog 0.14.0: the catalogue objects to read
     * @param bool $teams 0.17.0 (T061): the owners' teams (mapped to host teams)
     * @param bool $goals 0.17.0 (T061): the goal targets
     */
    public function __construct(array $objects, array $lists = [], array $activities = [], array $catalog = [], public bool $teams = false, public bool $goals = false)
    {
        if ($objects === [] && $activities === [] && $catalog === [] && !$teams && !$goals) {
            throw new InvalidArgumentException('A HubSpot import reads at least one object.');
        }
        if (count($lists) > self::MAX_LISTS) {
            throw new InvalidArgumentException('A HubSpot import reads at most 50 lists.');
        }
        $ordered = [];
        foreach (HubSpotObject::cases() as $object) {
            if (in_array($object, $objects, true) || ($object === HubSpotObject::Company && in_array(HubSpotObject::Contact, $objects, true))) {
                $ordered[] = $object;
            }
        }
        $seen = [];
        foreach ($lists as $list) {
            if (isset($seen[$list->value])) {
                throw new InvalidArgumentException('A list is read once.');
            }
            $seen[$list->value] = true;
        }
        $kinds = [];
        foreach (HubSpotActivity::cases() as $activity) {
            if (in_array($activity, $activities, true)) {
                $kinds[] = $activity;
            }
        }
        $this->objects    = $ordered;
        $this->lists      = array_values($lists);
        $this->activities = $kinds;
        $ordered          = [];
        foreach (HubSpotCatalog::cases() as $kind) {
            if (in_array($kind, $catalog, true)) {
                $ordered[] = $kind;
            }
        }
        $this->catalog = $ordered;
    }

    /**
     * The record type the import is filed under: the first object's, else contacts (an engagements-only import).
     */
    public function subjectType(): SubjectType
    {
        return ($this->objects[0] ?? HubSpotObject::Contact)->subjectType();
    }

    /**
     * Whether the object is read.
     */
    public function reads(HubSpotObject $object): bool
    {
        return in_array($object, $this->objects, true);
    }

    /**
     * The scope as the import's `columns`: the object values, then `list:<id>`, then `activity:<kind>` (0.12.0), then
     * `catalog:<kind>` (0.14.0), then `forecast:teams` and `forecast:goals` (0.17.0).
     *
     * @return list<string>
     */
    public function columns(): array
    {
        $columns = [];
        foreach ($this->objects as $object) {
            $columns[] = $object->value;
        }
        foreach ($this->lists as $list) {
            $columns[] = 'list:' . $list->value;
        }
        foreach ($this->activities as $activity) {
            $columns[] = 'activity:' . $activity->value;
        }
        foreach ($this->catalog as $kind) {
            $columns[] = 'catalog:' . $kind->value;
        }
        if ($this->teams) {
            $columns[] = self::TEAMS;
        }
        if ($this->goals) {
            $columns[] = self::GOALS;
        }

        return $columns;
    }

    /**
     * The scope stored as an import's `columns`.
     *
     * @param list<string> $columns
     *
     * @throws InvalidArgumentException
     */
    public static function fromColumns(array $columns): self
    {
        $objects    = [];
        $lists      = [];
        $activities = [];
        $catalog    = [];
        $teams      = false;
        $goals      = false;
        foreach ($columns as $column) {
            if ($column === self::TEAMS || $column === self::GOALS) {
                $teams = $teams || $column === self::TEAMS;
                $goals = $goals || $column === self::GOALS;

                continue;
            }
            if (str_starts_with($column, 'list:')) {
                $lists[] = new HubSpotObjectId(substr($column, 5));

                continue;
            }
            if (str_starts_with($column, 'activity:')) {
                $activities[] = HubSpotActivity::tryFrom(substr($column, 9)) ?? throw new InvalidArgumentException('Unknown HubSpot activity.');

                continue;
            }
            if (str_starts_with($column, 'catalog:')) {
                $catalog[] = HubSpotCatalog::tryFrom(substr($column, 8)) ?? throw new InvalidArgumentException('Unknown HubSpot catalogue object.');

                continue;
            }
            $objects[] = HubSpotObject::tryFrom($column) ?? throw new InvalidArgumentException('Unknown HubSpot object.');
        }

        return new self($objects, $lists, $activities, $catalog, $teams, $goals);
    }
}
