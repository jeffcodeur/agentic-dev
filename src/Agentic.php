<?php

declare(strict_types=1);

namespace AgenticDev;

use AgenticDev\Adapters\AdapterRegistry;
use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Core\Approval\ApprovalManager;
use AgenticDev\Core\Budget\BudgetManager;
use AgenticDev\Core\Budget\BudgetPolicy;
use AgenticDev\Core\Correction\SecurityImpact;
use AgenticDev\Core\Evidence\CompletionGate;
use AgenticDev\Core\Evidence\EvidenceStore;
use AgenticDev\Core\Orchestration\Orchestrator;
use AgenticDev\Core\Project\ModuleExpander;
use AgenticDev\Core\Project\ModulesValidator;
use AgenticDev\Core\Project\ProjectStatus;
use AgenticDev\Core\Quality\QualityManager;
use AgenticDev\Core\Security\MissionRiskMonitor;
use AgenticDev\Core\Security\SecurityRisk;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Workflow\Workflow;
use AgenticDev\Core\Workflow\WorkflowEngine;
use AgenticDev\Detection\ProjectAnalysis;
use AgenticDev\Detection\ProjectAnalyzer;
use AgenticDev\Detection\ProjectContext;
use AgenticDev\Installation\Installer;
use AgenticDev\Integrations\IntegrationContext;
use AgenticDev\Integrations\IntegrationRegistry;
use AgenticDev\Support\GitState;
use AgenticDev\Support\Json;

/** Point d'assemblage : relie le Core, les adaptateurs et un projet donné. */
final class Agentic
{
    public readonly Project $project;
    private ?AgentRegistry $agents = null;
    private ?AdapterRegistry $adapterRegistry = null;
    private ?ProjectAnalysis $analysis = null;

    public function __construct(string $root, ?AdapterRegistry $adapters = null)
    {
        $this->project = new Project($root);
        $this->adapterRegistry = $adapters;
    }

    public static function resources(string $relative = ''): string
    {
        return dirname(__DIR__) . '/resources' . ($relative === '' ? '' : '/' . $relative);
    }

    public function adapters(): AdapterRegistry
    {
        return $this->adapterRegistry ??= AdapterRegistry::defaults();
    }

    public function analysis(): ProjectAnalysis
    {
        return $this->analysis ??= (new ProjectAnalyzer($this->adapters()))->analyze($this->project->root);
    }

    public function agents(): AgentRegistry
    {
        if ($this->agents === null) {
            $registry = AgentRegistry::fromDirectory(self::resources('core/agents'));
            $custom = $this->project->stateDir('agents');
            if (is_dir($custom)) {
                foreach (AgentRegistry::fromDirectory($custom)->all() as $agent) {
                    $registry->override($agent);
                }
            }
            $this->agents = $registry;
        }

        return $this->agents;
    }

    public function workflows(): WorkflowEngine
    {
        return WorkflowEngine::fromDirectories($this->agents(), [
            self::resources('core/workflows'),
            $this->project->stateDir('workflows'),
        ]);
    }

    public function budgetPolicy(): BudgetPolicy
    {
        $defaults = Json::readFile(self::resources('core/policies/budget.json'));
        $override = (array) ($this->project->config()['budget'] ?? []);

        return BudgetPolicy::fromArrays($defaults, $override);
    }

    public function budget(): BudgetManager
    {
        return new BudgetManager($this->budgetPolicy(), $this->project->stateDir('logs/usage.jsonl'));
    }

    public function approvals(): ApprovalManager
    {
        $extra = [];
        foreach ($this->analysis()->adapters as $adapter) {
            array_push($extra, ...$adapter->sensitivePaths());
        }

        return ApprovalManager::fromPolicy(
            Json::readFile(self::resources('core/policies/approval.json')),
            $this->project->stateDir('approvals.json'),
            $extra,
        );
    }

    public function state(): StateManager
    {
        return new StateManager($this->project);
    }

    public function quality(): QualityManager
    {
        $skip = array_map('strval', (array) ($this->project->config()['quality']['skip'] ?? []));
        $tools = array_values(array_filter($this->analysis()->tools, static fn ($t): bool => !in_array($t->id, $skip, true)));
        $problems = [];
        foreach ($this->analysis()->adapters as $adapter) {
            array_push($problems, ...$adapter->preflight(new ProjectContext($this->project->root)));
        }

        return new QualityManager($this->project->root, $tools, $problems);
    }

    public function orchestrator(): Orchestrator
    {
        return new Orchestrator($this->state(), $this->workflows(), $this->agents(), $this->budget(), $this->analysis(), $this->completionGate(), $this->git(), new SecurityImpact($this->approvals()), new MissionRiskMonitor($this->state(), new SecurityRisk($this->approvals()), $this->git()));
    }

    public function git(): GitState
    {
        return new GitState($this->project->root);
    }

    public function evidence(): EvidenceStore
    {
        return new EvidenceStore($this->state());
    }

    public function completionGate(): CompletionGate
    {
        return new CompletionGate($this->evidence(), $this->git(), $this->state(), $this->modulesValidator());
    }

    public function modulesValidator(): ModulesValidator
    {
        $featureWorkflows = array_keys(array_filter($this->workflows()->all(), static fn (Workflow $w): bool => $w->kind === 'feature'));

        return new ModulesValidator($this->state(), new SecurityRisk($this->approvals()), $featureWorkflows);
    }

    public function projectStatus(): ProjectStatus
    {
        return new ProjectStatus($this->state(), $this->orchestrator(), $this->modulesValidator());
    }

    public function moduleExpander(): ModuleExpander
    {
        return new ModuleExpander($this->state(), $this->orchestrator(), $this->modulesValidator());
    }

    public function integrations(): IntegrationRegistry
    {
        return IntegrationRegistry::defaults();
    }

    public function integrationContext(): IntegrationContext
    {
        return new IntegrationContext($this->analysis(), $this->agents(), $this->workflows(), $this->budget());
    }

    public function installer(): Installer
    {
        return new Installer($this->project);
    }
}
