<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

use Nowo\CrmKitBundle\Domain\Value\ActorRef;

/**
 * Who sees the details of a logged call or e-mail (0.15.0). Meetings are always `shared`.
 *
 * - `shared` (default; every activity logged before 0.15.0 and from the pages): everyone who may view the record sees
 *   it all;
 * - `subject_shared`: everyone sees the title (an e-mail's subject); only the author person sees the body (excerpt)
 *   and any link;
 * - `owner_only`: only the author person sees the title, body and links; everyone else sees a neutral row
 *   ("E-mail received (private)", translation `activity_log.private.<kind>_<direction>`), still counted.
 *
 * The author person is the person the activity was logged as (never a system actor): a non-`shared` visibility needs
 * one. Only that person may change it.
 */
enum ActivityVisibility: string
{
    case Shared        = 'shared';
    case SubjectShared = 'subject_shared';
    case OwnerOnly     = 'owner_only';

    /**
     * Whether a viewer who is not the author sees the title.
     */
    public function showsTitle(): bool
    {
        return $this !== self::OwnerOnly;
    }

    /**
     * Whether a viewer who is not the author sees the body and links.
     */
    public function showsBody(): bool
    {
        return $this === self::Shared;
    }

    /**
     * Whether a viewer sees every detail: always for `shared`; otherwise only the author person. A missing,
     * anonymised or system author is nobody (the row stays neutral for everyone), and a missing or reserved viewer id
     * never matches.
     */
    public function reveals(?string $author, ?string $viewer): bool
    {
        return $this === self::Shared || ($author !== null && $viewer !== null && !ActorRef::isReserved($author) && !ActorRef::isReserved($viewer) && $author === $viewer);
    }
}
