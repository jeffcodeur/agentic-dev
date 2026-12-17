<?php

declare(strict_types=1);

namespace AgenticDev\Integrations;

use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Core\Budget\BudgetManager;
use AgenticDev\Core\Workflow\WorkflowEngine;
use AgenticDev\Detection\ProjectAnalysis;

final class IntegrationContext
{
    public function __construct(
        public readonly ProjectAnalysis $analysis,
        public readonly AgentRegistry $agents,
        public readonly WorkflowEngine $workflows,
        public readonly BudgetManager $budget,
    ) {
    }
}
