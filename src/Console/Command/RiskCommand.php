<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class RiskCommand extends AgenticCommand
{
    public const SHORT = 'risk';

    private const RECENT = 5;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Consulte le risque de sécurité d\'une mission : verdict, raisons, fichiers, dérogations, historique (lecture seule)')
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de mission')
            ->addOption('history', null, InputOption::VALUE_NONE, 'Affiche toutes les réévaluations (par défaut les ' . self::RECENT . ' dernières)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Sortie JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        try {
            $risk = $agentic->orchestrator()->risk((string) $input->getArgument('mission'));
        } catch (\OutOfBoundsException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($risk, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        $io->title("Risque de sécurité — {$risk['mission']} ({$risk['workflow']})");
        foreach ($risk['security_tasks'] as $task) {
            $io->writeln(sprintf('Phase Security « %s » : %s%s', $task['id'], $task['status'], $task['result'] !== '' ? ' — ' . $task['result'] : ''));
        }
        if ($risk['security_tasks'] === []) {
            $io->writeln('Ce workflow n\'a pas de phase Security.');
        }
        $verdict = $risk['verdict'];
        if ($verdict === null) {
            $io->writeln('Aucune évaluation enregistrée (mission antérieure à la réévaluation dynamique). Rien n\'est réévalué ici.');

            return Command::SUCCESS;
        }
        $io->section(sprintf('Dernier verdict : %s (%s, %s)', $verdict['level'], $verdict['trigger'], $verdict['at']));
        $io->writeln($verdict['demands_security'] ? 'Security obligatoire (`unknown` se traite comme `required`).' : 'Aucun risque détecté : Security non exigée.');
        $this->listing($io, 'Raisons', (array) $verdict['reasons']);
        $this->listing($io, 'Mentions écartées explicitement', (array) $verdict['ignored']);
        $this->listing($io, 'Sources incomplètes', (array) $verdict['incomplete']);
        if ($verdict['files'] === null) {
            $io->writeln('Fichiers modifiés : indéterminables (hors Git, sans commit de départ, ou instantané trop volumineux).');
        } else {
            $this->listing($io, 'Fichiers modifiés depuis le démarrage', (array) $verdict['files']);
        }

        if ($risk['waivers'] !== []) {
            $io->section('Dérogations');
            foreach ($risk['waivers'] as $task => $waiver) {
                $io->writeln(sprintf(
                    '- %s : %s — « %s » (évaluation du %s, niveau %s)%s',
                    $task,
                    ($waiver['active'] ?? false) ? 'ACTIVE' : 'invalidée',
                    (string) ($waiver['reason'] ?? ''),
                    (string) ($waiver['assessment_at'] ?? '?'),
                    (string) ($waiver['assessment_level'] ?? '?'),
                    ($waiver['active'] ?? false) ? '' : sprintf(' — invalidée par %s le %s', (string) ($waiver['invalidated_by'] ?? '?'), (string) ($waiver['invalidated_at'] ?? '?')),
                ));
            }
        }

        $history = (array) $risk['history'];
        $shown = $input->getOption('history') ? $history : array_slice($history, -self::RECENT);
        $io->section(sprintf('Réévaluations (%d sur %d)', count($shown), count($history)));
        foreach ($shown as $a) {
            $io->writeln(sprintf('- %s  %-13s  %s%s', (string) $a['at'], (string) $a['level'], (string) $a['trigger'], $a['changed'] ? '  (changement)' : ''));
        }
        if ($risk['decisions'] !== []) {
            $io->section('Décisions liées (decisions.md)');
            $io->listing(array_map('strval', array_slice((array) $risk['decisions'], $input->getOption('history') ? 0 : -self::RECENT)));
        }

        return Command::SUCCESS;
    }

    /** @param list<string> $items */
    private function listing(\Symfony\Component\Console\Style\SymfonyStyle $io, string $title, array $items): void
    {
        if ($items === []) {
            return;
        }
        $io->writeln($title . ' :');
        $io->listing(array_map('strval', $items));
    }
}
