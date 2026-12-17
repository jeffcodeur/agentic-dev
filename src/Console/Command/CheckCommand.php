<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Core\Quality\CheckResult;
use AgenticDev\Core\Quality\QualityManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class CheckCommand extends AgenticCommand
{
    public const SHORT = 'check';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Exécute les contrôles qualité déclarés par les adaptateurs (tests, analyse statique, format)')
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Identifiants de contrôles à exécuter')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Liste les contrôles disponibles sans les exécuter');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $quality = $this->agentic($input)->quality();
        if ($input->getOption('list')) {
            foreach ($quality->available() as $t) {
                $io->writeln(sprintf('%-14s %-9s %s', $t->id, $t->available ? 'disponible' : 'absent', $t->display()));
            }

            return Command::SUCCESS;
        }
        $only = array_map('strval', (array) $input->getOption('only'));
        try {
            $results = $quality->run($only === [] ? null : $only);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        foreach ($results as $r) {
            $io->writeln(sprintf('%-8s %s %s', strtoupper($r->status), $r->label, $r->note));
            if ($r->status === CheckResult::FAIL && $r->output !== '') {
                $io->writeln($r->output);
            }
        }

        return QualityManager::allPassed($results) ? Command::SUCCESS : Command::FAILURE;
    }
}
