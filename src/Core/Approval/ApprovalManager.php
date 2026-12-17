<?php

declare(strict_types=1);

namespace AgenticDev\Core\Approval;

use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/**
 * Classe les opérations sensibles et tient le registre des approbations humaines.
 * Les règles sont une défense supplémentaire heuristique, pas un sandbox.
 */
final class ApprovalManager
{
    /**
     * @param list<array<string, string>> $commandRules
     * @param list<array<string, string>> $pathRules
     */
    public function __construct(
        private readonly array $commandRules,
        private readonly array $pathRules,
        private readonly ?string $registryPath = null,
    ) {
    }

    /**
     * @param array<string, mixed>       $policy
     * @param list<array<string, mixed>> $extraPathRules
     */
    public static function fromPolicy(array $policy, ?string $registryPath = null, array $extraPathRules = []): self
    {
        return new self(
            array_values((array) ($policy['command_rules'] ?? [])),
            array_values(array_merge((array) ($policy['path_rules'] ?? []), $extraPathRules)),
            $registryPath,
        );
    }

    public function classifyCommand(string $command): ?Decision
    {
        foreach (['deny', 'ask'] as $level) {
            foreach ($this->commandRules as $rule) {
                if (($rule['decision'] ?? '') === $level && @preg_match('/' . str_replace('/', '\/', $rule['pattern']) . '/i', $command) === 1) {
                    return new Decision($level, $rule['id'], $rule['reason']);
                }
            }
        }

        return null;
    }

    public function classifyPath(string $relativePath): ?Decision
    {
        $path = (string) preg_replace('#^(\./)+#', '', ltrim(str_replace('\\', '/', $relativePath), '/'));
        foreach ($this->pathRules as $rule) {
            if (@preg_match('/' . str_replace('/', '\/', $rule['pattern']) . '/', $path) === 1) {
                return new Decision($rule['decision'], $rule['id'], "{$path} : {$rule['reason']}");
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function request(string $category, string $description, ?string $mission = null): array
    {
        $registry = $this->load();
        $entry = [
            'id' => 'apr-' . bin2hex(random_bytes(4)),
            'category' => $category,
            'description' => mb_substr($description, 0, 300),
            'mission' => $mission,
            'status' => 'pending',
            'requested_at' => Clock::now(),
        ];
        $registry['approvals'][] = $entry;
        $this->save($registry);

        return $entry;
    }

    /** @return array<string, mixed> */
    public function resolve(string $id, bool $grant, string $by): array
    {
        if (trim($by) === '') {
            throw new \InvalidArgumentException("L'identité de l'approbateur est obligatoire.");
        }
        $registry = $this->load();
        foreach ($registry['approvals'] as &$entry) {
            if ($entry['id'] === $id) {
                if ($entry['status'] !== 'pending') {
                    throw new \DomainException("L'approbation {$id} est déjà {$entry['status']}.");
                }
                $entry['status'] = $grant ? 'granted' : 'denied';
                $entry['resolved_by'] = mb_substr($by, 0, 100);
                $entry['resolved_at'] = Clock::now();
                $this->save($registry);

                return $entry;
            }
        }
        throw new \OutOfBoundsException("Approbation inconnue : {$id}");
    }

    public function isGranted(string $id): bool
    {
        foreach ($this->load()['approvals'] as $entry) {
            if ($entry['id'] === $id) {
                return $entry['status'] === 'granted';
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        return array_values(array_filter(
            $this->load()['approvals'],
            static fn (array $e): bool => $status === null || $e['status'] === $status,
        ));
    }

    /** @return array{approvals: list<array<string, mixed>>} */
    private function load(): array
    {
        if ($this->registryPath === null) {
            throw new \LogicException('Aucun registre d\'approbations configuré.');
        }
        $data = Json::readFile($this->registryPath);

        return ['approvals' => array_values((array) ($data['approvals'] ?? []))];
    }

    /** @param array<string, mixed> $registry */
    private function save(array $registry): void
    {
        Fs::write((string) $this->registryPath, Json::encode($registry));
    }
}
