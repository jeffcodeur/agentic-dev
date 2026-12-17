<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Registre des approbations humaines. Les règles par défaut rendent `agentic approve` lui-même soumis à confirmation. */
final class ApproveCommand extends AgenticCommand
{
    public const SHORT = 'approve';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Gère les approbations humaines : list | request <catégorie> <description> | grant <id> | deny <id>')
            ->addArgument('action', InputArgument::OPTIONAL, 'list | request | grant | deny', 'list')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Arguments de l\'action')
            ->addOption('by', null, InputOption::VALUE_REQUIRED, "Identité de l'approbateur (obligatoire pour grant/deny)")
            ->addOption('mission', null, InputOption::VALUE_REQUIRED, 'Mission concernée');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $approvals = $this->agentic($input)->approvals();
        $action = (string) $input->getArgument('action');
        $args = array_map('strval', (array) $input->getArgument('args'));

        try {
            switch ($action) {
                case 'list':
                    foreach ($approvals->all() as $a) {
                        $io->writeln(sprintf('%s [%s] %s — %s', $a['id'], $a['status'], $a['category'], $a['description']));
                    }

                    return Command::SUCCESS;
                case 'request':
                    if (count($args) < 2) {
                        $io->error('Usage : approve request <catégorie> <description>');

                        return Command::FAILURE;
                    }
                    $entry = $approvals->request(array_shift($args), implode(' ', $args), is_string($input->getOption('mission')) ? $input->getOption('mission') : null);
                    $io->writeln("Demande {$entry['id']} enregistrée : en attente d'un humain (agentic approve grant {$entry['id']} --by <nom>).");

                    return Command::SUCCESS;
                case 'grant':
                case 'deny':
                    if ($args === []) {
                        $io->error("Usage : approve {$action} <id> --by <nom>");

                        return Command::FAILURE;
                    }
                    $entry = $approvals->resolve($args[0], $action === 'grant', (string) ($input->getOption('by') ?? ''));
                    $io->writeln("{$entry['id']} → {$entry['status']} par {$entry['resolved_by']}");

                    return Command::SUCCESS;
            }
        } catch (\InvalidArgumentException|\DomainException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->error("Action inconnue « {$action} ».");

        return Command::FAILURE;
    }
}
