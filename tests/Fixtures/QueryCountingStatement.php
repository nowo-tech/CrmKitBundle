<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * Statement of {@see QueryCounter}: every bound value goes to the {@see QueryLog}, with the statement it belongs to,
 * so a test proves what a query filtered on.
 */
final class QueryCountingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly QueryLog $log, private readonly int $index)
    {
        parent::__construct($statement);
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->log->bind($this->index, $value);
        parent::bindValue($param, $value, $type);
    }
}
