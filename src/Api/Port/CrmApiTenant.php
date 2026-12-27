<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Port;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Value\ExactId;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function mb_substr;
use function preg_match;
use function preg_replace;
use function trim;

/**
 * One tenant (organisation) of {@see CrmApiTenantDirectoryInterface} (0.22.0, `tenants.list`): the tenant the other
 * operations take, a stable slug-like `key` the host chooses (1–128 bytes, no control, format or edge whitespace
 * characters) and the display `name`, cut to {@see self::MAX_NAME} characters without control or format characters
 * (runs of spaces become one). Nothing else crosses the port.
 */
final readonly class CrmApiTenant
{
    /** Longest name kept, in characters. */
    public const MAX_NAME = 200;

    /** The display name (sanitised). */
    public string $name;

    /**
     * @throws InvalidArgumentException when the key is malformed or nothing printable is left of the name
     */
    public function __construct(public TenantRef $tenant, public string $key, string $name)
    {
        // Format characters (ZWSP, bidi marks) go; controls, separators and runs of spaces become one space.
        $clean = preg_match('//u', $name) === 1 ? trim(mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', (string) preg_replace('/\p{Cf}+/u', '', $name))), 0, self::MAX_NAME)) : '';
        if (!ExactId::isValid($key) || $clean === '') {
            throw new InvalidArgumentException('A tenant of the directory has a key of 1-128 bytes without control, format or edge whitespace characters and a printable name.');
        }
        $this->name = $clean;
    }
}
