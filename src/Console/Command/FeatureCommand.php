<?php

declare(strict_types=1);

namespace AgenticDev\Console\Command;

final class FeatureCommand extends MissionCommand
{
    public const SHORT = 'feature';
    public const WORKFLOW = 'feature';
    public const NEEDS_DESCRIPTION = true;

    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Crée une mission de fonctionnalité (analyse → conception → code → QA → revue)');
    }

    protected function defaultDescription(): string
    {
        return 'feature';
    }
}
