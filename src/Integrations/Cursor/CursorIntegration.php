<?php

declare(strict_types=1);

namespace AgenticDev\Integrations\Cursor;

use AgenticDev\Core\Agents\AgentDefinition;
use AgenticDev\Integrations\Commands;
use AgenticDev\Integrations\Contracts\Integration;
use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Integrations\IntegrationContext;

/**
 * Génère .cursor/ (rules .mdc, agents, commandes).
 * Format partiellement vérifié (recherche web du 2026-12-17, documentation officielle non consultable) :
 * champs conservateurs uniquement. Voir docs/architecture/INTEGRATION_SYSTEM.md.
 */
final class CursorIntegration implements Integration
{
    public function id(): string
    {
        return 'cursor';
    }

    public function label(): string
    {
        return 'Cursor';
    }

    public function files(IntegrationContext $c): array
    {
        $files = [GeneratedFile::managed('.cursor/rules/agentic-dev.mdc', $this->mainRule())];
        foreach ($c->analysis->adapters as $adapter) {
            $rules = $adapter->rules();
            if ($rules === [] || $adapter->globs() === []) {
                continue;
            }
            $files[] = GeneratedFile::managed(
                ".cursor/rules/agentic-{$adapter->id()}.mdc",
                "---\ndescription: Conventions {$adapter->label()} (Agentic Dev)\nglobs: " . implode(',', $adapter->globs()) . "\nalwaysApply: false\n---\n\n"
                . implode("\n", array_map(static fn (string $r): string => "- {$r}", $rules)),
            );
        }
        foreach ($c->agents->all() as $agent) {
            $files[] = GeneratedFile::managed(".cursor/agents/{$agent->id}.md", $this->agent($agent, $c));
        }
        foreach (Commands::all() as $name => $cmd) {
            $body = $cmd['takesArguments'] ? "Utilise le texte saisi après la commande comme description.\n\n" . $cmd['body'] : $cmd['body'];
            $files[] = GeneratedFile::managed(".cursor/commands/{$name}.md", "# {$name}\n\n{$body}");
        }

        return $files;
    }

    private function mainRule(): string
    {
        return "---\ndescription: Agentic Dev — orchestration, agents et limites\nalwaysApply: true\n---\n\n"
            . "Ce projet utilise Agentic Dev ; les conventions complètes sont dans `AGENTS.md`.\n"
            . "- Démarre le travail structuré avec `/agentic-feature`, `/agentic-bugfix` ou `/agentic-audit` ; reprends avec `/agentic-resume`.\n"
            . "- L'état des missions est dans `.agentic/` ; ne refais pas les tâches terminées.\n"
            . '- Ne lis jamais `.env` ni les secrets. Les actions sensibles (production, migration destructive, suppression massive, merge principal) exigent une approbation humaine.';
    }

    private function agent(AgentDefinition $a, IntegrationContext $c): string
    {
        $model = $c->budget->modelFor('cursor', $a->tier);
        $fm = ['---', "name: {$a->id}", 'description: "' . addcslashes(trim((string) preg_replace('/\s+/', ' ', $a->description)), '"\\') . '"', "model: {$model}"];
        if ($a->isReadOnly()) {
            $fm[] = 'readonly: true';
        }
        $fm[] = '---';

        return implode("\n", $fm) . "\n" . trim($a->instructions) . "\n";
    }
}
