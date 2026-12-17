<?php

declare(strict_types=1);

namespace AgenticDev\Core\Orchestration;

use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Core\Budget\BudgetManager;
use AgenticDev\Core\Evidence\CompletionGate;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Core\Tasks\TaskManager;
use AgenticDev\Core\Workflow\Workflow;
use AgenticDev\Core\Workflow\WorkflowEngine;
use AgenticDev\Detection\ProjectAnalysis;
use AgenticDev\Detection\ProjectAnalyzer;
use AgenticDev\Support\Clock;
use AgenticDev\Support\GitState;
use AgenticDev\Support\Redactor;

/**
 * Pilote une mission : transforme un workflow en tâches, calcule les prochaines actions
 * et fait respecter les limites (parallélisme, cycles de correction, phases non applicables).
 * Il ne lance aucun modèle : il prépare l'état et les instructions ; l'agent IA exécute.
 */
final class Orchestrator
{
    /** Phases d'analyse que le mode « light » (fonctionnalité triviale) peut sauter, avec justification. */
    private const LIGHT_SKIPPABLE = ['analysis', 'architecture'];

    public function __construct(
        private readonly StateManager $state,
        private readonly WorkflowEngine $workflows,
        private readonly AgentRegistry $agents,
        private readonly BudgetManager $budget,
        private readonly ProjectAnalysis $analysis,
        private readonly ?CompletionGate $gate = null,
        private readonly ?GitState $git = null,
    ) {
    }

    /**
     * @param array{light?: bool, justification?: string, flags?: array<string, bool>} $options
     */
    public function start(string $workflowId, string $description, array $options = []): MissionState
    {
        $description = Redactor::redact(trim($description));
        if ($description === '') {
            throw new \InvalidArgumentException('La description de la mission est vide.');
        }
        $workflow = $this->workflows->get($workflowId);
        $light = (bool) ($options['light'] ?? false);
        $justification = Redactor::redact(trim((string) ($options['justification'] ?? '')));
        if ($light) {
            if ($workflow->kind !== 'feature') {
                throw new \InvalidArgumentException('Le mode light ne s\'applique qu\'au workflow feature.');
            }
            if (mb_strlen($justification) < 10) {
                throw new \InvalidArgumentException('Le mode light exige une justification écrite (≥ 10 caractères) : l\'analyse et l\'architecture sont sautées.');
            }
        }

        $flags = $this->analysis->flags;
        $flags['security_sensitive'] = ($flags['security_sensitive'] ?? false) || ProjectAnalyzer::looksSecuritySensitive($description);
        foreach ((array) ($options['flags'] ?? []) as $name => $value) {
            $flags[(string) $name] = (bool) $value;
        }

        $now = Clock::now();
        $mission = new MissionState(
            id: StateManager::newId($description),
            kind: $workflow->kind,
            workflow: $workflow->id,
            description: $description,
            createdAt: $now,
            updatedAt: $now,
            flags: $flags,
            options: ['light' => $light],
            baseRef: $this->git?->head(),
            baseDirty: $this->git?->isDirty() ?? false,
        );
        $tasks = $this->buildTasks($workflow, $flags, $light, $justification);
        $this->state->create($mission, $tasks, $this->renderBrief($mission, $workflow));

        $mission->log($now, 'created', $workflow->id);
        if ($light) {
            $this->state->appendDecision($mission->id, "Mode light : analyse et architecture sautées. Justification : {$justification}");
        }
        foreach ($tasks->all() as $task) {
            if ($task->status === Task::SKIPPED) {
                $this->state->appendDecision($mission->id, "Phase « {$task->id} » ignorée : {$task->result}");
            }
        }
        $this->refresh($mission, $tasks);

        return $mission;
    }

    /**
     * Prochaines tâches exécutables, en respectant la limite de développeurs en parallèle.
     *
     * @return list<Task>
     */
    public function next(string $missionId): array
    {
        $tasks = $this->tasks($missionId);

        return $this->selectReady($tasks);
    }

    public function startTask(string $missionId, string $taskId): Task
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $task = $tasks->get($taskId);
        if ($task->developer && $task->status !== Task::IN_PROGRESS && !$this->budget->canStartDeveloper($this->developersInProgress($tasks))) {
            throw new \DomainException(sprintf('Limite atteinte : %d développeurs en parallèle au maximum.', $this->budget->policy->maxParallelDevelopers));
        }
        $tasks->start($taskId);
        $this->touchAgent($mission, $task->agent);
        $this->budget->record($mission->id, $task->agent, $this->agents->get($task->agent)->tier, "start:{$taskId}");
        $mission->log(Clock::now(), 'task_started', $taskId);
        $this->refresh($mission, $tasks);

