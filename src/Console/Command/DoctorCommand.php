<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Installation\Manifest;
use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Support\Fs;
use AgenticDev\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DoctorCommand extends AgenticCommand
{
    public const SHORT = 'doctor';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription("Diagnostique l'installation : environnement, projet, fichiers installés, outils");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $analysis = $agentic->analysis();
        $failures = 0;
        $check = function (string $level, string $label, string $detail = '') use ($io, &$failures): void {
            if ($level === 'fail') {
                ++$failures;
            }
            $icon = ['ok' => 'OK  ', 'warn' => 'WARN', 'fail' => 'FAIL', 'info' => 'info'][$level];
            $io->writeln(sprintf('[%s] %s%s', $icon, $label, $detail === '' ? '' : ' — ' . $detail));
        };

        $io->title('Agentic Dev — doctor (v' . Version::CURRENT . ')');
        $check(version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'fail', 'PHP ' . PHP_VERSION, 'requis ≥ 8.2');
        $check(extension_loaded('json') && extension_loaded('mbstring') ? 'ok' : 'fail', 'Extensions json, mbstring');
        $check('info', 'Projet', $agentic->project->root);
        $check('info', 'Pile', $analysis->language . ($analysis->framework !== null ? ' / ' . $analysis->framework : '') . ' — adaptateurs : ' . implode(', ', $analysis->adapterIds()));
        $check($analysis->isGitRepository ? 'ok' : 'warn', 'Dépôt Git', $analysis->isGitRepository ? '' : 'non détecté (les sauvegardes locales restent actives)');

        if (!$agentic->project->isInstalled()) {
            $check('fail', 'Installation', 'absente — lancez : vendor/bin/agentic install');
        } else {
            $manifest = Manifest::load($agentic->project);
            $check('ok', 'Installation', 'version ' . $manifest->version . ', intégrations : ' . implode(', ', $manifest->integrations));
            if ($manifest->version !== Version::CURRENT) {
                $check('warn', 'Version', "installée {$manifest->version} ≠ package " . Version::CURRENT . ' — lancez : vendor/bin/agentic update');
            }
            $missing = $modified = 0;
            foreach ($manifest->files as $path => $entry) {
                if (($entry['mode'] ?? '') !== GeneratedFile::MANAGED) {
                    continue;
                }
                $disk = Fs::read(Fs::safePath($agentic->project->root, $path));
                if ($disk === null) {
                    ++$missing;
                } elseif (Fs::hash($disk) !== ($entry['hash'] ?? '')) {
                    ++$modified;
                }
            }
            $check($missing === 0 ? 'ok' : 'warn', 'Fichiers installés', $missing === 0 ? 'tous présents' : "{$missing} manquant(s) — `update` les recrée");
            $check('info', 'Personnalisations', "{$modified} fichier(s) géré(s) modifié(s) localement (préservés par `update`)");
        }

        foreach (['claude' => 'Claude Code (CLI)', 'cursor-agent' => 'Cursor Agent (CLI)', 'cursor' => 'Cursor (CLI)'] as $bin => $label) {
            $path = $analysis->binaries[$bin] ?? null;
            $check('info', $label, $path ?? 'non trouvé dans le PATH (facultatif : les fichiers générés fonctionnent sans)');
        }
        foreach ($agentic->quality()->available() as $tool) {
            $check($tool->available ? 'ok' : 'warn', 'Contrôle ' . $tool->id, $tool->available ? $tool->display() : ($tool->note ?: 'indisponible'));
        }
        $problems = [];
        foreach ($analysis->adapters as $adapter) {
            array_push($problems, ...$adapter->preflight(new \AgenticDev\Detection\ProjectContext($agentic->project->root)));
        }
        foreach ($problems as $p) {
            $check('warn', 'Pré-vérification', $p);
        }

        $io->newLine();
        $io->writeln($failures === 0 ? 'Aucun problème bloquant.' : "{$failures} problème(s) bloquant(s).");

        return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
