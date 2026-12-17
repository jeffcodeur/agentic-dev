<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

final class ReleaseCommand extends MissionCommand
{
    public const SHORT = 'release';
    public const WORKFLOW = 'release';
    public const NEEDS_DESCRIPTION = false;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Crée une mission de préparation de release');
    }

    protected function defaultDescription(): string
    {
        return 'Préparation de release';
    }
}
