<?php

declare(strict_types=1);

namespace AgenticDev\Adapters\Symfony;

use AgenticDev\Adapters\Contracts\Adapter;
use AgenticDev\Adapters\ToolCommand;
use AgenticDev\Detection\ProjectContext;

final class SymfonyAdapter implements Adapter
{
    public function id(): string
    {
        return 'symfony';
    }

    public function label(): string
    {
        return 'Symfony';
    }

    public function detect(ProjectContext $project): bool
    {
        return $project->requires('symfony/framework-bundle', false) || ($project->has('bin/console') && $project->has('symfony.lock'));
    }

    public function tools(ProjectContext $project): array
    {
        $console = $project->has('bin/console');
        $tools = [
            new ToolCommand('lint-container', 'lint:container', 'validate', ['php', 'bin/console', 'lint:container'], $console, $this->id()),
            new ToolCommand('lint-yaml', 'lint:yaml config', 'validate', ['php', 'bin/console', 'lint:yaml', 'config'], $console && $project->has('config'), $this->id()),
        ];
        if ($project->requires('symfony/twig-bundle')) {
            $tools[] = new ToolCommand('lint-twig', 'lint:twig', 'validate', ['php', 'bin/console', 'lint:twig', 'templates'], $console && $project->has('templates'), $this->id());
        }
        if ($project->requires('doctrine/doctrine-bundle')) {
            $tools[] = new ToolCommand('doctrine-validate', 'doctrine:schema:validate', 'validate', ['php', 'bin/console', 'doctrine:schema:validate', '--skip-sync'], $console, $this->id(), 'Valide uniquement le mapping (--skip-sync), sans comparer à la base.');
        }

        return $tools;
    }

    public function rules(): array
    {
        return [
            'Symfony : services par injection de dépendances (autowiring), contrôleurs minces, logique dans des services dédiés.',
            'Validation par `symfony/validator` (contraintes sur DTO/entités) ; autorisation par Voters et `access_control`, jamais seulement côté interface.',
            'Doctrine : migrations versionnées (`doctrine:migrations:*`), jamais de `schema:update --force` hors environnement jetable ; `schema:drop` exige une approbation.',
            'Tests : PHPUnit + `KernelTestCase`/`WebTestCase` ; teste les accès refusés (403) et les erreurs de validation.',
            'Ne place aucun secret dans `config/` : utilise les variables d\'environnement et `secrets:set` (jamais de valeur dans le dépôt).',
        ];
    }

    public function sensitivePaths(): array
    {
        return [
            ['id' => 'symfony-security', 'decision' => 'ask', 'pattern' => '^config/packages/security\.ya?ml$|^src/Security/', 'reason' => 'Sécurité Symfony (firewalls, voters).'],
            ['id' => 'symfony-secrets', 'decision' => 'ask', 'pattern' => '^config/secrets/', 'reason' => 'Secrets Symfony.'],
            ['id' => 'symfony-migrations', 'decision' => 'ask', 'pattern' => '^migrations/.+\.php$', 'reason' => 'Migration possiblement déjà appliquée.'],
        ];
    }

    public function globs(): array
    {
        return ['src/**/*.php', 'config/**/*.yaml', 'templates/**/*.twig', 'tests/**/*.php', 'migrations/**/*.php'];
    }

    public function preflight(ProjectContext $project): array
    {
        return [];
    }
}
