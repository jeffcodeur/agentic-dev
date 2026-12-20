<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Agentic;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Crée une mission persistante. Ne lance AUCUN modèle : affiche le brief et la façon de continuer
 * dans Claude Code ou Cursor (un script PHP ne pilote pas leur interface).
 */
abstract class MissionCommand extends AgenticCommand
{
    public const WORKFLOW = '';
    public const NEEDS_DESCRIPTION = true;

    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('description', static::NEEDS_DESCRIPTION ? InputArgument::REQUIRED : InputArgument::OPTIONAL, 'Description de la mission');
        if (static::WORKFLOW === 'feature') {
            $this->addOption('light', null, InputOption::VALUE_NONE, 'Saute analyse et architecture (fonctionnalité triviale) ; exige --justification')
                ->addOption('justification', null, InputOption::VALUE_REQUIRED, 'Raison écrite du mode light (≥ 10 caractères)')
                ->addOption('split', null, InputOption::VALUE_NONE, 'Deux développeurs (backend + frontend) au lieu du développeur full stack');
        }
        $this->addOption('no-backend', null, InputOption::VALUE_NONE, 'Force : pas de phase backend')
            ->addOption('no-frontend', null, InputOption::VALUE_NONE, 'Force : pas de phase frontend')
            ->addOption('security', null, InputOption::VALUE_NONE, 'Force : revue de sécurité obligatoire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);

        $description = trim((string) ($input->getArgument('description') ?? ''));
        if ($description === '') {
            $description = $this->defaultDescription();
        }
        $flags = [];
        foreach (['no-backend' => ['has_backend', false], 'no-frontend' => ['has_frontend', false], 'security' => ['security_sensitive', true]] as $opt => [$flag, $value]) {
            if ($input->getOption($opt)) {
                $flags[$flag] = $value;
            }
        }
        try {
            $orchestrator = $agentic->orchestrator();
            $mission = $orchestrator->start(static::WORKFLOW, $description, [
                'light' => static::WORKFLOW === 'feature' && (bool) $input->getOption('light'),
                'justification' => static::WORKFLOW === 'feature' ? (string) ($input->getOption('justification') ?? '') : '',
                'flags' => $flags,
                // Sans l'option, la configuration du projet (budget.split_developers) décide.
                ...(static::WORKFLOW === 'feature' && $input->getOption('split') ? ['split' => true] : []),
            ]);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success("Mission créée : {$mission->id}");
        $io->writeln('Brief : .agentic/missions/' . $mission->id . '/brief.md');
        $io->writeln('Prochaine action : ' . $mission->nextAction);
        $io->newLine();
        $io->writeln($orchestrator->kickoff($mission->id));
        $this->printLaunchHints($io, $agentic, $mission->id);

        return Command::SUCCESS;
    }

    protected function defaultDescription(): string
    {
        return static::WORKFLOW;
    }

    private function printLaunchHints(\Symfony\Component\Console\Style\SymfonyStyle $io, Agentic $agentic, string $id): void
    {
        $io->section('Continuer dans votre outil');
        $integrations = \AgenticDev\Installation\Manifest::load($agentic->project)->integrations;
        if (in_array('claude', $integrations, true)) {
            $io->writeln("- Claude Code : ouvrez le projet puis lancez `/agentic-resume {$id}` (ou `claude` dans ce dossier).");
        }
        if (in_array('cursor', $integrations, true)) {
            $io->writeln("- Cursor : dans le chat Agent, tapez `/agentic-resume {$id}`.");
        }
        $io->writeln("Cette commande ne lance aucun modèle : elle a seulement créé la mission. Reprise à tout moment : vendor/bin/agentic resume {$id}");
    }
}
