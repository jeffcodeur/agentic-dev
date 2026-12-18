<?php

declare(strict_types=1);

namespace AgenticDev\Core\Correction;

use AgenticDev\Core\State\StateManager;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/**
 * Historique des retours QA / Review vers le développeur (`corrections.json`, un fichier par mission).
 *
 * Statuts d'une entrée :
 * - open      : le développeur doit corriger ;
 * - fixed     : la tâche de développement est de nouveau terminée, la validation reste à refaire ;
 * - validated : la phase qui avait rejeté a validé la correction ;
 * - escalated : décision humaine requise (responsabilité ambiguë ou limite de cycles) ; ne consomme aucun cycle.
 */
final class CorrectionLog
{
    public const OPEN = 'open';
    public const FIXED = 'fixed';
    public const VALIDATED = 'validated';
    public const ESCALATED = 'escalated';

    public function __construct(private readonly StateManager $state)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(string $mission): array
    {
        return array_values((array) (Json::readFile($this->state->missionPath($mission, 'corrections.json'))['entries'] ?? []));
    }

    /**
     * Instantané Git pris quand une validation (Security) est clôturée : base de comparaison pour savoir,
     * lors d'un rejet, si du code a changé depuis cette validation. Remplacé à chaque nouvelle validation.
     *
     * @param array<string, mixed>|null $snapshot
     */
    public function recordValidation(string $mission, string $taskId, ?array $snapshot): void
    {
        $path = $this->state->missionPath($mission, 'validations.json');
        $data = (array) (Json::readFile($path)['snapshots'] ?? []);
        if ($snapshot === null) {
            unset($data[$taskId]);
        } else {
            $data[$taskId] = $snapshot;
        }
        Fs::write($path, Json::encode(['snapshots' => $data]));
    }

    /** @return array<string, mixed>|null */
    public function validationSnapshot(string $mission, string $taskId): ?array
    {
        $snapshot = (Json::readFile($this->state->missionPath($mission, 'validations.json'))['snapshots'] ?? [])[$taskId] ?? null;

        return is_array($snapshot) ? $snapshot : null;
    }

    /** Cycles de correction consommés (les escalades n'en consomment pas). */
    public function cyclesUsed(string $mission): int
    {
        return count(array_filter($this->all($mission), static fn (array $e): bool => ($e['status'] ?? '') !== self::ESCALATED));
    }

