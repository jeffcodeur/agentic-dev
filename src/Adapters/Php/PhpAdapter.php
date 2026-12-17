<?php

declare(strict_types=1);

namespace AgenticDev\Adapters\Php;

use AgenticDev\Adapters\Contracts\Adapter;
use AgenticDev\Adapters\ToolCommand;
use AgenticDev\Detection\ProjectContext;

class PhpAdapter implements Adapter
{
    public function id(): string
    {
        return 'php';
    }

    public function label(): string
    {
        return 'PHP (Composer)';
    }

    public function detect(ProjectContext $project): bool
    {
        return $project->hasComposer();
    }

    public function tools(ProjectContext $project): array
    {
        $tools = [
            new ToolCommand('composer-validate', 'composer validate', 'validate', ['composer', 'validate', '--strict', '--no-check-publish'], true, $this->id()),
            new ToolCommand('composer-audit', 'composer audit', 'audit', ['composer', 'audit', '--locked'], $project->has('composer.lock'), $this->id(), 'Nécessite composer.lock.'),
        ];
        if ($project->hasVendorBin('pest')) {
            $tools[] = new ToolCommand('tests', 'Pest', 'tests', ['vendor/bin/pest'], true, $this->id());
        } elseif ($project->hasVendorBin('phpunit')) {
            $tools[] = new ToolCommand('tests', 'PHPUnit', 'tests', ['vendor/bin/phpunit'], true, $this->id());
        } else {
            $tools[] = new ToolCommand('tests', 'PHPUnit', 'tests', ['vendor/bin/phpunit'], false, $this->id(), 'PHPUnit ou Pest non installé.');
        }
        $tools[] = new ToolCommand('static-analysis', 'PHPStan', 'static', ['vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G'], $project->hasVendorBin('phpstan'), $this->id(), $project->hasVendorBin('phpstan') ? '' : 'PHPStan non installé.');
        if ($project->hasVendorBin('php-cs-fixer')) {
            $tools[] = new ToolCommand('format', 'PHP-CS-Fixer', 'format', ['vendor/bin/php-cs-fixer', 'fix', '--dry-run', '--diff'], true, $this->id());
        } elseif ($project->hasVendorBin('phpcs')) {
            $tools[] = new ToolCommand('format', 'PHP_CodeSniffer', 'format', ['vendor/bin/phpcs'], true, $this->id());
        } else {
            $tools[] = new ToolCommand('format', 'PHP-CS-Fixer / PHP_CodeSniffer', 'format', ['vendor/bin/php-cs-fixer', 'fix', '--dry-run', '--diff'], false, $this->id(), 'Aucun outil de formatage installé.');
        }

        return $tools;
    }

    public function rules(): array
    {
        return [
            'PHP strict : `declare(strict_types=1);`, types de paramètres et de retour explicites.',
            'Ne modifie pas `composer.json` / `composer.lock` sans approbation ; justifie toute nouvelle dépendance.',
            'Exécute les contrôles déterministes (`vendor/bin/agentic check`) avant toute revue IA.',
        ];
    }

    public function sensitivePaths(): array
    {
        return [['id' => 'composer-files', 'decision' => 'ask', 'pattern' => '^composer\.(json|lock)$', 'reason' => 'Dépendances du projet.']];
    }

    public function globs(): array
    {
        return ['**/*.php'];
    }

    public function preflight(ProjectContext $project): array
    {
        return [];
    }
}
