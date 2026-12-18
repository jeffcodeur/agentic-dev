<?php

declare(strict_types=1);

namespace AgenticDev\Core\Workflow;

final class Workflow
{
    /** @var array<string, Phase> */
    private array $phases = [];

    /** @param list<Phase> $phases */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $description,
        public readonly string $kind,
        array $phases,
    ) {
        foreach ($phases as $phase) {
            if (isset($this->phases[$phase->id])) {
                throw new \InvalidArgumentException("Workflow {$id} : phase en double « {$phase->id} ».");
            }
            $this->phases[$phase->id] = $phase;
        }
        $this->assertConsistent();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['id', 'name', 'phases'] as $key) {
            if (!isset($data[$key])) {
                throw new \InvalidArgumentException("Définition de workflow : champ « {$key} » manquant.");
            }
        }
        $phases = [];
        foreach ((array) $data['phases'] as $p) {
            $phases[] = new Phase(
                id: (string) $p['id'],
                agent: (string) $p['agent'],
                title: (string) ($p['title'] ?? $p['id']),
                dependsOn: array_values(array_map('strval', (array) ($p['depends_on'] ?? []))),
                when: isset($p['when']) ? (string) $p['when'] : null,
                deliverables: array_values(array_map('strval', (array) ($p['deliverables'] ?? []))),
                gate: (string) ($p['gate'] ?? ''),
                requires: self::parseRequires((string) $data['id'], (string) $p['id'], (array) ($p['requires'] ?? [])),
            );
        }

        return new self((string) $data['id'], (string) $data['name'], (string) ($data['description'] ?? ''), (string) ($data['kind'] ?? $data['id']), $phases);
    }

    public const REQUIREMENTS = ['checks', 'deliverables', 'modules'];

    /**
     * @param array<int, mixed> $raw
     *
     * @return list<string>
     */
    private static function parseRequires(string $workflow, string $phase, array $raw): array
    {
        $requires = array_values(array_unique(array_map('strval', $raw)));
        foreach ($requires as $r) {
            if (!in_array($r, self::REQUIREMENTS, true)) {
                throw new \InvalidArgumentException("Workflow {$workflow}, phase {$phase} : preuve exigée inconnue « {$r} » (" . implode(', ', self::REQUIREMENTS) . ').');
            }
        }

        return $requires;
    }

    /** @return array<string, Phase> */
    public function phases(): array
    {
        return $this->phases;
    }

    public function phase(string $id): Phase
    {
        return $this->phases[$id] ?? throw new \OutOfBoundsException("Phase inconnue : {$id}");
    }

    /** @return list<string> ordre topologique */
    public function order(): array
    {
        $ordered = [];
        $remaining = $this->phases;
        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $id => $phase) {
                if (array_diff($phase->dependsOn, $ordered) === []) {
                    $ordered[] = $id;
                    unset($remaining[$id]);
                    $progress = true;
                }
            }
            if (!$progress) {
                throw new \InvalidArgumentException("Workflow {$this->id} : cycle de dépendances (" . implode(', ', array_keys($remaining)) . ').');
            }
        }

        return $ordered;
    }

    private function assertConsistent(): void
    {
        foreach ($this->phases as $phase) {
            foreach ($phase->dependsOn as $dep) {
                if (!isset($this->phases[$dep])) {
                    throw new \InvalidArgumentException("Workflow {$this->id} : la phase « {$phase->id} » dépend de « {$dep} » qui n'existe pas.");
                }
            }
        }
        $this->order();
    }
}
