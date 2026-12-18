<?php

declare(strict_types=1);

namespace AgenticDev\Core\Security;

use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Core\Tasks\TaskManager;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\GitState;
use AgenticDev\Support\Json;

/**
 * Réévalue le risque de sécurité d'une mission à partir de ce qu'elle a réellement produit :
 * description, livrables texte des phases terminées et fichiers modifiés depuis le démarrage (instantané Git).
 * Toutes les règles lexicales sont dans SecurityRisk ; ce moniteur choisit les sources, les distingue et garde la trace
 * (`risk.json` dans le dossier de la mission).
 *
 * Sources :
 * - la description de la mission peut être courte : elle reste exploitable ;
 * - un livrable `.md` attendu d'une phase terminée, absent, vide, illisible ou trop court est « incomplet » → `unknown` ;
 * - les rapports de Security et de revue (et ce qui en dépend) ne sont pas lus : ils jugent le risque, ils ne le définissent pas ;
 * - tant qu'aucune phase de développement n'est terminée, il n'y a pas de code à examiner (aucun fichier) ;
 *   ensuite des fichiers indéterminables (hors Git, instantané de départ absent ou trop volumineux) donnent `unknown`.
 */
final class MissionRiskMonitor
{
    public const MIN_DELIVERABLE_WORDS = 20;

    private const HISTORY_LIMIT = 60;
    private const MAX_FIRM = 200;
    private const MAX_READ_BYTES = 800000;
    private const JUDGING_AGENTS = ['security-engineer', 'code-reviewer'];

    public function __construct(
        private readonly StateManager $state,
        private readonly SecurityRisk $risk,
        private readonly ?GitState $git = null,
    ) {
    }

    /** Prend l'instantané Git de départ (null hors Git ou si l'arbre est trop sale : les fichiers seront alors indéterminables). */
    public function begin(string $missionId): void
    {
        $this->write($missionId, ['start_snapshot' => $this->git?->snapshot(), 'assessments' => []]);
    }

