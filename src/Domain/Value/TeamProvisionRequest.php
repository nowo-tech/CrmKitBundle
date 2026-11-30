<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function preg_match;

/**
 * What the HubSpot import asks a host provisioner to ensure (0.17.0, T061, Q-G-3): the external key
 * `hubspot:<account id>:<team id>` (the host's idempotency key) and the team's name.
 */
final readonly class TeamProvisionRequest
{
    /** The external key's shape. */
    public const KEY_PATTERN = '/\Ahubspot:[0-9]{1,20}:[0-9]{1,32}\z/D';

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $externalKey, public TeamName $name)
    {
        if (preg_match(self::KEY_PATTERN, $externalKey) !== 1) {
            throw new InvalidArgumentException('A team provision key is hubspot:<account id>:<team id>.');
        }
    }
}
