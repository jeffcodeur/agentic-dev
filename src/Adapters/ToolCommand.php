<?php

declare(strict_types=1);

namespace AgenticDev\Adapters;

/** Contrôle déterministe exécutable (jamais construit à partir d'une entrée utilisateur). */
final class ToolCommand
{
    /** @param list<string> $argv */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $kind,
        public readonly array $argv,
        public readonly bool $available,
        public readonly string $source,
        public readonly string $note = '',
    ) {
    }

    public function display(): string
    {
        return implode(' ', $this->argv);
    }
}