    /**
     * Lecture seule de ce qui est enregistré (aucune réévaluation, aucune analyse).
     *
     * @return array{start_snapshot: array{head: ?string, files: int}|null, assessments: list<array<string, mixed>>, waivers: array<string, array<string, mixed>>}
     */
    public function stored(string $missionId): array
    {
        $data = Json::readFile($this->path($missionId));
        $snapshot = $data['start_snapshot'] ?? null;

        return [
            'start_snapshot' => is_array($snapshot) ? ['head' => isset($snapshot['head']) ? (string) $snapshot['head'] : null, 'files' => count((array) ($snapshot['files'] ?? []))] : null,
            'assessments' => array_values((array) ($data['assessments'] ?? [])),
            'waivers' => array_map(static fn ($w): array => (array) $w, (array) ($data['waivers'] ?? [])),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function history(string $missionId): array
    {
        return array_values((array) (Json::readFile($this->path($missionId))['assessments'] ?? []));
    }

    /**
     * Évalue et enregistre.
     *
     * @return array{at: string, trigger: string, level: string, demands_security: bool, changed: bool, reasons: list<string>, ignored: list<string>, files: list<string>|null, incomplete: list<string>, firm_reasons: list<string>, firm_overflow: bool}
     */
    public function assess(MissionState $mission, TaskManager $tasks, string $trigger): array
    {
        $texts = ['description' => $mission->description];
        $incomplete = [];
        foreach ($this->deliverables($tasks) as $relative) {
            $content = $this->readDeliverable($mission->id, $relative);
            if ($content === null) {
                $incomplete[] = "{$relative} (absent, vide ou trop volumineux)";
            } elseif (($words = preg_match_all('/\pL{2,}/u', $content)) === false || $words < self::MIN_DELIVERABLE_WORDS) {
                $incomplete[] = sprintf('%s (illisible ou moins de %d mots)', $relative, self::MIN_DELIVERABLE_WORDS);
            } else {
                $texts[$relative] = $content;
            }
        }
        $files = $this->changedFiles($mission->id, $tasks);
        $verdict = $this->risk->assess($texts, $files, $incomplete);

        $stored = (array) Json::readFile($this->path($mission->id));
        $history = array_values((array) ($stored['assessments'] ?? []));
        $previous = $history === [] ? null : (string) (end($history)['level'] ?? '');
        $record = [
            'at' => Clock::now(),
            'trigger' => $trigger,
            'level' => $verdict->level,
            'demands_security' => $verdict->demandsSecurity(),
            'changed' => $previous !== $verdict->level,
            'reasons' => array_slice($verdict->reasons, 0, 15),
            'ignored' => array_slice($verdict->ignored, 0, 15),
            'files' => $files === null ? null : array_slice($files, 0, 50),
            'incomplete' => $incomplete,
            'firm_reasons' => $firm = $verdict->level === RiskAssessment::REQUIRED ? array_slice($verdict->reasons, 0, self::MAX_FIRM) : [],
            'firm_overflow' => $verdict->level === RiskAssessment::REQUIRED && count($verdict->reasons) > count($firm),
        ];
        $history[] = $record;
        $stored['assessments'] = array_slice($history, -self::HISTORY_LIMIT);
        $stored += ['start_snapshot' => null];
        $this->write($mission->id, $stored);

        return $record;
    }

    /**
     * Dérogation écrite à Security, liée à la dernière évaluation (niveau et risques fermes connus à cet instant).
     * Elle ne couvre ni un nouveau risque ferme, ni une autre évaluation : voir newFirmReasons().
     */
    public function recordWaiver(string $missionId, string $taskId, string $reason): void
    {
        $stored = Json::readFile($this->path($missionId));
        $history = array_values((array) ($stored['assessments'] ?? []));
        $last = $history === [] ? [] : (array) end($history);
        $waivers = (array) ($stored['waivers'] ?? []);
        $waivers[$taskId] = [
            'reason' => $reason,
            'at' => Clock::now(),
            'assessment_at' => $last['at'] ?? null,
            'assessment_level' => $last['level'] ?? null,
            'firm_reasons' => (array) ($last['firm_reasons'] ?? []),
            'firm_overflow' => (bool) ($last['firm_overflow'] ?? false),
            'active' => true,
        ];
        $stored['waivers'] = $waivers;
        $this->write($missionId, $stored + ['start_snapshot' => null, 'assessments' => []]);
    }

    /** @return array{reason: string, at: string, assessment_at: ?string, assessment_level: ?string, firm_reasons: list<string>, firm_overflow: bool}|null */
    public function activeWaiver(string $missionId, string $taskId): ?array
    {
        $waiver = Json::readFile($this->path($missionId))['waivers'][$taskId] ?? null;
        if (!is_array($waiver) || ($waiver['active'] ?? false) !== true) {
            return null;
        }

        return [
            'reason' => (string) ($waiver['reason'] ?? ''),
            'at' => (string) ($waiver['at'] ?? ''),
            'assessment_at' => isset($waiver['assessment_at']) ? (string) $waiver['assessment_at'] : null,
            'assessment_level' => isset($waiver['assessment_level']) ? (string) $waiver['assessment_level'] : null,
            'firm_reasons' => array_values(array_map('strval', (array) ($waiver['firm_reasons'] ?? []))),
            'firm_overflow' => (bool) ($waiver['firm_overflow'] ?? false),
        ];
    }

    /**
     * Risques fermes du verdict absents de l'évaluation que la dérogation couvrait. Vide = la dérogation tient.
     * Si la liste mémorisée était tronquée, tout risque ferme est traité comme nouveau.
     *
     * @param array{firm_reasons: list<string>, firm_overflow: bool} $waiver
     * @param array{firm_reasons: list<string>, firm_overflow: bool} $verdict
     *
     * @return list<string>
     */
    public function newFirmReasons(array $waiver, array $verdict): array
    {
        if ($verdict['firm_reasons'] === []) {
            return [];
        }
        if ($waiver['firm_overflow'] || $verdict['firm_overflow']) {
            return $verdict['firm_reasons'];
        }

        return array_values(array_diff($verdict['firm_reasons'], $waiver['firm_reasons']));
    }

    public function invalidateWaiver(string $missionId, string $taskId, string $by): void
    {
        $stored = Json::readFile($this->path($missionId));
        if (isset($stored['waivers'][$taskId])) {
            $stored['waivers'][$taskId]['active'] = false;
            $stored['waivers'][$taskId]['invalidated_at'] = Clock::now();
            $stored['waivers'][$taskId]['invalidated_by'] = $by;
            $this->write($missionId, $stored);
        }
    }

    /**
     * @return list<string>|null fichiers modifiés depuis le démarrage ; [] avant tout développement ; null = indéterminables
     */
    private function changedFiles(string $missionId, TaskManager $tasks): ?array
    {
        // Du code existe une fois une phase de développement terminée ; une phase en lecture seule (diagnostic : rapport .md seul) n'en produit pas.
        $developed = array_filter($tasks->all(), fn (Task $t): bool => $t->developer && $t->status === Task::DONE && $this->producesCode($t));
        if ($developed === []) {
            return [];
        }
        $snapshot = Json::readFile($this->path($missionId))['start_snapshot'] ?? null;
        // Sans instantané, sans Git, ou dépôt sans commit au départ (base fragile : un premier commit en cours de mission la rend illisible) : prudence.
        if ($this->git === null || !is_array($snapshot) || !is_string($snapshot['head'] ?? null)) {
            return null;
        }

        return $this->git->changedSince($snapshot);
    }

    /** @return list<string> livrables `.md` attendus des phases terminées qui ne jugent pas la sécurité */
    private function deliverables(TaskManager $tasks): array
    {
        $out = [];
        foreach ($tasks->all() as $task) {
            if ($task->status !== Task::DONE || $this->isJudged($tasks, $task)) {
                continue;
            }
            foreach ($task->deliverables as $deliverable) {
                if (preg_match('#^[A-Za-z0-9_./-]+\.md$#', $deliverable) === 1 && !str_contains($deliverable, '..')) {
                    $out[] = $deliverable;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function producesCode(Task $task): bool
    {
        foreach ($task->deliverables as $deliverable) {
            if (preg_match('#^[A-Za-z0-9_./-]+\.md$#', $deliverable) !== 1) {
                return true;
            }
        }

        return $task->deliverables === [];
    }

    private function isJudged(TaskManager $tasks, Task $task): bool
    {
        if (in_array($task->agent, self::JUDGING_AGENTS, true)) {
            return true;
        }
        foreach ($tasks->ancestorsOf($task->id) as $id) {
            if (in_array($tasks->get($id)->agent, self::JUDGING_AGENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private function readDeliverable(string $missionId, string $relative): ?string
    {
        foreach ([$relative, 'artifacts/' . $relative] as $candidate) {
            $file = $this->state->missionPath($missionId, $candidate);
            if (is_file($file) && filesize($file) > 0) {
                if (filesize($file) > self::MAX_READ_BYTES) {
                    return null;
                }
                $content = file_get_contents($file);

                return $content === false || trim($content) === '' ? null : $content;
            }
        }

        return null;
    }

    private function path(string $missionId): string
    {
        return $this->state->missionPath($missionId, 'risk.json');
    }

    /** @param array<string, mixed> $data */
    private function write(string $missionId, array $data): void
    {
        Fs::write($this->path($missionId), Json::encode($data));
    }
}
