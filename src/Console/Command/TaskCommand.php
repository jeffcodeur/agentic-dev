<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Core\Tasks\Task;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class TaskCommand extends AgenticCommand
{
    public const SHORT = 'task';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription("Met à jour l'état d'une tâche de mission (appelée par les agents)")
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de mission')
            ->addArgument('task', InputArgument::REQUIRED, 'Identifiant de tâche (phase)')
            ->addOption('status', 's', InputOption::VALUE_REQUIRED, 'in_progress | done | failed | blocked | skipped | unblock')
            ->addOption('summary', null, InputOption::VALUE_REQUIRED, 'Résumé vérifiable (obligatoire sauf in_progress) — sans secrets')
            ->addOption('waive', null, InputOption::VALUE_REQUIRED, 'Dérogation écrite (≥ 10 caractères) quand les preuves exigées manquent ; tracée dans decisions.md');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $mission = (string) $input->getArgument('mission');
        $taskId = (string) $input->getArgument('task');
        $status = (string) ($input->getOption('status') ?? '');
        $summary = trim((string) ($input->getOption('summary') ?? ''));
        $orchestrator = $agentic->orchestrator();

        try {
            if ($status === '') {
                $t = $orchestrator->tasks($mission)->get($taskId);
                $io->writeln("{$t->id} [{$t->status}] {$t->agent} — {$t->title} (tentatives : {$t->attempts})");

                return Command::SUCCESS;
            }
            if ($status !== Task::IN_PROGRESS && $summary === '') {
                $io->error('--summary est obligatoire : décrivez ce qui a été fait et vérifié.');

                return Command::FAILURE;
            }
            if ($status === Task::IN_PROGRESS) {
                $orchestrator->startTask($mission, $taskId);
            } elseif ($status === 'unblock') {
                $orchestrator->unblock($mission, $taskId, $summary);
            } else {
                $task = $orchestrator->report($mission, $taskId, $status, $summary, (string) ($input->getOption('waive') ?? ''));
                if ($task->status === Task::BLOCKED && $status === Task::FAILED) {
                    $io->warning("« {$taskId} » est bloquée après {$task->attempts} cycles de correction : décision humaine requise.");
                }
            }
        } catch (\DomainException|\InvalidArgumentException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->writeln("{$taskId} → {$status}");
        $next = $orchestrator->next($mission);
        $io->writeln($next === [] ? 'Aucune nouvelle tâche exécutable pour le moment.' : 'Prochaines tâches : ' . implode(', ', array_map(static fn (Task $t): string => "{$t->id} ({$t->agent})", $next)));

        return Command::SUCCESS;
    }
}
