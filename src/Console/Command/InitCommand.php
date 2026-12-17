<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

final class InitCommand extends MissionCommand
{
    public const SHORT = 'init';
    public const WORKFLOW = 'init';
    public const NEEDS_DESCRIPTION = false;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription("Crée une mission d'initialisation / cartographie du projet");
    }

    protected function defaultDescription(): string
    {
        return 'Initialisation du projet';
    }
}