        return $task;
    }

    /**
     * Enregistre le résultat d'une tâche : done | failed | blocked | skipped.
     *
     * Une phase qui exige des preuves (`requires`) ne se clôture (done) qu'avec des contrôles qualité verts et frais
     * et ses livrables ; elle ne peut pas non plus être « skipped » à la main. Une dérogation écrite ($waiver, ≥ 10
     * caractères) lève l'exigence ; elle est tracée dans decisions.md et dans le résultat de la tâche.
     */
    public function report(string $missionId, string $taskId, string $status, string $summary, string $waiver = ''): Task
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $summary = Redactor::redact(trim($summary));
        $summary = $this->applyEvidenceRule($missionId, $tasks->get($taskId), $status, $summary, Redactor::redact(trim($waiver)));
        match ($status) {
            Task::DONE => $tasks->complete($taskId, $summary),
            Task::FAILED => $tasks->fail($taskId, $summary),
            Task::BLOCKED => $tasks->block($taskId, $summary),
            Task::SKIPPED => $tasks->skip($taskId, $summary),
            default => throw new \InvalidArgumentException("Statut inconnu « {$status} » (done|failed|blocked|skipped)."),
        };
        $mission->log(Clock::now(), 'task_' . $tasks->get($taskId)->status, $taskId);
        $this->refresh($mission, $tasks);

        return $tasks->get($taskId);
    }

    /** Retourne le résumé à enregistrer, ou lève si les preuves exigées manquent sans dérogation. */
    private function applyEvidenceRule(string $missionId, Task $task, string $status, string $summary, string $waiver): string
    {
        if ($this->gate === null || $task->requires === [] || !in_array($status, [Task::DONE, Task::SKIPPED], true)) {
            return $summary;
        }
        $missing = $status === Task::DONE
            ? $this->gate->missing($missionId, $task)
            : ['une phase qui exige des preuves ne peut pas être ignorée sans dérogation'];
        if ($missing === []) {
            return $summary;
        }
        if ($waiver === '') {
            throw new \DomainException(sprintf("Clôture de « %s » refusée, preuves manquantes :\n- %s\nOu bien fournissez --waive \"raison\" (≥ 10 caractères, tracée dans decisions.md).", $task->id, implode("\n- ", $missing)));
        }
        if (mb_strlen($waiver) < 10) {
            throw new \InvalidArgumentException('La dérogation exige une raison écrite (≥ 10 caractères).');
        }
        $this->state->appendDecision($missionId, "Dérogation aux preuves pour « {$task->id} » ({$status}) : {$waiver}. Manquait : " . implode(' ; ', $missing));

        return '[dérogation aux preuves] ' . $summary;
    }

    public function unblock(string $missionId, string $taskId, string $reason): void
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $tasks->unblock($taskId);
        $this->state->appendDecision($missionId, "Tâche « {$taskId} » débloquée : {$reason}");
        $mission->log(Clock::now(), 'task_unblocked', $taskId);
        $this->refresh($mission, $tasks);
    }

    public function tasks(string $missionId): TaskManager
    {
        return $this->state->tasks($missionId, $this->budget->correctionLimit());
    }

    /** Instructions de reprise à coller dans Claude Code / Cursor. */
    public function kickoff(string $missionId): string
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $ready = $this->selectReady($tasks);
        $lines = [
            "Mission Agentic Dev « {$mission->id} » — workflow {$mission->workflow}.",
            "Objectif : {$mission->description}",
            'Brief : .agentic/missions/' . $mission->id . '/brief.md',
            '',
            'Règles : ne refais pas les tâches terminées ; au plus ' . $this->budget->policy->maxParallelDevelopers
                . ' développeurs en parallèle ; au plus ' . $this->budget->correctionLimit()
                . ' cycles de correction ; toute action sensible exige une approbation humaine.',
            '',
        ];
        $finished = array_values(array_filter($tasks->all(), static fn (Task $t): bool => in_array($t->status, [Task::DONE, Task::SKIPPED], true)));
        if ($finished !== []) {
            $lines[] = 'Déjà terminées ou ignorées (ne pas refaire) : ' . implode(', ', array_map(static fn (Task $t): string => $t->id . ($t->status === Task::SKIPPED ? ' (ignorée)' : ''), $finished));
            $lines[] = '';
        }
        if ($mission->status === MissionState::COMPLETED) {
            $lines[] = 'La mission est terminée. Rien à faire.';

            return implode("\n", $lines) . "\n";
        }
        if ($ready === []) {
            $lines[] = 'Aucune tâche exécutable : ' . ($mission->blockers === [] ? 'tâches en cours.' : implode(' ; ', $mission->blockers));
        } else {
            $lines[] = 'Tâches à traiter maintenant :';
            foreach ($ready as $t) {
                $lines[] = sprintf('- [%s] agent « %s » : %s', $t->id, $t->agent, $t->title);
                $lines[] = "  Démarrer : vendor/bin/agentic task {$mission->id} {$t->id} --status in_progress";
                $lines[] = "  Clôturer : vendor/bin/agentic task {$mission->id} {$t->id} --status done --summary \"…\"";
            }
        }
        $lines[] = '';
        $lines[] = 'Reprise : vendor/bin/agentic resume ' . $mission->id;

        return implode("\n", $lines) . "\n";
    }

    /** @return array<string, mixed> */
    public function summary(string $missionId): array
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);

        return [
            'mission' => $mission->toArray(),
            'counts' => $tasks->counts(),
            'tasks' => array_map(static fn (Task $t): array => $t->toArray(), array_values($tasks->all())),
            'ready' => array_map(static fn (Task $t): string => $t->id, $this->selectReady($tasks)),
        ];
    }

    /** Recalcule statut, phase courante, blocages et prochaine action, puis persiste. */
    private function refresh(MissionState $mission, TaskManager $tasks): void
    {
        $blocked = $tasks->blocked();
        $mission->blockers = array_map(static fn (Task $t): string => "{$t->id} : {$t->result}", $blocked);
        $ready = $this->selectReady($tasks);
        $current = null;
        foreach ($tasks->all() as $t) {
            if ($t->status === Task::IN_PROGRESS) {
                $current = $t;
                break;
            }
        }
        $current ??= $ready[0] ?? null;
        $mission->phase = $current?->id;

        if ($tasks->isComplete()) {
            $mission->status = MissionState::COMPLETED;
            $mission->nextAction = 'Mission terminée.';
        } elseif ($blocked !== [] && $ready === [] && $current === null) {
            $mission->status = MissionState::BLOCKED;
            $mission->nextAction = 'Décision humaine requise : ' . $blocked[0]->id . ' est bloquée.';
        } else {
            $mission->status = MissionState::ACTIVE;
            $mission->nextAction = $current === null
                ? 'Attendre la fin des tâches en cours.'
                : "{$current->agent} : {$current->title} ({$current->id})";
        }
        $mission->updatedAt = Clock::now();
        $this->state->save($mission, $tasks);
    }

    /**
     * @param array<string, bool> $flags
     */
    private function buildTasks(Workflow $workflow, array $flags, bool $light, string $justification): TaskManager
    {
        $tasks = new TaskManager([], $this->budget->correctionLimit());
        $priority = count($workflow->phases());
        foreach ($workflow->order() as $id) {
            $phase = $workflow->phase($id);
            $task = new Task(
                id: $phase->id,
                title: $phase->title,
                agent: $phase->agent,
                dependsOn: $phase->dependsOn,
                priority: $priority--,
                acceptance: $phase->gate === '' ? [] : [$phase->gate],
                deliverables: $phase->deliverables,
                developer: $this->agents->get($phase->agent)->developer,
                requires: $phase->requires,
            );
            if (!$this->workflows->isApplicable($phase, $flags)) {
                $task->status = Task::SKIPPED;
                $task->result = "Non applicable ({$phase->when} = faux).";
                $task->finishedAt = Clock::now();
            } elseif ($light && in_array($phase->id, self::LIGHT_SKIPPABLE, true)) {
                $task->status = Task::SKIPPED;
                $task->result = "Mode light : {$justification}";
                $task->finishedAt = Clock::now();
            }
            $tasks->add($task);
        }

        return $tasks;
    }

    /** @return list<Task> */
    private function selectReady(TaskManager $tasks): array
    {
        $slots = max(0, $this->budget->policy->maxParallelDevelopers - $this->developersInProgress($tasks));
        $selected = [];
        foreach ($tasks->ready() as $task) {
            if ($task->developer) {
                if ($slots <= 0) {
                    continue;
                }
                --$slots;
            }
            $selected[] = $task;
        }

        return $selected;
    }

    private function developersInProgress(TaskManager $tasks): int
    {
        return count(array_filter($tasks->all(), static fn (Task $t): bool => $t->developer && $t->status === Task::IN_PROGRESS));
    }

    private function touchAgent(MissionState $mission, string $agent): void
    {
        if (!in_array($agent, $mission->agentsUsed, true)) {
            $mission->agentsUsed[] = $agent;
        }
    }

    private function renderBrief(MissionState $mission, Workflow $workflow): string
    {
        $lines = ["# Brief — {$mission->id}", '', "**Workflow** : {$workflow->name} (`{$workflow->id}`)", '', '## Objectif', '', $mission->description, '', '## Contexte projet', ''];
        $lines[] = '- Langage : ' . $this->analysis->language . ($this->analysis->framework !== null ? ' / ' . $this->analysis->framework : '');
        $lines[] = '- Adaptateurs : ' . implode(', ', $this->analysis->adapterIds());
        $lines[] = '- Référence Git de départ : ' . ($mission->baseRef ?? 'aucune (pas de dépôt ou aucun commit)') . ($mission->baseDirty ? ' — arbre de travail NON propre au départ : les modifications préexistantes ne font pas partie de cette mission' : '');
        $lines[] = '- Drapeaux : ' . implode(', ', array_map(static fn (string $k, bool $v): string => $k . '=' . ($v ? 'oui' : 'non'), array_keys($mission->flags), $mission->flags));
        $lines[] = '';
        $lines[] = '## Phases';
        $lines[] = '';
        foreach ($workflow->order() as $id) {
            $p = $workflow->phase($id);
            $lines[] = "- **{$p->id}** ({$p->agent}) — {$p->title}";
        }
        $lines[] = '';
        $lines[] = 'Ne jamais écrire de secrets dans ce dossier.';

        return implode("\n", $lines) . "\n";
    }
}
