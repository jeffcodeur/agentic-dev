<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

final class Report
{
    /** @var list<Change> */
    public array $changes = [];

    /** @var list<string> */
    public array $backups = [];

    public function __construct(public readonly bool $dryRun)
    {
    }

    public function add(Change $change): void
    {
        $this->changes[] = $change;
    }

    /** @return list<Change> */
    public function of(string ...$actions): array
    {
        return array_values(array_filter($this->changes, static fn (Change $c): bool => in_array($c->action, $actions, true)));
    }

    public function hasConflicts(): bool
    {
        return $this->of(Change::CONFLICT) !== [];
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->changes as $c) {
            $counts[$c->action] = ($counts[$c->action] ?? 0) + 1;
        }

        return $counts;
    }
}
