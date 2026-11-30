<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures\HubSpot;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * A logger that keeps every record (0.17.0, the HubSpot goals and teams leak test): level, message and context.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, string, array<array-key, mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
