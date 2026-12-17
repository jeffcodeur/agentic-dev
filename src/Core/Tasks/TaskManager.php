<?php

declare(strict_types=1);

namespace AgenticDev\Core\Tasks;

use AgenticDev\Support\Clock;

final class TaskManager
{
    /** @var array<string, Task> */
    private array $tasks = [];

    /** @param list<Task> $tasks */
    public function __construct(array $tasks = [], private readonly int $maxCorrectionCycles = 3)
    {
        foreach ($tasks as $task) {
            $this->add($task);
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, int $maxCorrectionCycles = 3): self
    {
        return new self(array_map(Task::fromArray(...), array_values((array) ($data['tasks'] ?? []))), $maxCorrectionCycles);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['tasks' => array_map(static fn (Task $t): array => $t->toArray(), array_values($this->tasks))];
    }

    public function add(Task $task): void
    {
        if (isset($this->tasks[$task->id])) {
            throw new \InvalidArgumentException("Tâche en double : {$task->id}");
        }
        $this->tasks[$task->id] = $task;
    }

    public function get(string $id): Task
    {
        return $this->tasks[$id] ?? throw new \OutOfBoundsException("Tâche inconnue : {$id}");
    }

    /** @return array<string, Task> */
    public function all(): array
    {
        return $this->tasks;
    }

    /**
     * Tâches exécutables : en attente (ou échouées avec tentatives restantes) dont toutes les dépendances sont satisfaites.
     *
     * @return list<Task>
     */
    public function ready(): array
    {
        $ready = [];
        foreach ($this->tasks as $task) {
            $retryable = $task->status === Task::FAILED && $task->attempts < $this->maxCorrectionCycles;
            if ($task->status !== Task::PENDING && !$retryable) {
                continue;
            }
            $ok = true;
            foreach ($task->dependsOn as $dep) {
                if (!$this->get($dep)->isSatisfied()) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $ready[] = $task;
            }
        }
        usort($ready, static fn (Task $a, Task $b): int => $b->priority <=> $a->priority);

        return $ready;
    }

    public function start(string $id): void
    {
        $task = $this->get($id);
        if (!in_array($task, $this->ready(), true) && $task->status !== Task::IN_PROGRESS) {
            throw new \DomainException("La tâche « {$id} » n'est pas prête (statut {$task->status}, dépendances non satisfaites ?).");
        }
        $task->status = Task::IN_PROGRESS;
        $task->startedAt ??= Clock::now();
    }

    public function complete(string $id, string $summary): void
    {
        $task = $this->get($id);
        $this->assertDependenciesSatisfied($task);
        $task->status = Task::DONE;
        $task->result = $summary;
        $task->finishedAt = Clock::now();
    }

    /** Un échec consomme un cycle de correction ; au-delà de la limite, la tâche est bloquée. */
    public function fail(string $id, string $summary): void
    {
        $task = $this->get($id);
        ++$task->attempts;
        $task->result = $summary;
        if ($task->attempts >= $this->maxCorrectionCycles) {
            $task->status = Task::BLOCKED;
            $task->result = sprintf('Bloquée après %d cycles de correction. %s', $task->attempts, $summary);
            $task->finishedAt = Clock::now();

            return;
        }
        $task->status = Task::FAILED;
    }

    public function block(string $id, string $reason): void
    {
        $task = $this->get($id);
        $task->status = Task::BLOCKED;
        $task->result = $reason;
    }

    public function unblock(string $id): void
    {
        $task = $this->get($id);
        if ($task->status !== Task::BLOCKED) {
            throw new \DomainException("La tâche « {$id} » n'est pas bloquée.");
        }
        $task->status = Task::PENDING;
        $task->attempts = 0;
    }

    public function skip(string $id, string $reason): void
    {
        $task = $this->get($id);
        if ($task->status === Task::DONE) {
            throw new \DomainException("La tâche « {$id} » est déjà terminée.");
        }
        $task->status = Task::SKIPPED;
        $task->result = $reason;
        $task->finishedAt = Clock::now();
    }

    /**
     * Rouvre une tâche déjà exécutée (retour QA/Review) ou invalide une tâche aval devenue obsolète :
     * elle repart de zéro, ses tentatives et son horodatage de départ aussi (les preuves antérieures ne comptent plus).
     */
    public function reopen(string $id, string $note, bool $countAsRework): void
    {
        $task = $this->get($id);
        $task->status = Task::PENDING;
        $task->attempts = 0;
        $task->result = $note;
        $task->startedAt = null;
        $task->finishedAt = null;
        if ($countAsRework) {
            ++$task->reopened;
        }
    }

    /** @return list<string> identifiants des tâches qui dépendent, directement ou non, de $id */
    public function dependantsOf(string $id): array
    {
        $found = [];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($this->tasks as $task) {
                if (in_array($task->id, $found, true)) {
                    continue;
                }
                foreach ($task->dependsOn as $dep) {
                    if ($dep === $id || in_array($dep, $found, true)) {
                        $found[] = $task->id;
                        $changed = true;
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /** @return list<string> identifiants des tâches dont $id dépend, directement ou non */
    public function ancestorsOf(string $id): array
    {
        $found = [];
        $queue = $this->get($id)->dependsOn;
        while ($queue !== []) {
            $current = array_shift($queue);
            if (in_array($current, $found, true)) {
                continue;
            }
            $found[] = $current;
            array_push($queue, ...$this->get($current)->dependsOn);
        }

        return $found;
    }

    public function isComplete(): bool
    {
        foreach ($this->tasks as $task) {
            if (!$task->isSatisfied()) {
                return false;
            }
        }

        return $this->tasks !== [];
    }

    /** @return list<Task> */
    public function blocked(): array
    {
        return array_values(array_filter($this->tasks, static fn (Task $t): bool => $t->status === Task::BLOCKED));
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = array_fill_keys(Task::STATUSES, 0);
        foreach ($this->tasks as $task) {
            ++$counts[$task->status];
        }

        return $counts;
    }

    private function assertDependenciesSatisfied(Task $task): void
    {
        foreach ($task->dependsOn as $dep) {
            if (!$this->get($dep)->isSatisfied()) {
                throw new \DomainException("Impossible de terminer « {$task->id} » : la dépendance « {$dep} » n'est pas satisfaite.");
            }
        }
    }
}
