<?php

declare(strict_types=1);

namespace AgenticDev\Core\Tasks;

final class Task
{
    public const PENDING = 'pending';
    public const IN_PROGRESS = 'in_progress';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const BLOCKED = 'blocked';
    public const SKIPPED = 'skipped';

    public const STATUSES = [self::PENDING, self::IN_PROGRESS, self::DONE, self::FAILED, self::BLOCKED, self::SKIPPED];

    /**
     * @param list<string> $dependsOn
     * @param list<string> $acceptance
     * @param list<string> $deliverables
     * @param list<string> $requires     preuves exigées pour clôturer (checks | deliverables)
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $agent,
        public array $dependsOn = [],
        public int $priority = 0,
        public array $acceptance = [],
        public array $deliverables = [],
        public string $status = self::PENDING,
        public int $attempts = 0,
        public string $result = '',
        public ?string $startedAt = null,
        public ?string $finishedAt = null,
        public bool $developer = false,
        public array $requires = [],
        public int $reopened = 0,
    ) {
    }

    public function isSatisfied(): bool
    {
        return $this->status === self::DONE || $this->status === self::SKIPPED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'agent' => $this->agent,
            'depends_on' => $this->dependsOn,
            'priority' => $this->priority,
            'acceptance' => $this->acceptance,
            'deliverables' => $this->deliverables,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'result' => $this->result,
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'developer' => $this->developer,
            'requires' => $this->requires,
            'reopened' => $this->reopened,
        ];
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(
            id: (string) $d['id'],
            title: (string) ($d['title'] ?? $d['id']),
            agent: (string) ($d['agent'] ?? ''),
            dependsOn: array_values(array_map('strval', (array) ($d['depends_on'] ?? []))),
            priority: (int) ($d['priority'] ?? 0),
            acceptance: array_values(array_map('strval', (array) ($d['acceptance'] ?? []))),
            deliverables: array_values(array_map('strval', (array) ($d['deliverables'] ?? []))),
            status: (string) ($d['status'] ?? self::PENDING),
            attempts: (int) ($d['attempts'] ?? 0),
            result: (string) ($d['result'] ?? ''),
            startedAt: isset($d['started_at']) ? (string) $d['started_at'] : null,
            finishedAt: isset($d['finished_at']) ? (string) $d['finished_at'] : null,
            developer: (bool) ($d['developer'] ?? false),
            requires: array_values(array_map('strval', (array) ($d['requires'] ?? []))),
            reopened: (int) ($d['reopened'] ?? 0),
        );
    }
}
