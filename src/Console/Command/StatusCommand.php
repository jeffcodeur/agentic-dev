<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Core\Tasks\Task;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class StatusCommand extends AgenticCommand
{
    public const SHORT = 'status';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Affiche les missions, leur avancement et la prochaine action')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Sortie JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $orchestrator = $agentic->orchestrator();
        $missions = $agentic->state()->all();

        if ($input->getOption('json')) {
            $out = array_map(static fn ($m): array => $orchestrator->summary($m->id), $missions);
            $output->writeln(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        if ($missions === []) {
            $io->writeln('Aucune mission. Démarrez-en une : vendor/bin/agentic feature "<description>"');

            return Command::SUCCESS;
        }
        $rows = [];
        foreach ($missions as $m) {
            $c = $orchestrator->tasks($m->id)->counts();
            $rows[] = [$m->id, $m->workflow, $m->status, sprintf('%d/%d', $c[Task::DONE] + $c[Task::SKIPPED], array_sum($c)), $m->nextAction];
        }
        $io->table(['Mission', 'Workflow', 'Statut', 'Tâches', 'Prochaine action'], $rows);
        $report = $agentic->budget()->report();
        $io->writeln(sprintf('Activité locale : %d délégations enregistrées (limite indicative %d). %s', $report['total'], $report['soft_limit'], $report['notice']));

        return Command::SUCCESS;
    }
}
