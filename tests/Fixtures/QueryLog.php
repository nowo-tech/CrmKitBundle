<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use function count;

/**
 * The statements {@see QueryCounter} saw (one shared log: DoctrineBundle gives every connection its own middleware
 * instance), so a test proves how many queries a call makes.
 */
final class QueryLog
{
    /** @var list<string> */
    public array $sql = [];

    /** @var array<int, list<mixed>> values bound to each statement, keyed by its index in `$sql` */
    public array $values = [];

    public function record(string $sql): void
    {
        $this->sql[] = $sql;
    }

    /** Index of the last recorded statement. */
    public function last(): int
    {
        return count($this->sql) - 1;
    }

    public function bind(int $index, mixed $value): void
    {
        $this->values[$index][] = $value;
    }

    /**
     * Statements recorded since the last call with the values bound to each, and forgets them.
     *
     * @return list<array{string, list<mixed>}>
     */
    public function takeWithValues(): array
    {
        $out = [];
        foreach ($this->sql as $i => $sql) {
            $out[] = [$sql, $this->values[$i] ?? []];
        }
        $this->sql    = [];
        $this->values = [];

        return $out;
    }

    /**
     * Statements recorded since the last call, and forgets them.
     *
     * @return list<string>
     */
    public function take(): array
    {
        [$sql, $this->sql] = [$this->sql, []];
        $this->values      = [];

        return $sql;
    }
}
