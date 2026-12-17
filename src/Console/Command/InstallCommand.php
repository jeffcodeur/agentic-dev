<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class InstallCommand extends AgenticCommand
{
    use PrintsReport;

    public const SHORT = 'install';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Installe les agents, workflows et fichiers Claude Code / Cursor dans le projet')
            ->addOption('integration', 'i', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'claude, cursor ou all (défaut : détecté)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche les changements sans rien écrire')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Écrase les fichiers en conflit (sauvegarde préalable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $analysis = $agentic->analysis();
        $registry = $agentic->integrations();

        $requested = array_map('strval', (array) $input->getOption('integration'));
        if (in_array('all', $requested, true)) {
            $requested = $registry->ids();
        }
        $ids = $requested !== [] ? $requested : $analysis->integrations;
        if ($ids === []) {
            if (!$input->isInteractive()) {
                $io->error('Aucune intégration détectée (.claude/ ou .cursor/ absents). Précisez --integration=claude, --integration=cursor ou --integration=all.');

                return Command::FAILURE;
            }
            $ids = [$io->choice('Quelle intégration installer ?', $registry->ids(), $registry->ids()[0])];
        }
        $ids = array_values(array_unique($ids));

        $io->title('Agentic Dev — installation');
        $io->writeln('Projet : ' . $agentic->project->root);
        $io->writeln('Pile détectée : ' . $analysis->language . ($analysis->framework !== null ? ' / ' . $analysis->framework : '') . ' (adaptateurs : ' . implode(', ', $analysis->adapterIds()) . ')');
        $io->writeln('Intégrations : ' . implode(', ', $ids));

        $files = $registry->files($ids, $agentic->integrationContext());
        $report = $agentic->installer()->sync($files, $analysis->adapterIds(), $ids, (bool) $input->getOption('dry-run'), (bool) $input->getOption('force'));
        $this->printReport($io, $report);

        if (!$report->dryRun && !$report->hasConflicts()) {
            $io->success('Installation terminée. Vérifiez avec : vendor/bin/agentic doctor');
        }

        return $report->hasConflicts() ? Command::FAILURE : Command::SUCCESS;
    }
}
