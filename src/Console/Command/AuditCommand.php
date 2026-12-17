<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

final class AuditCommand extends MissionCommand
{
    public const SHORT = 'audit';
    public const WORKFLOW = 'audit';
    public const NEEDS_DESCRIPTION = false;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription("Crée une mission d'audit du projet (lecture seule)");
    }

    protected function defaultDescription(): string
    {
        return 'Audit du projet';
    }
}
