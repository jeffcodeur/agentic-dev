<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class RejectCommand extends AgenticCommand
{
    public const SHORT = 'reject';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Renvoie du travail au développeur : une phase de validation (QA, revue) a trouvé des défauts')
            ->addArgument('mission', InputArgument::REQUIRED, 'Identifiant de mission')
            ->addArgument('task', InputArgument::REQUIRED, 'Phase qui rejette (qa, review…)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Motif : défauts, emplacements, reproduction (≥ 10 caractères, sans secrets)')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tâche de développement responsable (fullstack, ou backend / frontend) ; sans elle, une responsabilité ambiguë est escaladée à un humain')
            ->addOption('allow-extra', null, InputOption::VALUE_REQUIRED, 'Décision humaine écrite autorisant un cycle au-delà de la limite');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->io($input, $output);
        $agentic = $this->agentic($input);
        $this->requireInstalled($agentic);
        $reason = trim((string) ($input->getOption('reason') ?? ''));
        if ($reason === '') {
            $io->error('--reason est obligatoire : quels défauts, où, comment les reproduire.');

            return Command::FAILURE;
        }
        $targets = [];
        foreach ((array) $input->getOption('target') as $value) {
            array_push($targets, ...explode(',', (string) $value));
        }

        try {
            $result = $agentic->orchestrator()->reject(
                (string) $input->getArgument('mission'),
                (string) $input->getArgument('task'),
                $reason,
                $targets,
                (string) ($input->getOption('allow-extra') ?? ''),
            );
        } catch (\DomainException|\InvalidArgumentException|\OutOfBoundsException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ($result['status'] === 'escalated') {
            $io->warning($result['message']);

            return Command::FAILURE;
        }
        $io->writeln($result['message']);
        foreach ($result['archived'] as $path) {
            $io->writeln("Rapport conservé : {$path}");
        }

        return Command::SUCCESS;
    }
}
