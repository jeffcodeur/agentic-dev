<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

use AgenticDev\Hooks\PreToolGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Point d'entrée du hook PreToolUse de Claude Code (JSON sur stdin, décision JSON sur stdout). */
final class HookPreToolCommand extends AgenticCommand
{
    public const SHORT = 'hook:pretool';

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Hook PreToolUse (usage interne, appelé par Claude Code)')->setHidden(true);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $raw = stream_get_contents(STDIN);
        $event = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($event)) {
            return Command::SUCCESS; // entrée illisible : ne bloque pas le travail
        }
        try {
            $agentic = $this->agentic($input);
            $guard = new PreToolGuard($agentic->approvals(), $agentic->budget(), $agentic->project->root);
            $response = $guard->evaluate($event);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'agentic hook : ' . $e->getMessage() . "\n"); // échec ouvert : le hook n'est pas un bac à sable

            return Command::SUCCESS;
        }
        if ($response !== null) {
            $output->writeln(json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return Command::SUCCESS;
    }
}
