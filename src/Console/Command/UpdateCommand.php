<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Installation\Manifest;
use AgenticDev\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class UpdateCommand extends AgenticCommand
{
    use PrintsReport;

    public const SHORT = 'update';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Met à jour les fichiers installés en préservant vos personnalisations')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche les changements sans rien écrire')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Écrase les fichiers en conflit (sauvegarde préalable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $manifest = Manifest::load($agentic->project);
        $io->title('Agentic Dev — mise à jour');
        $io->writeln("Version installée : {$manifest->version} → disponible : " . Version::CURRENT);

        $ids = $manifest->integrations;
        $files = $agentic->integrations()->files($ids, $agentic->integrationContext());
        $report = $agentic->installer()->sync($files, $agentic->analysis()->adapterIds(), $ids, (bool) $input->getOption('dry-run'), (bool) $input->getOption('force'));
        $this->printReport($io, $report);

        return $report->hasConflicts() ? Command::FAILURE : Command::SUCCESS;
    }
}
