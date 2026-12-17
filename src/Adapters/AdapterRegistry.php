<?php

declare(strict_types=1);

namespace AgenticDev\Adapters;

use AgenticDev\Adapters\Contracts\Adapter;
use AgenticDev\Adapters\Laravel\LaravelAdapter;
use AgenticDev\Adapters\Php\PhpAdapter;
use AgenticDev\Adapters\Symfony\SymfonyAdapter;
use AgenticDev\Detection\ProjectContext;

final class AdapterRegistry
{
    /** @var list<Adapter> */
    private array $adapters = [];

    /** @param list<Adapter> $adapters */
    public function __construct(array $adapters = [])
    {
        foreach ($adapters as $adapter) {
            $this->register($adapter);
        }
    }

    public static function defaults(): self
    {
        return new self([new PhpAdapter(), new LaravelAdapter(), new SymfonyAdapter()]);
    }

    public function register(Adapter $adapter): void
    {
        foreach ($this->adapters as $existing) {
            if ($existing->id() === $adapter->id()) {
                throw new \InvalidArgumentException("Adaptateur déjà enregistré : {$adapter->id()}");
            }
        }
        $this->adapters[] = $adapter;
    }

    /** @return list<Adapter> */
    public function all(): array
    {
        return $this->adapters;
    }

    /** @return list<Adapter> adaptateurs applicables, dans l'ordre d'enregistrement (le socle PHP d'abord) */
    public function detect(ProjectContext $project): array
    {
        return array_values(array_filter($this->adapters, static fn (Adapter $a): bool => $a->detect($project)));
    }

    /**
     * Outils fusionnés par identifiant : l'adaptateur le plus spécifique (enregistré après) l'emporte.
     *
     * @param list<Adapter> $active
     * @return list<ToolCommand>
     */
    public function tools(array $active, ProjectContext $project): array
    {
        $merged = [];
        foreach ($active as $adapter) {
            foreach ($adapter->tools($project) as $tool) {
                $merged[$tool->id] = $merged[$tool->id] ?? null;
                if ($merged[$tool->id] === null || $tool->available || !$merged[$tool->id]->available) {
                    $merged[$tool->id] = $tool;
                }
            }
        }

        return array_values($merged);
    }
}
