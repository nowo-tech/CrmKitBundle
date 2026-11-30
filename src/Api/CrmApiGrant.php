<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api;

use function in_array;

/**
 * What an API token grants (0.3.0): a level and three separate ticks (amounts, consents, "agents may delete and
 * archive"). Each tick is also checked against the person's own permission ({@see CrmApiCapability}). **(0.17.0)** The
 * operations outside the default token capabilities ({@see CrmApiOperation::explicitOnly()}: the period close and
 * reopen) are covered only when the host lists them in `$operations`.
 */
final readonly class CrmApiGrant
{
    /**
     * @param bool $amounts `amounts.view`
     * @param bool $consents the consents gate
     * @param bool $destructive trash operations
     * @param list<string> $operations explicitly listed operation names (0.17.0: `forecast.period.close`,
     *                                 `forecast.period.reopen`); anything else listed here grants nothing
     */
    public function __construct(
        public CrmApiLevel $level,
        public bool $amounts = false,
        public bool $consents = false,
        public bool $destructive = false,
        public array $operations = [],
    ) {
    }

    /**
     * Whether the host listed the operation explicitly (compared exactly).
     */
    public function lists(CrmApiOperation $operation): bool
    {
        return in_array($operation->value, $this->operations, true);
    }
}
