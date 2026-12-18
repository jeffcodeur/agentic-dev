<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Core\Project\ProjectSpec;
use AgenticDev\Core\Project\SpecStore;
use AgenticDev\Installation\Manifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Project Mode : crée une mission « project » à partir d'un cahier des charges (analyse → architecture → modules).
 * Ne lance AUCUN modèle : stocke le cahier des charges (secrets masqués) et affiche comment continuer.
 */
final class ProjectCommand extends AgenticCommand
{
    public const SHORT = 'project';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Crée une mission de projet depuis un cahier des charges (analyse → architecture → modules)')
            ->addArgument('file', InputArgument::OPTIONAL, 'Fichier du cahier des charges (.md, .markdown ou .txt, 500 Ko au plus)')
            ->addOption('text', null, InputOption::VALUE_REQUIRED, 'Cahier des charges passé directement (alternative au fichier)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Titre court de la mission (défaut : premier titre du document)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);

        $file = $input->getArgument('file');
        $text = $input->getOption('text');
        if (($file === null) === ($text === null)) {
            $io->error('Indiquez exactement une source : un fichier (agentic project cahier.md) ou --text="…".');

            return Command::FAILURE;
        }
        try {
            $spec = is_string($file) ? ProjectSpec::fromFile($file) : ProjectSpec::fromText((string) $text);
            $orchestrator = $agentic->orchestrator();
            $mission = $orchestrator->start('project', $spec->title(is_string($input->getOption('title')) ? $input->getOption('title') : null));
            (new SpecStore($agentic->state()))->store($mission->id, $spec);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success("Mission créée : {$mission->id}");
        $io->writeln(sprintf('Cahier des charges : %s — %d mots, %d lignes, stocké dans .agentic/missions/%s/spec/', $spec->source, $spec->words, $spec->lines, $mission->id));
        if ($spec->secretsMasked) {
            $io->warning('Des secrets probables ont été masqués dans la copie stockée. Vérifiez le fichier source.');
        }
        $io->writeln('Brief : .agentic/missions/' . $mission->id . '/brief.md');
        $io->writeln('Prochaine action : ' . $mission->nextAction);
        $io->newLine();
        $io->writeln($orchestrator->kickoff($mission->id));
        $io->section('Continuer dans votre outil');
        $integrations = Manifest::load($agentic->project)->integrations;
        if (in_array('claude', $integrations, true)) {
            $io->writeln("- Claude Code : ouvrez le projet puis lancez `/agentic-resume {$mission->id}`.");
        }
        if (in_array('cursor', $integrations, true)) {
            $io->writeln("- Cursor : dans le chat Agent, tapez `/agentic-resume {$mission->id}`.");
        }
        $io->writeln("Cette commande ne lance aucun modèle. Reprise à tout moment : vendor/bin/agentic resume {$mission->id}");

        return Command::SUCCESS;
    }
}
