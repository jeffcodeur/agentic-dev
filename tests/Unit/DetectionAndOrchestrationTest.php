<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;

final class DetectionAndOrchestrationTest extends TestCase
{
    public function testDetectsLaravelSymfonyAndPlainPhp(): void
    {
        $laravel = (new Agentic($this->project([], 'laravel')))->analysis();
        $this->assertSame('laravel', $laravel->framework);
        $this->assertSame(['php', 'laravel'], $laravel->adapterIds());

        $symfony = (new Agentic($this->project([], 'symfony')))->analysis();
        $this->assertSame('symfony', $symfony->framework);
        $this->assertSame(['php', 'symfony'], $symfony->adapterIds());

        $plain = (new Agentic($this->project()))->analysis();
        $this->assertNull($plain->framework);
        $this->assertSame(['php'], $plain->adapterIds());

        $empty = (new Agentic($this->project([], 'empty')))->analysis();
        $this->assertSame([], $empty->adapterIds());
        $this->assertSame('unknown', $empty->language);
    }

    public function testDetectsExistingIntegrationsAndFrontend(): void
    {
        $a = (new Agentic($this->project(['.claude/settings.json' => '{}', '.cursor/rules/a.mdc' => 'x', 'resources/js/app.js' => ''], 'laravel')))->analysis();
        $this->assertSame(['claude', 'cursor'], $a->integrations);
        $this->assertTrue($a->flags['has_frontend']);
        $this->assertSame([], (new Agentic($this->project()))->analysis()->integrations);
    }

    public function testQualityToolsComeOnlyFromAdaptersAndRejectUnknownIds(): void
    {
        $quality = (new Agentic($this->project([], 'laravel')))->quality();
        $ids = array_map(static fn ($t) => $t->id, $quality->available());
        $this->assertContains('tests', $ids);
        $this->expectException(\InvalidArgumentException::class);
        $quality->run(['rm -rf /']);
    }

    public function testLaravelPreflightRefusesCachedConfig(): void
    {
        $quality = (new Agentic($this->project(['bootstrap/cache/config.php' => '<?php return [];'], 'laravel')))->quality();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/config/i');
        $quality->run();
    }

    public function testFeatureMissionPlanSkipsInapplicablePhasesWithReason(): void
    {
        $agentic = new Agentic($this->project()); // pas de frontend
        $o = $agentic->orchestrator();
        $m = $o->start('feature', 'Ajouter un panier', ['split' => true]);
        $tasks = $o->tasks($m->id);
        $this->assertSame(Task::SKIPPED, $tasks->get('frontend')->status);
        $this->assertStringContainsString('split_frontend', $tasks->get('frontend')->result);
        $this->assertSame(Task::SKIPPED, $tasks->get('security')->status);
        $this->assertSame(Task::PENDING, $tasks->get('backend')->status);
        $this->assertSame(['analysis'], array_map(static fn ($t) => $t->id, $o->next($m->id)));
    }

    public function testSensitiveDescriptionActivatesSecurityPhase(): void
    {
        $o = (new Agentic($this->project()))->orchestrator();
        $m = $o->start('feature', 'Ajouter le paiement par carte et le login', ['split' => true]);
        $this->assertSame(Task::PENDING, $o->tasks($m->id)->get('security')->status);
    }

