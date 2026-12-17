<?php

declare(strict_types=1);

namespace AgenticDev\Detection;

use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/** Vue en lecture seule du projet consommateur. Ne lit jamais les fichiers .env. */
final class ProjectContext
{
    /** @var array<string, mixed> */
    private array $composer;
    /** @var array<string, mixed> */
    private array $package;

    public function __construct(public readonly string $root)
    {
        $this->composer = $this->safeJson('composer.json');
        $this->package = $this->safeJson('package.json');
    }

    public function has(string $relative): bool
    {
        return file_exists(rtrim($this->root, '/') . '/' . $relative);
    }

    public function hasComposer(): bool
    {
        return $this->composer !== [];
    }

    public function requires(string $package, bool $dev = true): bool
    {
        $sections = $dev ? ['require', 'require-dev'] : ['require'];
        foreach ($sections as $section) {
            if (isset($this->composer[$section][$package])) {
                return true;
            }
        }

        return false;
    }

    public function composerRequirement(string $package): ?string
    {
        return $this->composer['require'][$package] ?? $this->composer['require-dev'][$package] ?? null;
    }

    /** @return array<string, mixed> */
    public function composer(): array
    {
        return $this->composer;
    }

    public function hasNodePackage(string $name): bool
    {
        return isset($this->package['dependencies'][$name]) || isset($this->package['devDependencies'][$name]);
    }

    /** @return array<string, string> */
    public function nodeScripts(): array
    {
        return array_map('strval', (array) ($this->package['scripts'] ?? []));
    }

    public function hasPackageJson(): bool
    {
        return $this->package !== [];
    }

    public function hasVendorBin(string $binary): bool
    {
        return is_file(rtrim($this->root, '/') . '/vendor/bin/' . $binary);
    }

    public function packageManager(): ?string
    {
        return match (true) {
            $this->has('pnpm-lock.yaml') => 'pnpm',
            $this->has('yarn.lock') => 'yarn',
            $this->has('package-lock.json') => 'npm',
            $this->hasPackageJson() => 'npm',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function safeJson(string $relative): array
    {
        try {
            return Json::readFile(Fs::safePath($this->root, $relative));
        } catch (\Throwable) {
            return [];
        }
    }
}
