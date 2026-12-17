<?php

declare(strict_types=1);

namespace AgenticDev\Detection;

use AgenticDev\Adapters\Contracts\Adapter;
use AgenticDev\Adapters\ToolCommand;

final class ProjectAnalysis
{
    /**
     * @param list<Adapter>     $adapters
     * @param list<ToolCommand> $tools
     * @param array<string, bool> $flags
     * @param list<string>      $integrations intégrations IA détectées (claude, cursor)
     * @param array<string, string|null> $binaries
     */
    public function __construct(
        public readonly string $root,
        public readonly string $language,
        public readonly ?string $framework,
        public readonly ?string $phpConstraint,
        public readonly array $adapters,
        public readonly array $tools,
        public readonly array $flags,
        public readonly array $integrations,
        public readonly bool $isGitRepository,
        public readonly ?string $packageManager,
        public readonly array $binaries,
    ) {
    }

    /** @return list<string> */
    public function adapterIds(): array
    {
        return array_map(static fn (Adapter $a): string => $a->id(), $this->adapters);
    }
}
