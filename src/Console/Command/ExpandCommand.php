<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Project Mode : crée les missions « feature » des modules validés, dans l'ordre des dépendances.
 * Idempotente : relancez-la quand des modules sont terminés pour créer la vague suivante. Ne lance aucun modèle.
 */
final class ExpandCommand extends AgenticCommand
{
    public const SHORT = 'project:expand';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Crée les missions feature des modules d\'un projet validé, dans l\'ordre des dépendances (relançable)')
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de la mission de projet');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $parent = (string) $input->getArgument('mission');
        try {
            $result = $agentic->moduleExpander()->expand($parent);
        } catch (\DomainException|\InvalidArgumentException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        foreach ($result['created'] as $c) {
            $io->writeln("  <info>créée</info>     {$c['module']} → {$c['mission']}");
        }
        foreach ($result['existing'] as $e) {
            $io->writeln("  existante  {$e['module']} → {$e['mission']} ({$e['status']})");
        }
        foreach ($result['waiting'] as $w) {
            $io->writeln("  en attente {$w['module']} (attend : " . implode(', ', $w['waits']) . ')');
        }
        foreach ($result['warnings'] as $warning) {
            $io->warning($warning);
        }
        if ($result['created'] === []) {
            $io->writeln($result['waiting'] === [] ? 'Toutes les missions de modules existent déjà.' : 'Aucune nouvelle mission : les dépendances des modules en attente ne sont pas terminées.');
        } else {
            $io->success(sprintf('%d mission(s) créée(s).', count($result['created'])));
            foreach ($result['created'] as $c) {
                $io->writeln("  /agentic-resume {$c['mission']}   (ou vendor/bin/agentic resume {$c['mission']})");
            }
        }
        if ($result['waiting'] !== []) {
            $io->writeln("Relancez `vendor/bin/agentic project:expand {$parent}` quand des missions de modules sont terminées pour créer les suivantes.");
        }
        $io->writeln('Cette commande ne lance aucun modèle : elle a seulement créé des missions.');

        return Command::SUCCESS;
    }
}
