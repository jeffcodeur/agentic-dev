<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Core\Agents\AgentRegistry;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Core\Tasks\TaskManager;
use AgenticDev\Core\Workflow\Phase;
use AgenticDev\Core\Workflow\Workflow;
use AgenticDev\Support\Json;
use AgenticDev\Tests\TestCase;

final class CoreTest extends TestCase
{
    public function testBundledAgentsLoadAndAreShort(): void
    {
        $agents = AgentRegistry::fromDirectory(Agentic::resources('core/agents'));
        foreach (['orchestrator', 'business-analyst', 'software-architect', 'backend-engineer', 'frontend-engineer', 'fullstack-engineer', 'qa-engineer', 'security-engineer', 'code-reviewer', 'devops-engineer'] as $id) {
            $this->assertTrue($agents->has($id), "agent manquant : {$id}");
        }
        foreach ($agents->all() as $agent) {
            $this->assertLessThan(1800, mb_strlen($agent->instructions), "instructions trop longues : {$agent->id}");
            $this->assertStringContainsString('30 lignes', $agent->instructions);
        }
        $this->assertSame(['backend-engineer', 'frontend-engineer', 'fullstack-engineer'], array_map(static fn ($a) => $a->id, $agents->developers()));
    }

    public function testDuplicateAgentIsRejectedButOverrideAllowed(): void
    {
        $agents = AgentRegistry::fromDirectory(Agentic::resources('core/agents'));
        $copy = $agents->get('qa-engineer');
        try {
            $agents->register($copy);
            $this->fail('un doublon doit être refusé');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $agents->override($copy);
        $this->assertTrue($agents->has('qa-engineer'));
    }

    public function testBundledWorkflowsAreValidAndUseKnownAgents(): void
    {
        $workflows = (new Agentic($this->project()))->workflows();
        $ids = array_keys($workflows->all());
        sort($ids);
        $this->assertSame(['audit', 'bugfix', 'feature', 'init', 'project', 'release'], $ids);
        $order = $workflows->get('feature')->order();
        $this->assertSame('analysis', $order[0]);
        $this->assertSame('final', end($order));
        $this->assertLessThan((int) array_search('backend', $order, true), (int) array_search('planning', $order, true));
    }

    public function testWorkflowRejectsCyclesAndUnknownDependencies(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Workflow('w', 'W', '', 'feature', [new Phase('a', 'x', 'A', ['b']), new Phase('b', 'x', 'B', ['a'])]);
    }

    public function testWorkflowRejectsUnknownDependency(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Workflow('w', 'W', '', 'feature', [new Phase('a', 'x', 'A', ['zzz'])]);
    }

    public function testTasksRespectDependenciesAndCorrectionLimit(): void
    {
        $tasks = new TaskManager([new Task('a', 'A', 'qa'), new Task('b', 'B', 'qa', ['a'])], 3);
        $this->assertSame(['a'], array_map(static fn ($t) => $t->id, $tasks->ready()));
        try {
            $tasks->start('b');
            $this->fail('b ne doit pas démarrer avant a');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
        $tasks->fail('a', '1');
        $this->assertSame(Task::FAILED, $tasks->get('a')->status);
        $this->assertCount(1, $tasks->ready(), 'une tâche échouée avec tentatives restantes reste reprenable');
        $tasks->fail('a', '2');
        $tasks->fail('a', '3');
        $this->assertSame(Task::BLOCKED, $tasks->get('a')->status);
        $this->assertSame([], $tasks->ready());
        $this->assertFalse($tasks->isComplete());
    }

    public function testSkippedSatisfiesDependenciesAndCompletes(): void
    {
        $tasks = new TaskManager([new Task('a', 'A', 'qa'), new Task('b', 'B', 'qa', ['a'])]);
        $tasks->skip('a', 'non applicable');
        $tasks->complete('b', 'ok');
        $this->assertTrue($tasks->isComplete());
    }

    public function testTasksRoundTripThroughJson(): void
    {
        $tasks = new TaskManager([new Task('a', 'A', 'qa', [], 2, ['crit'], ['x.md'])]);
        $tasks->start('a');
        $copy = TaskManager::fromArray(Json::decode(Json::encode($tasks->toArray())));
        $this->assertSame(Task::IN_PROGRESS, $copy->get('a')->status);
        $this->assertSame(['crit'], $copy->get('a')->acceptance);
    }

    public function testBudgetPolicyModelsAndPremiumJustification(): void
    {
        $agentic = new Agentic($this->project());
        $budget = $agentic->budget();
        $this->assertSame('sonnet', $budget->modelFor('claude', 'standard'));
        $this->assertSame('haiku', $budget->modelFor('claude', 'economy'));
        $this->assertFalse($budget->checkModel('opus')['allowed']);
        $this->assertFalse($budget->checkModel('opus', 'court')['allowed']);
        $this->assertTrue($budget->checkModel('opus', 'Refactor d’architecture à fort risque')['allowed']);
        $this->assertTrue($budget->checkModel('sonnet')['allowed']);
        $this->assertTrue($budget->canStartDeveloper(1));
        $this->assertFalse($budget->canStartDeveloper(2));
        $this->assertSame(3, $budget->correctionLimit());
    }

    public function testModelNamesAreConfigurable(): void
    {
        $root = $this->project(['.agentic/config.json' => '{"budget":{"default_model":"my-future-model","models":{"claude":{"economy":"tiny"}}}}']);
        $budget = (new Agentic($root))->budget();
        $this->assertSame('my-future-model', $budget->modelFor('claude', 'standard'));
        $this->assertSame('tiny', $budget->modelFor('claude', 'economy'));
    }

    public function testBudgetLedgerReportAndRetention(): void
    {
        $root = $this->project();
        $budget = (new Agentic($root))->budget();
        $budget->record('m1', 'qa-engineer', 'standard');
        $budget->record('m1', 'qa-engineer', 'standard');
        $this->assertSame(2, $budget->report('m1')['by_agent']['qa-engineer']);
        $this->assertStringContainsString('ni un relevé de jetons', $budget->report()['notice']);
        $this->assertSame(0, $budget->prune());
        $old = json_encode(['at' => '2020-01-01T00:00:00+00:00', 'mission' => 'm0', 'agent' => 'x', 'tier' => 'standard']) . "\n";
        file_put_contents($root . '/.agentic/logs/usage.jsonl', $old, FILE_APPEND);
        $this->assertSame(1, $budget->prune());
        $this->assertCount(2, $budget->events());
    }

    public function testApprovalRulesAndRegistry(): void
    {
        $root = $this->project();
        $approvals = (new Agentic($root))->approvals();
        $this->assertSame('deny', $approvals->classifyCommand('rm -rf /')?->decision);
        $this->assertSame('deny', $approvals->classifyCommand('php artisan migrate:fresh')?->decision);
        $this->assertSame('deny', $approvals->classifyCommand('git push origin main --force')?->decision);
        $this->assertSame('ask', $approvals->classifyCommand('composer require x/y')?->decision);
        $this->assertNull($approvals->classifyCommand('php artisan test'));
        $this->assertSame('ask', $approvals->classifyPath('.env')?->decision);
        $this->assertSame('ask', $approvals->classifyPath('./.env.production')?->decision);
        $this->assertNull($approvals->classifyPath('.env.example'));

        $req = $approvals->request('production', 'déployer la v1');
        $this->assertFalse($approvals->isGranted($req['id']));
        try {
            $approvals->resolve($req['id'], true, '  ');
            $this->fail('approbateur anonyme accepté');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $approvals->resolve($req['id'], true, 'Alice');
        $this->assertTrue($approvals->isGranted($req['id']));
        $this->expectException(\DomainException::class);
        $approvals->resolve($req['id'], false, 'Alice');
    }
}