    /**
     * Entrées ouvertes ou corrigées qui visent cette tâche.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingFor(string $mission, string $taskId): array
    {
        return array_values(array_filter(
            $this->all($mission),
            static fn (array $e): bool => ($e['status'] ?? '') === self::OPEN && in_array($taskId, (array) ($e['targets'] ?? []), true),
        ));
    }

    /**
     * Entrée « open » identique à une demande de rejet, dont les développeurs n'ont pas été rouverts :
     * trace d'une interruption entre l'écriture du journal et celle des tâches.
     *
     * @param list<string> $targets
     *
     * @return array<string, mixed>|null
     */
    public function interrupted(string $mission, string $rejectedBy, array $targets, string $reason): ?array
    {
        foreach (array_reverse($this->all($mission)) as $e) {
            if (($e['status'] ?? '') === self::OPEN && ($e['rejected_by'] ?? '') === $rejectedBy && ($e['targets'] ?? []) === $targets && ($e['reason'] ?? '') === $reason) {
                return $e;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed> l'entrée enregistrée
     */
    public function append(string $mission, array $entry): array
    {
        $entries = $this->all($mission);
        $entry['at'] ??= Clock::now();
        $entries[] = $entry;
        $this->write($mission, $entries);

        return $entry;
    }

    /** @return list<array<string, mixed>> corrections encore ouvertes (le développeur doit corriger) */
    public function openEntries(string $mission): array
    {
        return array_values(array_filter($this->all($mission), static fn (array $e): bool => ($e['status'] ?? '') === self::OPEN));
    }

    /**
     * Complète une entrée existante (identifiée par son cycle).
     *
     * @param array<string, mixed> $patch
     */
    public function annotate(string $mission, int $cycle, array $patch): void
    {
        $entries = $this->all($mission);
        foreach ($entries as &$e) {
            if (($e['cycle'] ?? null) === $cycle) {
                $e = array_replace($e, $patch);
            }
        }
        unset($e);
        $this->write($mission, $entries);
    }

    /**
     * Une tâche vient d'être terminée : fait avancer les entrées concernées (open → fixed → validated).
     *
     * @return list<array<string, mixed>> corrections corrigées dont la décision Security reste à prendre
     */
    public function onTaskDone(string $mission, string $taskId, \Closure $isDone): array
    {
        $entries = $this->all($mission);
        $changed = false;
        foreach ($entries as &$e) {
            $status = $e['status'] ?? '';
            if ($status === self::OPEN && in_array($taskId, (array) ($e['targets'] ?? []), true)) {
                $targets = array_map('strval', (array) $e['targets']);
                if (array_filter($targets, static fn (string $t): bool => !$isDone($t)) === []) {
                    $e['status'] = self::FIXED;
                    $e['fixed_at'] = Clock::now();
                    $changed = true;
                }
            } elseif ($status === self::FIXED && ($e['rejected_by'] ?? '') === $taskId) {
                $e['status'] = self::VALIDATED;
                $e['validated_at'] = Clock::now();
                $changed = true;
            }
        }
        unset($e);
        if ($changed) {
            $this->write($mission, $entries);
        }

        return array_values(array_filter(
            $entries,
            static fn (array $e): bool => ($e['status'] ?? '') === self::FIXED && ((array) ($e['security_retained'] ?? [])) !== [] && !isset($e['security_decision']) && in_array($taskId, (array) ($e['targets'] ?? []), true),
        ));
    }

    /**
     * Déplace des rapports devenus obsolètes vers reports/history/cycle-N/ : ils restent consultables,
     * mais ne peuvent plus servir de preuve pour la prochaine validation.
     *
     * @param list<string> $relativeFiles chemins relatifs à la mission
     *
     * @return list<string> nouveaux chemins relatifs à la mission
     */
    public function archive(string $mission, int $cycle, array $relativeFiles): array
    {
        return $this->archiveTo($mission, 'cycle-' . $cycle, $relativeFiles);
    }

    /**
     * Même chose pour un autre motif d'invalidation (ex. « risk-1 » : Security rouverte par une réévaluation).
     *
     * @param list<string> $relativeFiles
     *
     * @return list<string>
     */
    public function archiveTo(string $mission, string $folder, array $relativeFiles): array
    {
        $moved = [];
        foreach (array_unique($relativeFiles) as $relative) {
            $from = $this->state->missionPath($mission, $relative);
            if (!is_file($from)) {
                continue;
            }
            $to = 'reports/history/' . $folder . '/' . str_replace('/', '__', $relative);
            Fs::write($this->state->missionPath($mission, $to), (string) file_get_contents($from));
            unlink($from);
            $moved[] = $to;
        }

        return $moved;
    }

    /** Rapport d'escalade : tout ce qu'il faut à un humain pour décider. */
    public function writeEscalation(string $mission, string $title, string $problem): string
    {
        $lines = ["# Escalade humaine — {$mission}", '', "**{$title}**", '', $problem, '', '## Historique des corrections', ''];
        foreach ($this->all($mission) as $e) {
            $lines[] = sprintf(
                '- %s — cycle %s — rejet par `%s` → %s — statut : %s',
                (string) ($e['at'] ?? ''),
                isset($e['cycle']) ? (string) $e['cycle'] : '—',
                (string) ($e['rejected_by'] ?? '?'),
                implode(', ', array_map('strval', (array) ($e['targets'] ?? []))) ?: 'cible non déterminée',
                (string) ($e['status'] ?? '?'),
            );
            $lines[] = '  Motif : ' . str_replace("\n", ' ', (string) ($e['reason'] ?? ''));
            foreach ((array) ($e['archived'] ?? []) as $path) {
                $lines[] = '  Rapport conservé : ' . $path;
            }
        }
        $lines[] = '';
        $lines[] = '## Décider';
        $lines[] = '';
        $lines[] = '- Cible connue : `vendor/bin/agentic reject ' . $mission . ' <phase> --target <tâche> --reason "…"`.';
        $lines[] = '- Cycle supplémentaire accepté : ajoutez `--allow-extra "raison"`.';
        $lines[] = '- Accepter en l\'état : `vendor/bin/agentic task ' . $mission . ' <phase> --status unblock --summary "…"`.';
        $path = 'reports/escalation.md';
        Fs::write($this->state->missionPath($mission, $path), implode("\n", $lines) . "\n");

        return $path;
    }

    /** @param list<array<string, mixed>> $entries */
    private function write(string $mission, array $entries): void
    {
        Fs::write($this->state->missionPath($mission, 'corrections.json'), Json::encode(['entries' => $entries]));
    }
}
