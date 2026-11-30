<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Exception;

use InvalidArgumentException;
use RuntimeException;

use function preg_match;

/**
 * A host team provisioner's refusal (0.17.0, T061, B-4): the confirming person may not create or change teams in the
 * tenant. Carries a code only (never host text). The HubSpot import records the row outcome `team_provision_denied`
 * and goes on; any other exception of a provisioner pauses the import (`hubspot_team_provision_failed`).
 */
final class TeamProvisionDenied extends RuntimeException implements CrmException
{
    /** The code's shape. */
    public const CODE_PATTERN = '/\A[a-z][a-z0-9_]{0,39}\z/D';

    /**
     * @param string $reasonCode a short code such as `not_allowed`
     *
     * @throws InvalidArgumentException a malformed code
     */
    public function __construct(public readonly string $reasonCode = 'not_allowed')
    {
        if (preg_match(self::CODE_PATTERN, $reasonCode) !== 1) {
            throw new InvalidArgumentException('A team provision refusal code is 1-40 of a-z, 0-9 and "_", starting with a letter.');
        }
        parent::__construct('Team provisioning refused: ' . $reasonCode . '.');
    }
}
