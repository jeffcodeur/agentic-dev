<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Core\Quality\CheckResult;
use AgenticDev\Core\Quality\QualityManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class VerifyCommand extends AgenticCommand
{
    public const SHORT = 'verify';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Lance les contrôles qualité et enregistre la preuve dans la mission (exigée pour clôturer les tâches concernées)')
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de mission')
            ->addArgument('task', InputArgument::OPTIONAL, 'Tâche visée : indique aussi si ses preuves sont réunies')
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Identifiants de contrôles à exécuter');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $mission = (string) $input->getArgument('mission');
        $taskId = $input->getArgument('task');
        $taskId = is_string($taskId) && $taskId !== '' ? $taskId : null;
        if (!$agentic->state()->exists($mission)) {
            $io->error("Mission introuvable : {$mission}");

            return Command::FAILURE;
        }
        $only = array_map('strval', (array) $input->getOption('only'));

        try {
            $task = $taskId === null ? null : $agentic->orchestrator()->tasks($mission)->get($taskId);
            $results = $agentic->quality()->run($only === [] ? null : $only);
        } catch (\RuntimeException|\InvalidArgumentException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $entry = $agentic->evidence()->recordChecks(
            $mission,
            array_map(static fn (CheckResult $r): array => ['id' => $r->id, 'status' => $r->status], $results),
            $agentic->git()->fingerprint(),
            $taskId,
        );
        foreach ($results as $r) {
            $io->writeln(sprintf('%-8s %s %s', strtoupper($r->status), $r->label, $r->note));
            if ($r->status === CheckResult::FAIL && $r->output !== '') {
                $io->writeln($r->output);
            }
        }
        $ok = QualityManager::allPassed($results) && $entry['executed'] > 0;
        if ($entry['executed'] === 0) {
            $io->warning("Aucun contrôle n'a pu s'exécuter : aucune preuve utilisable n'est enregistrée.");
        }
        $io->writeln($ok ? 'Preuve enregistrée : contrôles verts.' : 'Preuve enregistrée : contrôles NON verts (la clôture des tâches concernées sera refusée).');

        if ($task !== null) {
            $missing = $agentic->completionGate()->missing($mission, $task);
            $io->writeln($missing === [] ? "« {$task->id} » : preuves réunies, vous pouvez la clôturer." : "« {$task->id} » : preuves manquantes :\n- " . implode("\n- ", $missing));
            $ok = $ok && $missing === [];
        }

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
