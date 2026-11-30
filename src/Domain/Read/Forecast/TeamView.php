<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Read\Forecast;

use Nowo\CrmKitBundle\Domain\Enum\TeamRole;
use Nowo\CrmKitBundle\Domain\Value\TeamRef;

/**
 * A team for pickers and filters (0.17.0): its ref and name, and the viewer's role in it (null: not a member).
 */
final readonly class TeamView
{
    /**
     * Wires the view.
     */
    public function __construct(
        public TeamRef $ref,
        public string $name,
        public ?TeamRole $role,
    ) {
    }
}
