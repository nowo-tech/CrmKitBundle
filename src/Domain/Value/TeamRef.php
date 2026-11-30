<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

/**
 * A team of the host's directory (0.17.0, `CrmTeamDirectoryInterface`). Opaque, compared byte for byte (REQ-SEC-006);
 * a host never reuses one for another team (B-6).
 */
final readonly class TeamRef
{
    use OpaqueRefTrait;
}
