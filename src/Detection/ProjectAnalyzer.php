<?php

declare(strict_types=1);

namespace AgenticDev\Detection;

use AgenticDev\Adapters\AdapterRegistry;

final class ProjectAnalyzer
{
    private const SENSITIVE_KEYWORDS = [
        'auth', 'login', 'mot de passe', 'password', 'permission', 'role', 'rôle', 'token', 'paiement', 'payment', 'pay',
        'wallet', 'portefeuille', 'upload', 'fichier', 'secret', 'kyc', 'personnel', 'privacy', 'rgpd', 'gdpr', 'api key',
        'webhook', 'otp', '2fa', 'session', 'oauth', 'sso', 'admin', 'sms', 'email', 'e-mail',
    ];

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

    public static function looksSecuritySensitive(string $description): bool
    {
        $text = mb_strtolower($description);
        foreach (self::SENSITIVE_KEYWORDS as $keyword) {
            if (preg_match('/(?<![\p{L}])' . preg_quote($keyword, '/') . '/u', $text) === 1) {
                return true;
            }
        }

        return false;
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
