<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Support\Json;
use AgenticDev\Support\Redactor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ConfigCommand extends AgenticCommand
{
    public const SHORT = 'config';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Lit ou modifie .agentic/config.json : config [get <clé> | set <clé> <valeur-json>]')
            ->addArgument('action', InputArgument::OPTIONAL, 'get | set (défaut : affiche tout)')
            ->addArgument('key', InputArgument::OPTIONAL, 'Clé pointée, ex. budget.max_parallel_developers')
            ->addArgument('value', InputArgument::OPTIONAL, 'Valeur JSON (set)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $project = $this->agentic($input)->project;
        $config = $project->config();
        $action = $input->getArgument('action');
        $key = (string) ($input->getArgument('key') ?? '');

        if ($action === null) {
            $output->write(Json::encode($config));

            return Command::SUCCESS;
        }
        if ($key === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $key) !== 1) {
            $io->error('Clé invalide.');

            return Command::FAILURE;
        }
        if ($action === 'get') {
            $value = $config;
            foreach (explode('.', $key) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    $io->error("Clé absente : {$key}");

                    return Command::FAILURE;
                }
                $value = $value[$part];
            }
            $output->writeln(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }
        if ($action === 'set') {
            if (preg_match('/token|secret|password|passwd|api[_-]?key|credential/i', $key) === 1) {
                $io->error('Ne stockez jamais de secrets dans .agentic/config.json (versionné) : utilisez des variables d\'environnement.');

                return Command::FAILURE;
            }
            $raw = (string) ($input->getArgument('value') ?? '');
            if (Redactor::containsSecret($raw)) {
                $io->error('La valeur ressemble à un secret (jeton, clé, mot de passe) : elle n\'est pas enregistrée. Utilisez une variable d\'environnement.');

                return Command::FAILURE;
            }
            $value = json_decode($raw, true);
            if ($value === null && strtolower(trim($raw)) !== 'null') {
                $value = $raw; // chaîne brute
            }
            $stored = Json::readFile($project->stateDir('config.json'));
            $node = &$stored;
            foreach (explode('.', $key) as $part) {
                if (!isset($node[$part]) || !is_array($node[$part])) {
                    $node[$part] = [];
                }
                $node = &$node[$part];
            }
            $node = $value;
            unset($node);
            $project->saveConfig($stored);
            $io->writeln("{$key} mis à jour.");

            return Command::SUCCESS;
        }
        $io->error("Action inconnue « {$action} » (get | set).");

        return Command::FAILURE;
    }
}
