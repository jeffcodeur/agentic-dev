<?php

declare(strict_types=1);

namespace AgenticDev\Core\Agents;

/** Définition canonique d'un agent, indépendante de tout outil IA. */
final class AgentDefinition
{
    public const TIERS = ['economy', 'standard', 'premium'];
    public const TOOLS = ['read', 'search', 'edit', 'execute'];

    /**
     * @param list<string> $responsibilities
     * @param list<string> $skills
     * @param list<string> $tools    capacités abstraites : read, search, edit, execute
     * @param list<string> $deliverables
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $description,
        public readonly string $tier,
        public readonly array $tools,
        public readonly int $maxTurns,
        public readonly array $responsibilities,
        public readonly array $skills,
        public readonly array $deliverables,
        public readonly string $instructions,
        public readonly bool $developer = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]*$/', $id) !== 1) {
            throw new \InvalidArgumentException("Identifiant d'agent invalide : {$id}");
        }
        if (!in_array($tier, self::TIERS, true)) {
            throw new \InvalidArgumentException("Tier de modèle invalide pour {$id} : {$tier}");
        }
        foreach ($tools as $tool) {
            if (!in_array($tool, self::TOOLS, true)) {
                throw new \InvalidArgumentException("Outil abstrait inconnu pour {$id} : {$tool}");
            }
        }
    }

    public function isReadOnly(): bool
    {
        return !in_array('edit', $this->tools, true) && !in_array('execute', $this->tools, true);
    }
}
