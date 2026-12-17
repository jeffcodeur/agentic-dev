<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

final class BugfixCommand extends MissionCommand
{
    public const SHORT = 'bugfix';
    public const WORKFLOW = 'bugfix';
    public const NEEDS_DESCRIPTION = true;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Crée une mission de correction de bug');
    }

    protected function defaultDescription(): string
    {
        return 'bugfix';
    }
}
