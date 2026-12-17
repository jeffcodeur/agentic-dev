<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ResumeCommand extends AgenticCommand
{
    public const SHORT = 'resume';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Reprend une mission : affiche les tâches restantes (sans refaire le travail terminé)')
            ->addArgument('mission', InputArgument::OPTIONAL, 'Identifiant (défaut : dernière mission active)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $state = $agentic->state();
        $id = $input->getArgument('mission');
        if (!is_string($id) || $id === '') {
            $latest = $state->latestActive();
            if ($latest === null) {
                $io->writeln('Aucune mission active.');

                return Command::SUCCESS;
            }
            $id = $latest->id;
        }
        if (!$state->exists($id)) {
            $io->error("Mission introuvable : {$id}");

            return Command::FAILURE;
        }
        $output->write($agentic->orchestrator()->kickoff($id));

        return Command::SUCCESS;
    }
}
