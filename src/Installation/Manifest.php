<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

use AgenticDev\Project;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;
use AgenticDev\Version;

/** Registre de ce que le package a installé : base des mises à jour et de la désinstallation sûres. */
final class Manifest
{
    /**
     * @param array<string, array<string, mixed>> $files
     * @param list<string>                        $adapters
     * @param list<string>                        $integrations
     */
    public function __construct(
        public array $files = [],
        public array $adapters = [],
        public array $integrations = [],
        public string $version = Version::CURRENT,
        public string $templates = Version::TEMPLATES,
        public string $installedAt = '',
        public string $updatedAt = '',
        public int $schema = Version::MANIFEST_SCHEMA,
    ) {
        $this->installedAt = $installedAt === '' ? Clock::now() : $installedAt;
        $this->updatedAt = $updatedAt === '' ? $this->installedAt : $updatedAt;
    }

    public static function load(Project $project): self
    {
        $data = Json::readFile($project->stateDir('manifest.json'));
        if ($data === []) {
            return new self();
        }
        $data = ManifestMigrator::migrate($data);

        return new self(
            files: (array) ($data['files'] ?? []),
            adapters: array_values(array_map('strval', (array) ($data['adapters'] ?? []))),
            integrations: array_values(array_map('strval', (array) ($data['integrations'] ?? []))),
            version: (string) ($data['version'] ?? Version::CURRENT),
            templates: (string) ($data['templates'] ?? Version::TEMPLATES),
            installedAt: (string) ($data['installed_at'] ?? ''),
            updatedAt: (string) ($data['updated_at'] ?? ''),
        );
    }

    public function save(Project $project): void
    {
        ksort($this->files);
        Fs::write($project->stateDir('manifest.json'), Json::encode([
            'schema' => Version::MANIFEST_SCHEMA,
            'package' => Version::PACKAGE,
            'version' => Version::CURRENT,
            'templates' => Version::TEMPLATES,
            'installed_at' => $this->installedAt,
            'updated_at' => Clock::now(),
            'adapters' => $this->adapters,
            'integrations' => $this->integrations,
            'files' => $this->files,
        ]));
    }
}
