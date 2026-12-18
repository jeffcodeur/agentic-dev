<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

use AgenticDev\Core\Orchestration\Orchestrator;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Support\Json;

/**
 * Vue d'avancement d'une mission « project », en LECTURE SEULE : n'écrit rien, ne crée aucune mission, n'appelle aucun modèle.
 *
 * Elle relit l'état tel qu'il est : phases de la mission mère, validation courante de MODULES.json, registre `expansion.json`
 * et état des missions filles. L'état d'un module sans mission est calculé avec la règle de `ModuleExpander`
 * (une mission n'est créée que lorsque les missions de toutes ses dépendances sont terminées).
 */
final class ProjectStatus
{
    public function __construct(
        private readonly StateManager $state,
        private readonly Orchestrator $orchestrator,
        private readonly ModulesValidator $validator,
    ) {
    }

    /**
     * @return array{
     *     mission: array{id: string, status: string, phase: ?string, next_action: string, description: string},
     *     phases: list<array{id: string, status: string}>,
     *     modules_valid: bool,
     *     expandable: bool,
     *     errors: list<string>,
     *     warnings: list<string>,
     *     requirements: list<string>,
     *     modules: list<array<string, mixed>>,
     *     progress: array{total: int, completed: int, active: int, blocked: int, ready: int, waiting: int}
     * }
     *
     * @throws \DomainException       si la mission n'est pas une mission de projet
     * @throws \OutOfBoundsException  si la mission est inconnue
     */
    public function report(string $parentId): array
    {
        $parent = $this->state->load($parentId);
        if ($parent->workflow !== 'project') {
            throw new \DomainException("La mission {$parentId} n'est pas une mission de projet (workflow « {$parent->workflow} »).");
        }
        $tasks = $this->orchestrator->tasks($parentId);
        $phases = [];
        foreach ($tasks->all() as $task) {
            $phases[] = ['id' => $task->id, 'status' => $task->status];
        }
        $modulesDone = $tasks->get('modules')->status === Task::DONE;

        $report = $this->validator->validate($parentId);
        $ledger = $this->readLedger($parentId);

        $modules = [];
        $requirements = [];
        $missionOf = [];
        $statusOf = [];
        $progress = ['total' => 0, 'completed' => 0, 'active' => 0, 'blocked' => 0, 'ready' => 0, 'waiting' => 0];
        $byId = [];
        foreach ($report->modules as $module) {
            $byId[$module['id']] = $module;
        }
        foreach ($report->order as $id) {
            $module = $byId[$id];
            $requirements = array_merge($requirements, $module['requirements']);
            $mission = $this->missionFor($parentId, $id, $ledger);
            $row = [
                'id' => $id,
                'title' => $module['title'],
                'requirements' => $module['requirements'],
                'depends_on' => $module['depends_on'],
                'files_scope' => $module['files_scope'],
                'security' => ['declared' => $module['security']['declared'], 'effective' => $module['security']['effective']],
                'mission' => null,
                'mission_status' => null,
                'tasks' => null,
                'state' => '',
                'waits' => [],
            ];
            ++$progress['total'];
            if ($mission !== null) {
                $missionOf[$id] = $mission->id;
                $statusOf[$id] = $mission->status;
                $counts = $this->orchestrator->tasks($mission->id)->counts();
                $row['mission'] = $mission->id;
                $row['mission_status'] = $mission->status;
                $row['tasks'] = ['done' => $counts[Task::DONE] + $counts[Task::SKIPPED], 'total' => array_sum($counts)];
                $row['state'] = $mission->status;
                match ($mission->status) {
                    MissionState::COMPLETED => ++$progress['completed'],
                    MissionState::BLOCKED => ++$progress['blocked'],
                    default => ++$progress['active'],
                };
            } elseif (isset($ledger[$id])) {
                $row['state'] = 'missing';
                $row['waits'] = ["mission {$ledger[$id]} introuvable sur le disque"];
                ++$progress['waiting'];
            } else {
                $waits = [];
                foreach ($module['depends_on'] as $dep) {
                    $depStatus = $statusOf[$dep] ?? null;
                    if ($depStatus === null) {
                        $waits[] = "{$dep} (pas encore de mission)";
                    } elseif ($depStatus !== MissionState::COMPLETED) {
                        $waits[] = "{$dep} (mission {$missionOf[$dep]} : {$depStatus})";
                    }
                }
                $row['waits'] = $waits;
                if ($waits === []) {
                    $row['state'] = 'ready';
                    ++$progress['ready'];
                } else {
                    $row['state'] = 'waiting';
                    ++$progress['waiting'];
                }
            }
            $modules[] = $row;
        }
        return [
            'mission' => [
                'id' => $parent->id,
                'status' => $parent->status,
                'phase' => $parent->phase,
                'next_action' => $parent->nextAction,
                'description' => $parent->description,
            ],
            'phases' => $phases,
            'modules_valid' => $report->ok(),
            'expandable' => $report->ok() && $modulesDone,
            'errors' => $report->errors,
            'warnings' => $report->warnings,
            'requirements' => array_values(array_unique($requirements)),
            'modules' => $modules,
            'progress' => $progress,
        ];
    }

    /** @param array<string, string> $ledger module → mission */
    private function missionFor(string $parent, string $module, array $ledger): ?MissionState
    {
        $recorded = $ledger[$module] ?? null;
        if ($recorded !== null) {
            return $this->state->exists($recorded) ? $this->state->load($recorded) : null;
        }
        $marker = ModuleExpander::marker($parent, $module);
        foreach ($this->state->all() as $mission) {
            if ($mission->workflow === 'feature' && str_contains($mission->description, $marker)) {
                return $mission;
            }
        }

        return null;
    }

    /** @return array<string, string> module → mission */
    private function readLedger(string $parent): array
    {
        $data = Json::readFile($this->state->missionPath($parent, 'expansion.json'));
        $out = [];
        foreach (is_array($data['modules'] ?? null) ? $data['modules'] : [] as $id => $entry) {
            if (is_string($id) && is_array($entry) && is_string($entry['mission'] ?? null)) {
                $out[$id] = $entry['mission'];
            }
        }

        return $out;
    }
}