    public function testLightModeRequiresJustificationAndIsLogged(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        try {
            $o->start('feature', 'Petit libellé', ['light' => true]);
            $this->fail('light sans justification accepté');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $m = $o->start('feature', 'Changer un libellé', ['light' => true, 'justification' => 'Texte seul, aucune logique']);
        $tasks = $o->tasks($m->id);
        $this->assertSame(Task::SKIPPED, $tasks->get('analysis')->status);
        $this->assertSame(Task::SKIPPED, $tasks->get('architecture')->status);
        $this->assertStringContainsString('Texte seul', (string) file_get_contents($agentic->state()->missionPath($m->id, 'decisions.md')));
        $this->assertSame(['planning'], array_map(static fn ($t) => $t->id, $o->next($m->id)));
    }

    public function testHandoffNotesAreAnnouncedAndOversizedDocumentsRefused(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes')->id;
        $this->assertStringContainsString('handoff/analysis.md (3000 octets au plus', $o->kickoff($id));

        $o->startTask($id, 'analysis');
        $note = $agentic->state()->missionPath($id, 'handoff/analysis.md');
        file_put_contents($note, str_repeat('a', 3001));
        try {
            $o->report($id, 'analysis', Task::DONE, 'PRD rédigé');
            $this->fail('note trop longue acceptée');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('handoff/analysis.md', $e->getMessage());
        }
        file_put_contents($note, 'Voir src/Orders.php:12');
        $o->report($id, 'analysis', Task::DONE, 'PRD rédigé');
        $this->assertStringContainsString('Lire avant d\'explorer le code : .agentic/missions/' . $id . '/handoff/analysis.md', $o->kickoff($id));

        $o->startTask($id, 'architecture');
        file_put_contents($agentic->state()->missionPath($id, 'artifacts/DESIGN.md'), str_repeat('a', 8001));
        $o->report($id, 'architecture', Task::DONE, 'Conception rédigée', 'Refonte large, détail nécessaire');
        $this->assertStringContainsString('Dérogation à la taille', (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md')));
    }

    public function testMissionResumesAfterInterruptionWithoutRedoingDoneWork(): void
    {
        $root = $this->project();
        $o = (new Agentic($root))->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true])->id;
        $o->startTask($id, 'analysis');
        $o->report($id, 'analysis', Task::DONE, 'PRD rédigé');
        $o->startTask($id, 'architecture');
        // « session interrompue » : on repart d'une instance neuve, uniquement depuis le disque
        $fresh = (new Agentic($root))->orchestrator();
        $summary = $fresh->summary($id);
        $this->assertSame(1, $summary['counts'][Task::DONE]);
        $this->assertSame(1, $summary['counts'][Task::IN_PROGRESS]);
        $kickoff = $fresh->kickoff($id);
        $this->assertStringNotContainsString('[analysis]', $kickoff, 'une tâche terminée ne doit pas être reproposée');
        $this->assertStringContainsString('Déjà terminées ou ignorées (ne pas refaire) : analysis', $kickoff);
        $this->assertSame(MissionState::ACTIVE, (new Agentic($root))->state()->load($id)->status);
        $this->assertSame('PRD rédigé', $fresh->tasks($id)->get('analysis')->result);
    }

    public function testParallelDevelopersAreLimitedByPolicy(): void
    {
        $root = $this->project(['resources/js/a.js' => '', '.agentic/config.json' => '{"budget":{"max_parallel_developers":1}}'], 'laravel');
        $o = (new Agentic($root))->orchestrator();
        $id = $o->start('feature', 'Page profil', ['split' => true])->id;
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $o->startTask($id, $phase);
            $o->report($id, $phase, Task::DONE, 'ok ' . $phase);
        }
        $ready = array_map(static fn ($t) => $t->id, $o->next($id));
        $this->assertCount(1, $ready, 'un seul développeur proposé quand la limite est 1');
        $o->startTask($id, $ready[0]);
        $this->assertSame([], $o->next($id), 'plus aucun développeur tant que le premier est en cours');
        $other = $ready[0] === 'backend' ? 'frontend' : 'backend';
        $this->expectException(\DomainException::class);
        $o->startTask($id, $other);
    }

    public function testDefaultPolicyAllowsTwoParallelDevelopers(): void
    {
        $root = $this->project(['resources/js/a.js' => ''], 'laravel');
        $o = (new Agentic($root))->orchestrator();
        $id = $o->start('feature', 'Page profil', ['split' => true])->id;
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $o->startTask($id, $phase);
            $o->report($id, $phase, Task::DONE, 'ok ' . $phase);
        }
        $this->assertEqualsCanonicalizing(['backend', 'frontend'], array_map(static fn ($t) => $t->id, $o->next($id)));
    }

    public function testMissionBlocksAfterThreeFailuresAndNeedsHuman(): void
    {
        $o = (new Agentic($this->project()))->orchestrator();
        $id = $o->start('feature', 'X feature', ['split' => true])->id;
        $o->startTask($id, 'analysis');
        for ($i = 1; $i <= 3; ++$i) {
            $o->report($id, 'analysis', Task::FAILED, "échec {$i}");
        }
        $summary = $o->summary($id);
        $this->assertSame(MissionState::BLOCKED, $summary['mission']['status']);
        $this->assertStringContainsString('Décision humaine', $summary['mission']['next_action']);
        $this->assertSame([], $o->next($id));
    }

    public function testCustomAgentOverrideFromProjectIsUsed(): void
    {
        $custom = "---\nid: qa-engineer\nname: QA maison\ndescription: QA spécifique\ntier: economy\ntools: [read, search]\n---\nInstructions maison. 30 lignes.";
        $agentic = new Agentic($this->project(['.agentic/agents/qa-engineer.md' => $custom]));
        $this->assertSame('QA maison', $agentic->agents()->get('qa-engineer')->name);
        $this->assertSame('economy', $agentic->agents()->get('qa-engineer')->tier);
    }

    public function testUnSeulDeveloppeurFullstackParDefaut(): void
    {
        $agentic = new Agentic($this->project(['resources/js/app.js' => ''], 'laravel'));
        $o = $agentic->orchestrator();
        $tasks = $o->tasks($o->start('feature', 'Page profil')->id);

        $this->assertSame(Task::PENDING, $tasks->get('fullstack')->status);
        $this->assertSame('fullstack-engineer', $tasks->get('fullstack')->agent);
        $this->assertSame(Task::SKIPPED, $tasks->get('backend')->status);
        $this->assertSame(Task::SKIPPED, $tasks->get('frontend')->status);
    }

    public function testLaConfigurationPeutSeparerLesDeveloppeurs(): void
    {
        $root = $this->project(['resources/js/app.js' => '', '.agentic/config.json' => '{"budget":{"split_developers":true}}'], 'laravel');
        $o = (new Agentic($root))->orchestrator();
        $tasks = $o->tasks($o->start('feature', 'Page profil')->id);

        $this->assertSame(Task::SKIPPED, $tasks->get('fullstack')->status);
        $this->assertSame(Task::PENDING, $tasks->get('backend')->status);
        $this->assertSame(Task::PENDING, $tasks->get('frontend')->status);
    }
}
