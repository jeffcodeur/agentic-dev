<?php

declare(strict_types=1);

namespace AgenticDev\Integrations;

use AgenticDev\Integrations\ClaudeCode\ClaudeCodeIntegration;
use AgenticDev\Integrations\Contracts\Integration;
use AgenticDev\Integrations\Cursor\CursorIntegration;
use AgenticDev\Integrations\Shared\SharedIntegration;

final class IntegrationRegistry
{
    /** @var array<string, Integration> */
    private array $integrations = [];

    public function __construct(Integration ...$integrations)
    {
        foreach ($integrations as $i) {
            $this->integrations[$i->id()] = $i;
        }
    }

    public static function defaults(): self
    {
        return new self(new ClaudeCodeIntegration(), new CursorIntegration());
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->integrations);
    }

    public function has(string $id): bool
    {
        return isset($this->integrations[$id]);
    }

    /**
     * Fichiers à déposer pour les intégrations demandées (+ fichiers partagés).
     *
     * @param list<string> $ids
     *
     * @return list<GeneratedFile>
     */
    public function files(array $ids, IntegrationContext $context): array
    {
        $files = (new SharedIntegration())->files($context);
        foreach ($ids as $id) {
            $integration = $this->integrations[$id] ?? throw new \InvalidArgumentException("Intégration inconnue « {$id} » (disponibles : " . implode(', ', $this->ids()) . ').');
            array_push($files, ...$integration->files($context));
        }

        return $files;
    }
}
