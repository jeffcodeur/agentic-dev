<?php

declare(strict_types=1);

namespace AgenticDev\Core\Evidence;

use AgenticDev\Core\Project\ModulesValidator;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Support\GitState;

/**
 * Décide si une tâche a les preuves exigées par sa phase pour être clôturée.
 * - checks : dernière exécution de `agentic verify` sans échec, avec au moins un contrôle réellement exécuté,
 *   et qui porte sur le code actuel (même empreinte Git ; hors Git : postérieure au démarrage de la tâche).
 * - deliverables : chaque livrable `.md` déclaré existe, non vide, dans le dossier de la mission.
 * - modules : MODULES.json respecte le contrat et est cohérent avec le PRD (voir ModulesValidator).
 */
final class CompletionGate
{
    public function __construct(
        private readonly EvidenceStore $evidence,
        private readonly GitState $git,
        private readonly StateManager $state,
        private readonly ?ModulesValidator $modules = null,
    ) {
    }

    /** @return list<string> raisons pour lesquelles la clôture est refusée (vide = preuves suffisantes) */
    public function missing(string $mission, Task $task): array
    {
        $missing = [];
        if (in_array('checks', $task->requires, true)) {
            $reason = $this->checksProblem($mission, $task);
            if ($reason !== null) {
                $missing[] = $reason;
            }
        }
        if (in_array('deliverables', $task->requires, true)) {
            foreach ($this->missingDeliverables($mission, $task) as $path) {
                $missing[] = "livrable absent ou vide : {$path}";
            }
        }

        if (in_array('modules', $task->requires, true)) {
            array_push($missing, ...$this->modulesProblems($mission));
        }

        return $missing;
    }

    /** @return list<string> */
    private function modulesProblems(string $mission): array
    {
        if ($this->modules === null) {
            return ['validateur de MODULES.json indisponible'];
        }
        $errors = $this->modules->validate($mission)->errors;
        $problems = array_map(static fn (string $e): string => 'MODULES.json invalide : ' . $e, array_slice($errors, 0, 12));
        if (count($errors) > 12) {
            $problems[] = sprintf('… et %d autre(s) erreur(s) de MODULES.json', count($errors) - 12);
        }

        return $problems;
    }

    /** @return list<string> chemins (relatifs à la mission) des livrables `.md` déclarés et introuvables */
    public function missingDeliverables(string $mission, Task $task): array
    {
        $absent = [];
        foreach ($task->deliverables as $deliverable) {
            if (preg_match('#^[A-Za-z0-9_./-]+\.md$#', $deliverable) !== 1 || str_contains($deliverable, '..')) {
                continue; // « Code et tests », etc. : prouvés par les contrôles, pas par un fichier
            }
            $found = false;
            foreach ([$deliverable, 'artifacts/' . $deliverable] as $relative) {
                $file = $this->state->missionPath($mission, $relative);
                if (is_file($file) && filesize($file) > 0) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $absent[] = $deliverable;
            }
        }

        return $absent;
    }

    /** @return list<string> chemins (relatifs à la mission) des livrables `.md` déclarés qui existent */
    public function existingDeliverables(string $mission, Task $task): array
    {
        $files = [];
        foreach ($task->deliverables as $deliverable) {
            if (preg_match('#^[A-Za-z0-9_./-]+\.md$#', $deliverable) !== 1 || str_contains($deliverable, '..')) {
                continue;
            }
            foreach ([$deliverable, 'artifacts/' . $deliverable] as $relative) {
                if (is_file($this->state->missionPath($mission, $relative))) {
                    $files[] = $relative;
                }
            }
        }

        return $files;
    }

    private function checksProblem(string $mission, Task $task): ?string
    {
        $hint = "lancez `vendor/bin/agentic verify {$mission} {$task->id}`";
        $latest = $this->evidence->latestChecks($mission);
        if ($latest === null) {
            return "aucun contrôle qualité enregistré ; {$hint}";
        }
        if (($latest['executed'] ?? 0) < 1) {
            return "aucun contrôle n'a pu s'exécuter (outils absents ?) ; {$hint} après avoir installé les outils, ou demandez une dérogation";
        }
        if (($latest['passed'] ?? false) !== true) {
            return "les derniers contrôles qualité ont échoué ; corrigez puis {$hint}";
        }
        $current = $this->git->fingerprint();
        if ($current !== null) {
            if (($latest['fingerprint'] ?? null) !== $current) {
                return "le code a changé depuis les derniers contrôles ; {$hint}";
            }
        } elseif ($task->startedAt !== null && strcmp((string) ($latest['at'] ?? ''), $task->startedAt) < 0) {
            return "les derniers contrôles précèdent le démarrage de la tâche ; {$hint}";
        }

        return null;
    }
}
