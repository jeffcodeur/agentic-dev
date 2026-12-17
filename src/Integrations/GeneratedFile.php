<?php

declare(strict_types=1);

namespace AgenticDev\Integrations;

/**
 * Fichier que le package veut déposer dans le projet.
 *
 * - MANAGED : fichier entier appartenant au package (hash suivi dans le manifeste).
 * - BLOCK   : bloc balisé dans un fichier partagé (CLAUDE.md, AGENTS.md, .gitignore) ; le reste est préservé.
 * - JSON    : fragment fusionné dans un JSON partagé (.claude/settings.json) ; retiré proprement à la désinstallation.
 * - SEED    : créé s'il est absent, jamais écrasé ni supprimé (configuration utilisateur).
 */
final class GeneratedFile
{
    public const MANAGED = 'managed';
    public const BLOCK = 'block';
    public const JSON = 'json';
    public const SEED = 'seed';

    /** @param array<string, mixed>|null $patch */
    private function __construct(
        public readonly string $path,
        public readonly string $mode,
        public readonly string $content,
        public readonly ?array $patch = null,
    ) {
    }

    public static function managed(string $path, string $content): self
    {
        return new self($path, self::MANAGED, rtrim($content) . "\n");
    }

    public static function block(string $path, string $content, string $commentStyle = 'html'): self
    {
        return new self($path, self::BLOCK, rtrim($content) . "\n", ['style' => $commentStyle]);
    }

    /** @param array<string, mixed> $patch */
    public static function json(string $path, array $patch): self
    {
        return new self($path, self::JSON, '', $patch);
    }

    public static function seed(string $path, string $content): self
    {
        return new self($path, self::SEED, rtrim($content) . "\n");
    }
}
