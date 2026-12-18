<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Project Mode : avancement d'un projet. Lecture seule, sans modèle, sans création de mission. */
final class ProjectStatusCommand extends AgenticCommand
{
    public const SHORT = 'project:status';

    private const LABELS = [
        'completed' => 'terminée',
        'active' => 'en cours',
        'blocked' => 'bloquée',
        'ready' => 'prêt (project:expand créera la mission)',
        'waiting' => 'en attente',
        'missing' => 'mission introuvable',
    ];

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Avancement d\'un projet : phases, modules, dépendances, missions filles (lecture seule)')
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de la mission de projet')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Sortie JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $parent = (string) $input->getArgument('mission');
        try {
            $r = $agentic->projectStatus()->report($parent);
        } catch (\DomainException|\InvalidArgumentException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        $m = $r['mission'];
        $io->writeln("<info>{$m['id']}</info> — {$m['status']}" . ($m['phase'] !== null ? " (phase : {$m['phase']})" : ''));
        $io->writeln($m['description']);
        $io->writeln('Phases : ' . implode(' · ', array_map(static fn (array $p): string => "{$p['id']}={$p['status']}", $r['phases'])));
        if ($m['next_action'] !== '') {
            $io->writeln("Prochaine action : {$m['next_action']}");
        }
        $io->newLine();

        if (!$r['modules_valid']) {
            $io->writeln('<comment>MODULES.json : non valide ou pas encore produit</comment>');
            foreach (array_slice($r['errors'], 0, 12) as $e) {
                $io->writeln("  - {$e}");
            }
        } else {
            $p = $r['progress'];
            $io->writeln(sprintf(
                'MODULES.json valide — %d module(s), %d exigence(s) couverte(s). Terminés %d · en cours %d · bloqués %d · prêts %d · en attente %d.',
                $p['total'],
                count($r['requirements']),
                $p['completed'],
                $p['active'],
                $p['blocked'],
                $p['ready'],
                $p['waiting'],
            ));
            $rows = [];
            foreach ($r['modules'] as $mod) {
                $state = self::LABELS[$mod['state']] ?? $mod['state'];
                if ($mod['waits'] !== []) {
                    $state .= ' : ' . implode(', ', $mod['waits']);
                }
                $rows[] = [
                    $mod['id'] . ($mod['security']['effective'] ? ' 🔒' : ''),
                    implode(', ', $mod['requirements']),
                    $mod['depends_on'] === [] ? '—' : implode(', ', $mod['depends_on']),
                    $mod['mission'] ?? '—',
                    $mod['tasks'] === null ? '—' : "{$mod['tasks']['done']}/{$mod['tasks']['total']}",
                    $state,
                ];
            }
            $io->table(['Module', 'Exigences', 'Dépend de', 'Mission', 'Tâches', 'État'], $rows);
        }
        foreach ($r['warnings'] as $w) {
            $io->writeln("<comment>Avertissement : {$w}</comment>");
        }
        if ($r['expandable']) {
            $io->writeln("Créer les missions débloquées : vendor/bin/agentic project:expand {$m['id']}");
        } elseif ($r['modules_valid']) {
            $io->writeln('Le découpage est valide mais la phase « modules » n\'est pas terminée : relisez MODULES.md puis clôturez-la.');
        }
        $io->writeln('Lecture seule : aucune mission créée, aucun modèle lancé. 🔒 = module sensible pour la sécurité.');

        return Command::SUCCESS;
    }
}
