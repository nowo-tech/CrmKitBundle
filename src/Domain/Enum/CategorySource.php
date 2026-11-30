<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Enum;

/**
 * Where a deal's effective forecast category comes from (0.17.0): the stage's mapping (or `pipeline` when the stage is
 * not mapped, Q-G-5), a person's override, or the outcome (won ⇒ `closed`).
 */
enum CategorySource: string
{
    case Stage    = 'stage';
    case Override = 'override';
    case Outcome  = 'outcome';
}
