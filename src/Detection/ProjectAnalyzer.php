<?php

declare(strict_types=1);

namespace AgenticDev\Detection;

use AgenticDev\Adapters\AdapterRegistry;
use AgenticDev\Core\Security\SecurityRisk;

final class ProjectAnalyzer
{
    public function __construct(private readonly AdapterRegistry $adapters)
    {
    }

    public function analyze(string $root): ProjectAnalysis
    {
        $project = new ProjectContext($root);
        $active = $this->adapters->detect($project);
        $ids = array_map(static fn ($a) => $a->id(), $active);

        $framework = match (true) {
            in_array('laravel', $ids, true) => 'laravel',
            in_array('symfony', $ids, true) => 'symfony',
            default => null,
        };

        $hasFrontend = $project->hasNodePackage('react') || $project->hasNodePackage('vue') || $project->hasNodePackage('svelte')
            || $project->hasNodePackage('next') || $project->has('resources/js') || $project->has('assets') || $project->has('templates');

        return new ProjectAnalysis(
            root: $root,
            language: $project->hasComposer() ? 'php' : ($project->hasPackageJson() ? 'javascript' : 'unknown'),
            framework: $framework,
            phpConstraint: $project->composerRequirement('php'),
            adapters: $active,
            tools: $this->adapters->tools($active, $project),
            flags: ['has_backend' => $project->hasComposer(), 'has_frontend' => $hasFrontend, 'security_sensitive' => false],
            integrations: $this->detectIntegrations($project),
            isGitRepository: is_dir(rtrim($root, '/') . '/.git'),
            packageManager: $project->packageManager(),
            binaries: ['claude' => self::which('claude'), 'cursor-agent' => self::which('cursor-agent'), 'cursor' => self::which('cursor')],
        );
    }

    /** @return list<string> */
    public function detectIntegrations(ProjectContext $project): array
    {
        $found = [];
        if ($project->has('.claude') || $project->has('CLAUDE.md')) {
            $found[] = 'claude';
        }
        if ($project->has('.cursor')) {
            $found[] = 'cursor';
        }

        return $found;
    }

    /** Vrai si la description révèle un risque ou laisse un doute (voir SecurityRisk : l'incertitude n'est pas une absence de risque). */
    public static function looksSecuritySensitive(string $description): bool
    {
        return (new SecurityRisk())->assess(['description' => $description])->demandsSecurity();
    }

    private static function which(string $binary): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $binary;
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
