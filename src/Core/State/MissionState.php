<?php

declare(strict_types=1);

namespace AgenticDev\Core\State;

final class MissionState
{
    public const ACTIVE = 'active';
    public const BLOCKED = 'blocked';
    public const COMPLETED = 'completed';

    private const HISTORY_LIMIT = 200;

    /**
     * @param array<string, bool>              $flags
     * @param array<string, mixed>             $options
     * @param list<string>                     $agentsUsed
     * @param list<string>                     $blockers
     * @param list<array<string, string>>      $history
     */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $workflow,
        public readonly string $description,
        public readonly string $createdAt,
        public string $updatedAt,
        public string $status = self::ACTIVE,
        public ?string $phase = null,
        public array $flags = [],
        public array $options = [],
        public array $agentsUsed = [],
        public array $blockers = [],
        public string $nextAction = '',
        public array $history = [],
        public ?string $baseRef = null,
        public bool $baseDirty = false,
    ) {
    }

    public function log(string $at, string $event, string $detail = ''): void
    {
        $this->history[] = ['at' => $at, 'event' => $event, 'detail' => mb_substr($detail, 0, 300)];
        if (count($this->history) > self::HISTORY_LIMIT) {
            $this->history = array_slice($this->history, -self::HISTORY_LIMIT);
        }
        $this->updatedAt = $at;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'workflow' => $this->workflow,
            'description' => $this->description,
            'status' => $this->status,
            'phase' => $this->phase,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'flags' => $this->flags,
            'options' => $this->options,
            'agents_used' => $this->agentsUsed,
            'blockers' => $this->blockers,
            'next_action' => $this->nextAction,
            'history' => $this->history,
            'base_ref' => $this->baseRef,
            'base_dirty' => $this->baseDirty,
        ];
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(
            id: (string) $d['id'],
            kind: (string) ($d['kind'] ?? 'feature'),
            workflow: (string) ($d['workflow'] ?? $d['kind'] ?? 'feature'),
            description: (string) ($d['description'] ?? ''),
            createdAt: (string) ($d['created_at'] ?? ''),
            updatedAt: (string) ($d['updated_at'] ?? ''),
            status: (string) ($d['status'] ?? self::ACTIVE),
            phase: isset($d['phase']) ? (string) $d['phase'] : null,
            flags: array_map('boolval', (array) ($d['flags'] ?? [])),
            options: (array) ($d['options'] ?? []),
            agentsUsed: array_values(array_map('strval', (array) ($d['agents_used'] ?? []))),
            blockers: array_values(array_map('strval', (array) ($d['blockers'] ?? []))),
            nextAction: (string) ($d['next_action'] ?? ''),
            history: array_values((array) ($d['history'] ?? [])),
            baseRef: isset($d['base_ref']) ? (string) $d['base_ref'] : null,
            baseDirty: (bool) ($d['base_dirty'] ?? false),
        );
    }
}
