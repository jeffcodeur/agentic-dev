<?php

declare(strict_types=1);

namespace AgenticDev\Core\Workflow;

use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Support\Json;

/** Charge et valide les workflows ; les répertoires du projet surchargent ceux du package. */
final class WorkflowEngine
{
    /** @var array<string, Workflow> */
    private array $workflows = [];

    public function __construct(private readonly AgentRegistry $agents)
    {
    }

    /** @param list<string> $directories ordre croissant de priorité */
    public static function fromDirectories(AgentRegistry $agents, array $directories): self
    {
        $engine = new self($agents);
        foreach ($directories as $dir) {
            $files = glob(rtrim($dir, '/') . '/*.json') ?: [];
            sort($files);
            foreach ($files as $file) {
                $engine->register(Workflow::fromArray(Json::readFile($file)));
            }
        }

        return $engine;
    }

    public function register(Workflow $workflow): void
    {
        foreach ($workflow->phases() as $phase) {
            if (!$this->agents->has($phase->agent)) {
                throw new \InvalidArgumentException("Workflow {$workflow->id}, phase {$phase->id} : agent inconnu « {$phase->agent} ».");
            }
        }
        $this->workflows[$workflow->id] = $workflow;
    }

    public function get(string $id): Workflow
    {
        return $this->workflows[$id] ?? throw new \OutOfBoundsException("Workflow inconnu : {$id}");
    }

    /** @return array<string, Workflow> */
    public function all(): array
    {
        return $this->workflows;
    }

    /**
     * @param array<string, bool> $flags
     */
    public function isApplicable(Phase $phase, array $flags): bool
    {
        return $phase->when === null || ($flags[$phase->when] ?? true);
    }
}
