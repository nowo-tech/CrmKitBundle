<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Engagement;

use Nowo\CrmKitBundle\Application\Engagement\Port\EngagementStoreInterface;
use Nowo\CrmKitBundle\Application\Port\ExternalRefHooksInterface;
use Nowo\CrmKitBundle\Domain\Model\Engagement\Engagement;
use Nowo\CrmKitBundle\Domain\Model\Engagement\EngagementSubject;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

/**
 * The subject rows of activities about to be removed (0.16.2), for {@see EngagementService::delete()} /
 * `removeBySource()` and the housekeeping removals (purge, erasure).
 *
 * The invariant: another unit can add a subject row to an existing activity in two ways only.
 * - A hand-off gives a company row to a keyed twin ({@see CompanySourceTwins}), without the twin's primary record lock.
 * - A HubSpot re-import (`HubSpotEngagementWriter::update()` → `associate()`) adds contact and company rows to a call
 *   or meeting it made earlier, which has a HubSpot reference. It holds the primary record lock, but on MySQL /
 *   MariaDB at REPEATABLE READ the removing unit's snapshot is taken by its first read, before its own record lock
 *   (audit ZEZ-L1), so a plain read after the wait would miss the row the re-import committed meanwhile.
 *
 * Every other writer of subject rows (a page's edit, a merge that re-points or removes rows) changes only existing
 * rows, and a removal by id hits the current row. So the rows of activities with a source key (audit ZET-v-L3) and of
 * activities with a HubSpot reference (ZEZ-L1, only while the HubSpot import is on) are read with a locking read,
 * which returns the latest committed rows. The others are read plainly (audit ZET-v2-L1): a locking read of the newest
 * activity would hold the gap at the end of `crm_engagement_subject_unique` (no tenant prefix, time-ordered ids), where
 * every new activity of every tenant inserts its subject rows. Stateless.
 *
 * Attendee rows are not covered here: a page's edit replaces them and a re-import adds a new contact's row, so the
 * removal paths delete them with a current-read statement instead ({@see EngagementStoreInterface::deleteAttendeesOf()},
 * 0.17.0, audit ZEZ-v-L1).
 *
 * @internal
 */
final class RemovalSubjectRows
{
    /**
     * The subject rows by activity id.
     *
     * @param list<Engagement> $rows
     *
     * @return array<string, list<EngagementSubject>>
     */
    public static function of(EngagementStoreInterface $store, TenantRef $tenant, array $rows, ?ExternalRefHooksInterface $refs): array
    {
        $locked = [];
        $plain  = [];
        foreach ($rows as $row) {
            if ($row->getSourceKey() !== null) {
                $locked[] = $row->getId();
            } else {
                $plain[] = $row->getId();
            }
        }
        $imported = $plain !== [] && $refs instanceof ExternalRefHooksInterface ? $refs->referencedEngagements($tenant, $plain) : [];
        if ($imported !== []) {
            $rest = [];
            foreach ($plain as $id) {
                if (isset($imported[$id])) {
                    $locked[] = $id;
                } else {
                    $rest[] = $id;
                }
            }
            $plain = $rest;
        }

        return $store->subjectsOf($tenant, $locked, lock: true) + $store->subjectsOf($tenant, $plain);
    }
}
