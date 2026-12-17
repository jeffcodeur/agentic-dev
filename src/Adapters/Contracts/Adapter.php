<?php

declare(strict_types=1);

namespace AgenticDev\Adapters\Contracts;

use AgenticDev\Adapters\ToolCommand;
use AgenticDev\Detection\ProjectContext;

interface Adapter
{
    public function id(): string;

    public function label(): string;

    public function detect(ProjectContext $project): bool;

    /** @return list<ToolCommand> */
    public function tools(ProjectContext $project): array;

    /** @return list<string> conventions publiées dans AGENTS.md */
    public function rules(): array;

    /** @return list<array<string, string>> règles de chemins sensibles (id, decision, pattern, reason) */
    public function sensitivePaths(): array;

    /** @return list<string> globs de fichiers pour les règles Cursor */
    public function globs(): array;

    /** @return list<string> problèmes qui doivent empêcher l'exécution des contrôles */
    public function preflight(ProjectContext $project): array;
}
