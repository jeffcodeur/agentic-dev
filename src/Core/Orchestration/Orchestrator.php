<?php

declare(strict_types=1);

namespace AgenticDev\Core\Orchestration;

use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Core\Budget\BudgetManager;
use AgenticDev\Core\Correction\CorrectionLog;
use AgenticDev\Core\Correction\SecurityImpact;
use AgenticDev\Core\Evidence\CompletionGate;
use AgenticDev\Core\Security\MissionRiskMonitor;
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

    /** Agent dont la validation peut être conservée lors d'un rejet si la correction ne touche rien de sensible. */
    private const SECURITY_AGENT = 'security-engineer';

    public function __construct(
        private readonly StateManager $state,
        private readonly WorkflowEngine $workflows,
        private readonly AgentRegistry $agents,
        private readonly BudgetManager $budget,
        private readonly ProjectAnalysis $analysis,
        private readonly ?CompletionGate $gate = null,
        private readonly ?GitState $git = null,
        private readonly ?SecurityImpact $impact = null,
        private readonly ?MissionRiskMonitor $risk = null,
    ) {
    }

    /**
     * @param array{light?: bool, justification?: string, flags?: array<string, bool>, split?: bool} $options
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
        // Un seul développeur full stack par défaut ; backend et frontend séparés seulement sur demande.
        $split = (bool) ($options['split'] ?? $this->budget->splitDevelopers());
        $hasBackend = (bool) ($flags['has_backend'] ?? true);
        $hasFrontend = (bool) ($flags['has_frontend'] ?? true);
        $flags['fullstack'] = !$split && ($hasBackend || $hasFrontend);
        $flags['split_backend'] = $split && $hasBackend;
        $flags['split_frontend'] = $split && $hasFrontend;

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
        $this->risk?->begin($mission->id); // instantané Git de départ : base de « quels fichiers cette mission a-t-elle modifiés ? »

        $mission->log($now, 'created', $workflow->id);
        if ($light) {
            $this->state->appendDecision($mission->id, "Mode light : analyse et architecture sautées. Justification : {$justification}");
        }
        foreach ($tasks->all() as $task) {
            if ($task->status === Task::SKIPPED) {
                $this->state->appendDecision($mission->id, "Phase « {$task->id} » ignorée : {$task->result}");
            }
        }
        if ($this->risk !== null) {
            $this->reassessSecurity($mission, $tasks, 'start');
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
        if ($status === Task::FAILED && $this->isValidationPhase($tasks, $tasks->get($taskId))) {
            throw new \DomainException(sprintf(
                '« %s » est une phase de validation : un échec qui demande une correction passe par `vendor/bin/agentic reject %s %s --target <tâche> --reason "…"` (cible identifiée, limite de %d cycles, escalade humaine). Pour demander une décision humaine sans correction, utilisez --status blocked.',
                $taskId,
                $missionId,
                $taskId,
                $this->budget->rejectionLimit(),
            ));
        }
        $summary = $this->applyEvidenceRule($missionId, $tasks->get($taskId), $status, $summary, Redactor::redact(trim($waiver)));
        if ($status === Task::DONE) {
            $summary = $this->applySizeRule($missionId, $mission->workflow, $taskId, $summary, Redactor::redact(trim($waiver)));
        }
        match ($status) {
            Task::DONE => $tasks->complete($taskId, $summary),
            Task::FAILED => $tasks->fail($taskId, $summary),
            Task::BLOCKED => $tasks->block($taskId, $summary),
            Task::SKIPPED => $tasks->skip($taskId, $summary),
            default => throw new \InvalidArgumentException("Statut inconnu « {$status} » (done|failed|blocked|skipped)."),
        };
        $decisions = [];
        if ($status === Task::SKIPPED && $tasks->get($taskId)->agent === self::SECURITY_AGENT && Redactor::redact(trim($waiver)) !== '') {
            // Seule voie de dérogation : écrite, justifiée, liée à l'évaluation en cours (voir reassessSecurity).
            $this->risk?->recordWaiver($missionId, $taskId, Redactor::redact(trim($waiver)));
            $this->state->appendDecision($missionId, sprintf('Dérogation Security « %s » liée à la dernière évaluation du risque ; elle tombe si un nouveau risque ferme apparaît : %s', $taskId, Redactor::redact(trim($waiver))));
        }
        if ($status === Task::DONE && $tasks->get($taskId)->agent === self::SECURITY_AGENT) {
            $this->corrections()->recordValidation($missionId, $taskId, $this->git?->snapshot()); // base de comparaison des rejets futurs
        }
        if ($status === Task::DONE) {
            foreach ($this->corrections()->onTaskDone($missionId, $taskId, static fn (string $id): bool => $tasks->get($id)->isSatisfied()) as $entry) {
                $decisions[] = [$entry, $this->securityDecision($missionId, $tasks, $entry)];
            }
        }
        $mission->log(Clock::now(), 'task_' . $tasks->get($taskId)->status, $taskId);
        if ($status === Task::DONE && $this->risk !== null && !in_array($tasks->get($taskId)->agent, ['security-engineer', 'code-reviewer'], true)) {
            $this->reassessSecurity($mission, $tasks, 'task_done:' . $taskId); // après la décision de P0-3 : elle a pu déjà rouvrir une Security terminée
        }
        $this->refresh($mission, $tasks);
        foreach ($decisions as [$entry, $decision]) { // après l'écriture des tâches : rejouable sans perte si le processus s'arrête ici
            $this->corrections()->annotate($missionId, (int) $entry['cycle'], ['security_decision' => $decision]);
            $this->state->appendDecision($missionId, sprintf('Cycle %d, Security : %s', (int) $entry['cycle'], $decision['revalidate'] ? 'validation à refaire — ' . $decision['reason'] : 'validation précédente conservée — ' . $decision['reason']));
        }

        return $tasks->get($taskId);
    }

    /**
     * Réévalue le risque (description, livrables, fichiers modifiés) et trace le verdict dans risk.json, decisions.md et l'historique.
     * Une Security ignorée est rouverte dès que le verdict exige Security (`required` ou `unknown`) ; ce qui en dépend
     * et avait avancé est invalidé, ses rapports archivés. Une Security déjà terminée relève de la logique de P0-3
     * (instantané pris à sa clôture) : elle n'est pas touchée ici.
     */
    private function reassessSecurity(MissionState $mission, TaskManager $tasks, string $trigger): void
    {
        if ($this->risk === null) {
            return;
        }
        $verdict = $this->risk->assess($mission, $tasks, $trigger);
        $mission->log(Clock::now(), 'risk_assessed', $verdict['level'] . ' (' . $trigger . ')');
        if ($verdict['changed'] || $trigger === 'start') {
            $this->state->appendDecision($mission->id, sprintf(
                'Risque de sécurité (%s) : %s — %s%s',
                $trigger,
                $verdict['level'],
                implode(' ; ', array_slice($verdict['reasons'], 0, 3)),
                $verdict['ignored'] === [] ? '' : sprintf(' [mentions écartées : %d]', count($verdict['ignored'])),
            ));
        }
        if (!$verdict['demands_security']) {
            return;
        }
        foreach ($tasks->all() as $task) {
            if ($task->agent !== self::SECURITY_AGENT || $task->status !== Task::SKIPPED) {
                continue;
            }
            $waiver = $this->risk->activeWaiver($mission->id, $task->id);
            if ($waiver !== null) {
                $fresh = $this->risk->newFirmReasons($waiver, $verdict);
                if ($fresh === []) {
                    $this->state->appendDecision($mission->id, sprintf('Security « %s » ignorée par dérogation (%s), maintenue : verdict « %s », aucun nouveau risque ferme (%s).', $task->id, $waiver['reason'], $verdict['level'], $trigger));
                    continue;
                }
                $this->risk->invalidateWaiver($mission->id, $task->id, $trigger);
                $this->state->appendDecision($mission->id, sprintf('Dérogation Security « %s » invalidée (%s) : nouveau risque ferme — %s', $task->id, $trigger, implode(' ; ', array_slice($fresh, 0, 3))));
            }
            $reason = implode(' ; ', array_slice($verdict['reasons'], 0, 3));
            $stale = [];
            foreach ($tasks->dependantsOf($task->id) as $id) {
                $dependant = $tasks->get($id);
                if (!in_array($dependant->status, [Task::PENDING, Task::SKIPPED], true)) {
                    if ($this->gate !== null) {
                        array_push($stale, ...$this->gate->existingDeliverables($mission->id, $dependant));
                    }
                    $tasks->reopen($id, sprintf('À refaire : Security « %s » a été rouverte (%s).', $task->id, $trigger), false);
                }
            }
            $tasks->reopen($task->id, sprintf('Rouverte (%s) : verdict « %s » — %s', $trigger, $verdict['level'], $reason), false);
            $archived = $this->corrections()->archiveTo($mission->id, 'risk-' . count($this->risk->history($mission->id)), $stale);
            $mission->flags['security_sensitive'] = true;
            $mission->log(Clock::now(), 'security_reopened', $task->id);
            $this->state->appendDecision($mission->id, sprintf(
                'Security « %s » rouverte (%s, verdict « %s ») : %s%s',
                $task->id,
                $trigger,
                $verdict['level'],
                $reason,
                $archived === [] ? '' : ' ; rapports archivés : ' . implode(', ', $archived),
            ));
        }
    }

    /** Phase de validation : tâche non développeur qui a un développeur (non ignoré) en amont. */
    private function isValidationPhase(TaskManager $tasks, Task $task): bool
    {
        if ($task->developer) {
            return false;
        }
        foreach ($tasks->ancestorsOf($task->id) as $id) {
            if ($tasks->get($id)->developer && $tasks->get($id)->status !== Task::SKIPPED) {
                return true;
            }
        }

        return false;
    }

    /**
     * Une correction vient d'être terminée : la validation Security conservée au rejet reste-t-elle valable ?
     * Seule une liste de fichiers modifiés, connue et sans aucun chemin sensible, la conserve ; sinon elle est refaite.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{revalidate: bool, reason: string, files: list<string>}
     */
    private function securityDecision(string $missionId, TaskManager $tasks, array $entry): array
    {
        // Base : l'instantané pris à la clôture de Security (pas celui du rejet), pour voir aussi ce qui a changé entre les deux.
        $files = [];
        foreach ((array) $entry['security_retained'] as $id) {
            $base = $this->corrections()->validationSnapshot($missionId, (string) $id);
            $changed = $this->git !== null && $base !== null ? $this->git->changedSince($base) : null;
            if ($changed === null) {
                $files = null;
                break;
            }
            array_push($files, ...$changed);
        }
        $files = $files === null ? null : array_values(array_unique($files));
        $reason = null;
        if ($files === null) {
            $reason = 'fichiers modifiés indéterminables, par prudence';
        } elseif ($this->impact === null) {
            $reason = 'aucune règle de sensibilité disponible, par prudence';
        } elseif (($sensitive = $this->impact->sensitive($files)) !== []) {
            $reason = implode(' ; ', array_slice($sensitive, 0, 3)) . (count($sensitive) > 3 ? sprintf(' (+%d)', count($sensitive) - 3) : '');
        }
        $revalidate = $reason !== null;
        if ($revalidate) {
            $stale = [];
            foreach ((array) $entry['security_retained'] as $id) {
                $id = (string) $id;
                if ($tasks->get($id)->status === Task::DONE) {
                    if ($this->gate !== null) {
                        array_push($stale, ...$this->gate->existingDeliverables($missionId, $tasks->get($id)));
                    }
                    $tasks->reopen($id, sprintf('À refaire : la correction du cycle %d touche une zone sensible (%s).', (int) $entry['cycle'], $reason), false);
                }
            }
            $this->corrections()->archive($missionId, (int) $entry['cycle'], $stale);
        }

        return ['revalidate' => $revalidate, 'reason' => $reason ?? sprintf('%d fichier(s) modifié(s), aucun sensible', count($files)), 'files' => array_slice($files ?? [], 0, 20)];
    }

    /**
     * Renvoie du travail au développeur : une phase de validation (QA, revue…) a trouvé des défauts.
     *
     * - Les tâches de développement visées sont rouvertes ; toutes les tâches qui en dépendent sont invalidées (à refaire),
     *   leurs rapports sont archivés dans reports/history/cycle-N/ ; les tâches non concernées ne sont pas touchées.
     * - Sans cible explicite et avec plusieurs développeurs possibles, rien n'est deviné : escalade humaine.
     * - Au plus `max_rejection_cycles` retours par mission ; au-delà, escalade (sauf $allowExtra, décision humaine écrite).
     *
     * @param list<string> $targets tâches de développement responsables (vide = déduire si une seule est possible)
     *
     * @return array{status: string, cycle: int|null, targets: list<string>, reset: list<string>, archived: list<string>, message: string}
     */
    public function reject(string $missionId, string $taskId, string $reason, array $targets = [], string $allowExtra = ''): array
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $log = $this->corrections();
        $reason = Redactor::redact(trim($reason));
        $allowExtra = Redactor::redact(trim($allowExtra));
        if (mb_strlen($reason) < 10) {
            throw new \InvalidArgumentException('Le motif du rejet est obligatoire (≥ 10 caractères) : quels défauts, où, comment les reproduire.');
        }
        if ($allowExtra !== '' && mb_strlen($allowExtra) < 10) {
            throw new \InvalidArgumentException('--allow-extra exige une raison écrite (≥ 10 caractères).');
        }
        $rejector = $tasks->get($taskId);
        if ($rejector->developer) {
            throw new \DomainException("« {$taskId} » est une tâche de développement : seule une phase de validation en aval peut rejeter.");
        }
        if (!in_array($rejector->status, [Task::IN_PROGRESS, Task::DONE, Task::BLOCKED], true)) {
            throw new \DomainException("« {$taskId} » est {$rejector->status} : un rejet suppose une validation commencée.");
        }
        $candidates = array_values(array_filter(
            $tasks->ancestorsOf($taskId),
            static fn (string $id): bool => $tasks->get($id)->developer && $tasks->get($id)->status !== Task::SKIPPED,
        ));
        if ($candidates === []) {
            throw new \DomainException("« {$taskId} » n'a aucune tâche de développement en amont à rouvrir.");
        }
        $targets = array_values(array_unique(array_filter(array_map('trim', $targets), static fn (string $t): bool => $t !== '')));
        foreach ($targets as $target) {
            if (!in_array($target, $candidates, true)) {
                throw new \InvalidArgumentException("« {$target} » n'est pas une tâche de développement en amont de « {$taskId} » (possibles : " . implode(', ', $candidates) . ').');
            }
        }
        if ($targets === []) {
            // Le développeur le plus proche en amont : dans une chaîne diagnose → fix, c'est « fix » ; backend et frontend, indépendants, restent ambigus.
            $nearest = array_values(array_filter($candidates, static fn (string $c): bool => count(array_filter($candidates, static fn (string $o): bool => $o !== $c && in_array($c, $tasks->ancestorsOf($o), true))) === 0));
            $candidates = $nearest;
            if (count($candidates) > 1) {
                return $this->escalate($mission, $tasks, $taskId, 'Responsabilité ambiguë', sprintf(
                    'Le rejet de « %s » ne désigne pas la tâche responsable (%s). Aucune tâche n\'a été rouverte : choisissez avec --target.',
                    $taskId,
                    implode(' ou ', $candidates),
                ), $reason, []);
            }
            $targets = $candidates;
        }
        sort($targets);

        $interrupted = $log->interrupted($missionId, $taskId, $targets, $reason);
        $used = $log->cyclesUsed($missionId);
        $limit = $this->budget->rejectionLimit();
        if ($interrupted === null && $used >= $limit && $allowExtra === '') {
            return $this->escalate($mission, $tasks, $taskId, 'Limite de cycles de correction atteinte', sprintf(
                '%d cycle(s) de correction déjà consommés (limite %d) et « %s » rejette encore. Pas de nouveau cycle automatique.',
                $used,
                $limit,
                $taskId,
            ), $reason, $targets);
        }

        $cycle = $interrupted !== null ? (int) $interrupted['cycle'] : $used + 1;
        $affected = array_values(array_unique([...$targets, ...array_merge(...array_map($tasks->dependantsOf(...), $targets))]));
        // Security déjà validée : conservée si la correction ne touche rien de sensible (décision prise à la clôture de la correction).
        $snapshot = $interrupted !== null ? ($interrupted['snapshot'] ?? null) : $this->git?->snapshot();
        $retained = [];
        if ($snapshot !== null && $this->impact !== null) {
            // Conservée seulement si l'instantané de sa validation existe : sinon impossible de prouver que rien n'a bougé depuis.
            $retained = array_values(array_filter(
                array_diff($affected, $targets),
                fn (string $id): bool => $id !== $taskId && $tasks->get($id)->agent === self::SECURITY_AGENT && $tasks->get($id)->status === Task::DONE
                    && $log->validationSnapshot($missionId, $id) !== null,
            ));
            $affected = array_values(array_diff($affected, $retained));
        }
        $archived = (array) ($interrupted['archived'] ?? []);
        if ($interrupted === null) {
            $files = [];
            foreach ($affected as $id) {
                if ($this->gate !== null) {
                    array_push($files, ...$this->gate->existingDeliverables($missionId, $tasks->get($id)));
                }
            }
            $archived = $log->archive($missionId, $cycle, $files);
        }
        $reset = [];
        foreach ($affected as $id) {
            $task = $tasks->get($id);
            if (in_array($id, $targets, true)) {
                $tasks->reopen($id, sprintf('Rouverte (cycle %d, rejet par « %s ») : %s', $cycle, $taskId, mb_substr($reason, 0, 200)), true);
            } elseif (!in_array($task->status, [Task::PENDING, Task::SKIPPED], true)) {
                $tasks->reopen($id, sprintf('À refaire : le code de %s a été rouvert (cycle %d).', implode(', ', $targets), $cycle), false);
                $reset[] = $id;
            }
        }
        if ($interrupted === null) {
            $log->append($missionId, [
                'cycle' => $cycle,
                'rejected_by' => $taskId,
                'phase' => $taskId,
                'targets' => $targets,
                'reason' => $reason,
                'status' => CorrectionLog::OPEN,
                'fingerprint' => $this->git?->fingerprint(),
                'snapshot' => $snapshot,
                'security_retained' => $retained,
                'archived' => $archived,
                'reset' => $reset,
                'extra_cycle' => $used >= $limit ? $allowExtra : '',
            ]);
        }
        $this->state->appendDecision($missionId, sprintf(
            'Rejet n°%d par « %s » → %s : %s%s',
            $cycle,
            $taskId,
            implode(', ', $targets),
            $reason,
            $used >= $limit && $interrupted === null ? " (cycle supplémentaire autorisé par un humain : {$allowExtra})" : '',
        ));
        $mission->log(Clock::now(), 'task_rejected', $taskId . '→' . implode(',', $targets));
        $this->refresh($mission, $tasks);

        return [
            'status' => 'reopened',
            'cycle' => $cycle,
            'targets' => $targets,
            'reset' => $reset,
            'archived' => $archived,
            'message' => sprintf('Cycle %d/%d : %s rouverte ; à refaire ensuite : %s.', $cycle, $limit, implode(', ', $targets), $reset === [] ? 'rien d\'autre' : implode(', ', $reset)),
        ];
    }

    /**
     * Bloque la phase qui rejette et prépare le dossier de décision humaine ; ne consomme aucun cycle.
     *
     * @param list<string> $targets
     *
     * @return array{status: string, cycle: int|null, targets: list<string>, reset: list<string>, archived: list<string>, message: string}
     */
    private function escalate(MissionState $mission, TaskManager $tasks, string $taskId, string $title, string $problem, string $reason, array $targets): array
    {
        $log = $this->corrections();
        $tasks->block($taskId, "Escalade humaine : {$title} — voir reports/escalation.md");
        $log->append($mission->id, [
            'cycle' => null,
            'rejected_by' => $taskId,
            'phase' => $taskId,
            'targets' => $targets,
            'reason' => $reason,
            'status' => CorrectionLog::ESCALATED,
            'fingerprint' => $this->git?->fingerprint(),
            'archived' => [],
            'problem' => $title,
        ]);
        $report = $log->writeEscalation($mission->id, $title, $problem);
        $this->state->appendDecision($mission->id, "Escalade humaine ({$title}) pour « {$taskId} » : {$reason}. Dossier : {$report}");
        $mission->log(Clock::now(), 'task_escalated', $taskId);
        $this->refresh($mission, $tasks);

        return ['status' => 'escalated', 'cycle' => null, 'targets' => $targets, 'reset' => [], 'archived' => [], 'message' => "{$title}. {$problem} Dossier : {$report}"];
    }

    private function corrections(): CorrectionLog
    {
        return new CorrectionLog($this->state);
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
        if ($status === Task::DONE && in_array('checks', $task->requires, true) && $this->git !== null) {
            $current = $this->git->fingerprint();
            foreach ($this->corrections()->pendingFor($missionId, $task->id) as $correction) {
                if ($current !== null && ($correction['fingerprint'] ?? null) === $current) {
                    $missing[] = sprintf('aucune modification du code depuis le rejet n°%s par « %s » : corrigez les défauts signalés avant de clôturer', (string) ($correction['cycle'] ?? '?'), (string) ($correction['rejected_by'] ?? '?'));
                    break;
                }
            }
        }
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

    /**
     * Vue du risque de sécurité d'une mission, lue sur le disque : dernier verdict, historique, dérogations, décisions.
     * Ne réévalue rien (déterministe, sans IA) ; une mission antérieure à la réévaluation dynamique n'a simplement pas d'historique.
     *
     * @return array<string, mixed>
     */
    public function risk(string $missionId): array
    {
        $mission = $this->state->load($missionId);
        $tasks = $this->tasks($missionId);
        $stored = $this->risk?->stored($missionId) ?? ['start_snapshot' => null, 'assessments' => [], 'waivers' => []];
        $security = [];
        foreach ($tasks->all() as $task) {
            if ($task->agent === self::SECURITY_AGENT) {
                $security[] = ['id' => $task->id, 'status' => $task->status, 'result' => mb_substr($task->result, 0, 300)];
            }
        }
        $decisions = [];
        $file = $this->state->missionPath($missionId, 'decisions.md');
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
            if (preg_match('/Risque de sécurité|Security|Dérogation Security/u', $line) === 1) {
                $decisions[] = ltrim($line, "- \t");
            }
        }
        $history = $stored['assessments'];

        return [
            'mission' => $mission->id,
            'workflow' => $mission->workflow,
            'security_flag' => (bool) ($mission->flags['security_sensitive'] ?? false),
            'security_tasks' => $security,
            'verdict' => $history === [] ? null : $history[array_key_last($history)],
            'start_snapshot' => $stored['start_snapshot'],
            'waivers' => $stored['waivers'],
            'history' => $history,
            'decisions' => $decisions,
        ];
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
                array_push($lines, ...$this->handoffLines($mission->id, $tasks, $t));
                foreach ($this->corrections()->pendingFor($mission->id, $t->id) as $c) {
                    $lines[] = sprintf('  Correction %s/%d demandée par « %s » : %s', (string) $c['cycle'], $this->budget->rejectionLimit(), (string) $c['rejected_by'], mb_substr((string) $c['reason'], 0, 300));
                    foreach ((array) ($c['archived'] ?? []) as $path) {
                        $lines[] = '  Rapport du rejet : .agentic/missions/' . $mission->id . '/' . $path;
                    }
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Reprise : vendor/bin/agentic resume ' . $mission->id;

        return implode("\n", $lines) . "\n";
    }

    /**
     * Notes de passation : ce que la tâche doit lire (phases en amont) et écrire (si une autre phase la suit).
     * Elles évitent à chaque agent de réexplorer le dépôt.
     *
     * @return list<string>
     */
    private function handoffLines(string $missionId, TaskManager $tasks, Task $task): array
    {
        $base = '.agentic/missions/' . $missionId . '/';
        $lines = [];
        $read = [];
        foreach ($tasks->ancestorsOf($task->id) as $id) {
            if (is_file($this->state->missionPath($missionId, "handoff/{$id}.md"))) {
                $read[] = $base . "handoff/{$id}.md";
            }
        }
        if ($read !== []) {
            $lines[] = '  Lire avant d\'explorer le code : ' . implode(', ', $read);
        }
        $followed = array_filter($tasks->dependantsOf($task->id), static fn (string $id): bool => $tasks->get($id)->status !== Task::SKIPPED);
        if ($followed !== [] && in_array('edit', $this->agents->get($task->agent)->tools, true)) {
            $lines[] = sprintf(
                '  Écrire la note de passation : %shandoff/%s.md (%d octets au plus : décisions, fichiers `fichier:ligne`, pièges ; pas de copie de code)',
                $base,
                $task->id,
                $this->budget->policy->maxHandoffBytes,
            );
        }

        return $lines;
    }

    /**
     * Ce que les agents suivants reliront doit rester court : note de passation, et en workflow feature
     * le document de conception et le plan. Dérogation écrite possible ; une limite à 0 désactive le contrôle.
     */
    private function applySizeRule(string $missionId, string $workflow, string $taskId, string $summary, string $waiver): string
    {
        $limits = ["handoff/{$taskId}.md" => $this->budget->policy->maxHandoffBytes];
        $documents = match ($workflow === 'feature' ? $taskId : '') {
            'architecture' => ['DESIGN.md', 'IMPLEMENTATION_PLAN.md', 'reports/architecture.md'],
            'planning' => ['IMPLEMENTATION_PLAN.md', 'reports/planning.md'],
            default => [],
        };
        foreach ($documents as $document) {
            $limits[$document] = $limits['artifacts/' . $document] = $this->budget->policy->maxDesignBytes;
        }
        $tooLong = [];
        foreach ($limits as $file => $limit) {
            $path = $this->state->missionPath($missionId, $file);
            clearstatcache(true, $path);
            if ($limit > 0 && is_file($path) && filesize($path) > $limit) {
                $tooLong[] = sprintf('%s : %d octets (limite %d)', $file, filesize($path), $limit);
            }
        }
        if ($tooLong === []) {
            return $summary;
        }
        if ($waiver === '') {
            throw new \DomainException(sprintf("Clôture de « %s » refusée, documents trop longs :\n- %s\nRaccourcissez-les (l'essentiel, sans copie de code), ou fournissez --waive \"raison\".", $taskId, implode("\n- ", $tooLong)));
        }
        if (mb_strlen($waiver) < 10) {
            throw new \InvalidArgumentException('La dérogation exige une raison écrite (≥ 10 caractères).');
        }
        $this->state->appendDecision($missionId, "Dérogation à la taille des documents pour « {$taskId} » : {$waiver}. " . implode(' ; ', $tooLong));

        return $summary;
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
            'corrections' => ['cycles_used' => $this->corrections()->cyclesUsed($missionId), 'limit' => $this->budget->rejectionLimit(), 'entries' => $this->corrections()->all($missionId)],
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

        $open = $this->corrections()->openEntries($mission->id);
        if ($tasks->isComplete() && $open !== []) {
            // Une correction est restée ouverte (interruption) : la mission ne peut pas être déclarée terminée.
            $mission->status = MissionState::ACTIVE;
            $mission->nextAction = sprintf('Correction n°%s ouverte (rejet par « %s ») : relancer la même commande `reject` pour la terminer.', (string) ($open[0]['cycle'] ?? '?'), (string) ($open[0]['rejected_by'] ?? '?'));
        } elseif ($tasks->isComplete()) {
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
