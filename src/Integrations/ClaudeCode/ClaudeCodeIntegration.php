<?php

declare(strict_types=1);

namespace AgenticDev\Integrations\ClaudeCode;

use AgenticDev\Core\Agents\AgentDefinition;
use AgenticDev\Core\Workflow\Workflow;
use AgenticDev\Integrations\Commands;
use AgenticDev\Integrations\Contracts\Integration;
use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Integrations\IntegrationContext;

/** Génère .claude/ (agents, skills, commandes, settings) et le bloc CLAUDE.md. */
final class ClaudeCodeIntegration implements Integration
{
    private const SKILL_NAMES = [
        'feature' => 'feature-workflow',
        'audit' => 'project-audit',
        'release' => 'release-readiness',
        'bugfix' => 'bugfix-workflow',
        'init' => 'project-init',
    ];

    private const TOOL_MAP = [
        'read' => ['Read'],
        'search' => ['Grep', 'Glob'],
        'edit' => ['Edit', 'Write'],
        'execute' => ['Bash'],
    ];

    public function id(): string
    {
        return 'claude';
    }

    public function label(): string
    {
        return 'Claude Code';
    }

    public function files(IntegrationContext $c): array
    {
        $files = [GeneratedFile::block('CLAUDE.md', $this->claudeMd())];
        foreach ($c->agents->all() as $agent) {
            $files[] = GeneratedFile::managed(".claude/agents/{$agent->id}.md", $this->agent($agent, $c));
        }
        foreach ($c->workflows->all() as $wf) {
            $name = self::SKILL_NAMES[$wf->id] ?? $wf->id . '-workflow';
            $files[] = GeneratedFile::managed(".claude/skills/{$name}/SKILL.md", $this->skill($name, $wf));
        }
        foreach (Commands::all() as $name => $cmd) {
            $files[] = GeneratedFile::managed(".claude/commands/{$name}.md", $this->command($cmd));
        }
        $files[] = GeneratedFile::json('.claude/settings.json', $this->settings());

        return $files;
    }

    private function claudeMd(): string
    {
        return "## Agentic Dev\n\n@AGENTS.md\n\n"
            . 'Orchestration : `/agentic-feature`, `/agentic-bugfix`, `/agentic-audit`, `/agentic-resume`, `/agentic-status`. '
            . "L'état des missions vit dans `.agentic/` ; reprends toujours depuis `vendor/bin/agentic resume`.";
    }

    private function agent(AgentDefinition $a, IntegrationContext $c): string
    {
        $tools = [];
        foreach ($a->tools as $t) {
            array_push($tools, ...self::TOOL_MAP[$t]);
        }
        $model = $c->budget->modelFor('claude', $a->tier);
        $fm = ['---', "name: {$a->id}", 'description: ' . $this->oneLine($a->description), 'tools: ' . implode(', ', $tools)];
        if ($model !== 'inherit') {
            $fm[] = "model: {$model}";
        }
        $fm[] = '---';

        return implode("\n", $fm) . "\n" . trim($a->instructions) . "\n";
    }

    private function skill(string $name, Workflow $wf): string
    {
        $lines = ['---', "name: {$name}", 'description: ' . $this->oneLine($wf->description . ' Utiliser quand une mission de ce type est demandée.'), '---', '', "# {$wf->name}", '', 'Phases, dans l\'ordre (une phase « non applicable » est ignorée avec justification) :', ''];
        foreach ($wf->order() as $i => $id) {
            $p = $wf->phase($id);
            $when = $p->when !== null ? " _(si {$p->when})_" : '';
            $lines[] = sprintf('%d. **%s** — agent `%s`%s : %s', $i + 1, $p->id, $p->agent, $when, $p->title);
            if ($p->gate !== '') {
                $lines[] = "   - Porte de sortie : {$p->gate}";
            }
            if ($p->requires !== []) {
                $lines[] = '   - Preuves exigées pour clôturer : ' . implode(', ', $p->requires) . ' (`vendor/bin/agentic verify`)';
            }
        }
        $lines[] = '';
        $lines[] = "Démarrer : `vendor/bin/agentic {$wf->kind} \"<description>\"`. Mettre à jour : `vendor/bin/agentic task <mission> <phase> --status … --summary \"…\"`. Reprendre : `vendor/bin/agentic resume`.";

        return implode("\n", $lines) . "\n";
    }

    /** @param array{description: string, body: string, takesArguments: bool} $cmd */
    private function command(array $cmd): string
    {
        $body = $cmd['body'];
        if ($cmd['takesArguments']) {
            $body = "Entrée de l'utilisateur : " . '$ARGUMENTS' . "\n\n" . $body;
        }

        return "---\ndescription: " . $this->oneLine($cmd['description']) . "\n---\n\n" . $body . "\n";
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return [
            'permissions' => [
                'deny' => [
                    'Read(./.env)',
                    'Read(./.env.*)',
                    'Bash(rm -rf:*)',
                    'Bash(git push --force:*)',
                ],
            ],
            'hooks' => [
                'PreToolUse' => [
                    [
                        'matcher' => 'Bash|Write|Edit|MultiEdit|Read|Task|Agent',
                        'hooks' => [['type' => 'command', 'command' => '"$CLAUDE_PROJECT_DIR"/vendor/bin/agentic hook:pretool']],
                    ],
                ],
            ],
        ];
    }

    private function oneLine(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return preg_match('/[:#\'"\[\]{}&*!|>%@`]/', $text) === 1 ? '"' . addcslashes($text, '"\\') . '"' : $text;
    }
}
