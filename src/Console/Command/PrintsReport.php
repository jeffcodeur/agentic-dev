<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Installation\Change;
use AgenticDev\Installation\Report;
use Symfony\Component\Console\Style\SymfonyStyle;

trait PrintsReport
{
    private function printReport(SymfonyStyle $io, Report $report): void
    {
        $labels = [
            Change::CREATE => 'créé', Change::UPDATE => 'mis à jour', Change::UNCHANGED => 'inchangé',
            Change::KEEP => 'conservé', Change::CONFLICT => 'CONFLIT', Change::OVERWRITE => 'écrasé', Change::REMOVE => 'retiré',
        ];
        $rows = [];
        foreach ($report->changes as $c) {
            if ($c->action === Change::UNCHANGED && !$io->isVerbose()) {
                continue;
            }
            $rows[] = [$labels[$c->action] ?? $c->action, $c->path, $c->detail];
        }
        if ($rows !== []) {
            $io->table(['Action', 'Fichier', 'Détail'], $rows);
        }
        $counts = [];
        foreach ($report->counts() as $action => $n) {
            $counts[] = "{$n} " . ($labels[$action] ?? $action);
        }
        $io->writeln(($report->dryRun ? '[dry-run, rien n\'a été écrit] ' : '') . implode(', ', $counts));
        foreach ($report->backups as $b) {
            $io->writeln("  sauvegarde : {$b}");
        }
        if ($report->hasConflicts()) {
            $io->warning("Des fichiers n'ont pas été touchés car ils ont été modifiés ou ne sont pas gérés par Agentic Dev. Relisez-les, puis relancez avec --force pour les écraser (une sauvegarde est faite).");
        }
    }
}
