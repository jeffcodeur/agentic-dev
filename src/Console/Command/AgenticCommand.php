<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Agentic;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Base commune : une seule implémentation sert `vendor/bin/agentic <cmd>` et `php artisan agentic:<cmd>`.
 * Le nom (préfixé ou non) est fixé à la construction ; la racine du projet vient d'un résolveur injecté.
 */
abstract class AgenticCommand extends Command
{
    /** Nom court, sans préfixe. */
    public const SHORT = '';

    public function __construct(private readonly \Closure $rootResolver, string $prefix = '')
    {
        parent::__construct($prefix . static::SHORT);
        if ($prefix === '') {
            $this->setAliases(['agentic:' . static::SHORT]);
        }
    }

    protected function configure(): void
    {
        $this->addOption('project', 'p', InputOption::VALUE_REQUIRED, 'Racine du projet (défaut : détectée)');
    }

    protected function agentic(InputInterface $input): Agentic
    {
        $override = $input->getOption('project');
        $root = is_string($override) && $override !== '' ? $override : (string) ($this->rootResolver)();
        if (!is_dir($root)) {
            throw new \RuntimeException("Racine du projet introuvable : {$root}");
        }

        return new Agentic($root);
    }

    protected function requireInstalled(Agentic $agentic): void
    {
        if (!$agentic->project->isInstalled()) {
            throw new \RuntimeException("Agentic Dev n'est pas installé dans ce projet. Lancez d'abord : vendor/bin/agentic install");
        }
    }

    protected function io(InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): SymfonyStyle
    {
        return new SymfonyStyle($input, $output);
    }
}
