<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

/**
 * A team of the host's directory (0.17.0): its reference and its name. No members or e-mail addresses.
 */
final readonly class CrmTeam
{
    /**
     * Wires the team.
     */
    public function __construct(public TeamRef $ref, public TeamName $name)
    {
    }
}
