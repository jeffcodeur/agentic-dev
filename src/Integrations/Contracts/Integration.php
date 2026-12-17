<?php

declare(strict_types=1);

namespace AgenticDev\Integrations\Contracts;

use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Integrations\IntegrationContext;

interface Integration
{
    public function id(): string;

    public function label(): string;

    /** @return list<GeneratedFile> */
    public function files(IntegrationContext $context): array;
}
