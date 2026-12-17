<?php

declare(strict_types=1);

namespace AgenticDev\Core\Evidence;

use AgenticDev\Core\State\StateManager;
use AgenticDev\Support\Clock;

/**
 * Registre des preuves d'une mission (`evidence.jsonl`, ajout seul).
 * Ne stocke que des identifiants et des statuts de contrôles : jamais de sortie brute.
 */
final class EvidenceStore
{
    public function __construct(private readonly StateManager $state)
    {
    }

    /**
     * @param list<array{id: string, status: string}> $results
     *
     * @return array<string, mixed> l'entrée enregistrée
     */
    public function recordChecks(string $mission, array $results, ?string $fingerprint, ?string $task = null): array
    {
        $executed = 0;
        $failed = 0;
        foreach ($results as $r) {
            if ($r['status'] === 'pass') {
                ++$executed;
            } elseif ($r['status'] === 'fail') {
                ++$executed;
                ++$failed;
            }
        }
        $entry = [
            'at' => Clock::now(),
            'kind' => 'checks',
            'task' => $task,
            'fingerprint' => $fingerprint,
            'executed' => $executed,
            'passed' => $executed > 0 && $failed === 0,
            'results' => $results,
        ];
        $file = $this->state->missionPath($mission, 'evidence.jsonl');
        file_put_contents($file, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

        return $entry;
    }

    /** @return list<array<string, mixed>> plus anciennes d'abord */
    public function all(string $mission): array
    {
        $file = $this->state->missionPath($mission, 'evidence.jsonl');
        $raw = is_file($file) ? (string) file_get_contents($file) : '';
        $entries = [];
        foreach (explode("\n", $raw) as $line) {
            $decoded = $line === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $entries[] = $decoded;
            }
        }

        return $entries;
    }

    /** @return array<string, mixed>|null dernière exécution de contrôles */
    public function latestChecks(string $mission): ?array
    {
        $latest = null;
        foreach ($this->all($mission) as $entry) {
            if (($entry['kind'] ?? '') === 'checks') {
                $latest = $entry;
            }
        }

        return $latest;
    }
}
