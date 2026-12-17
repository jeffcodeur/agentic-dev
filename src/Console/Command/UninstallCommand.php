<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class UninstallCommand extends AgenticCommand
{
    use PrintsReport;

    public const SHORT = 'uninstall';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Retire les fichiers installés ; conserve vos fichiers modifiés et vos missions')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche ce qui serait retiré sans rien supprimer')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Retire aussi les fichiers modifiés (sauvegarde préalable)')
            ->addOption('purge-state', null, InputOption::VALUE_NONE, 'Supprime AUSSI .agentic/ (missions, journaux) — destructif')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Confirme --purge-state sans question');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $dry = (bool) $input->getOption('dry-run');
        $purge = (bool) $input->getOption('purge-state');
        if ($purge && !$dry && !$input->getOption('yes') && (!$input->isInteractive() || !$io->confirm('Supprimer définitivement .agentic/ (missions, journaux, sauvegardes) ?', false))) {
            $io->error('--purge-state est destructif : confirmez avec --yes ou en mode interactif.');

            return Command::FAILURE;
        }

        $io->title('Agentic Dev — désinstallation');
        $report = $agentic->installer()->uninstall($dry, (bool) $input->getOption('force'));
        $this->printReport($io, $report);
        if ($purge && !$dry) {
            $agentic->installer()->purgeState();
            $io->writeln('.agentic/ supprimé.');
        } elseif (!$dry) {
            $io->writeln('Missions et journaux conservés dans .agentic/ (supprimez-les avec --purge-state).');
        }

        return Command::SUCCESS;
    }
}
