<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Core\Workflow\Workflow;
use AgenticDev\Support\GitState;
use AgenticDev\Tests\TestCase;

/** P0-1 : une tâche à preuves exigées ne se clôture pas sur un simple résumé. */
final class EvidenceTest extends TestCase
{
    /** Mission de feature dont les phases amont sont terminées ; retourne [Agentic, id]. */
    private function missionReadyForBackend(string $root): array
    {
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true])->id;
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $o->startTask($id, $phase);
            $o->report($id, $phase, Task::DONE, 'ok ' . $phase);
        }
        $o->startTask($id, 'backend');

        return [$agentic, $id];
    }

    private function passingTools(): array
    {
        return ['vendor/bin/phpunit' => "#!/bin/sh\nexit 0\n", 'vendor/bin/phpstan' => "#!/bin/sh\nexit 0\n"];
    }

    public function testWorkflowsDeclareEvidenceAndRejectUnknownRequirement(): void
    {
        $feature = Workflow::fromArray(json_decode((string) file_get_contents(Agentic::resources('core/workflows/feature.json')), true));
        $this->assertSame(['checks'], $feature->phase('backend')->requires);
        $this->assertSame(['checks', 'deliverables'], $feature->phase('final')->requires);
        $this->assertSame([], $feature->phase('analysis')->requires);
        $this->expectException(\InvalidArgumentException::class);
        Workflow::fromArray(['id' => 'x', 'name' => 'x', 'phases' => [['id' => 'a', 'agent' => 'qa-engineer', 'requires' => ['magie']]]]);
    }

    public function testDoneWithoutEvidenceIsRefusedAndExplainsHow(): void
    {
        [$agentic, $id] = $this->missionReadyForBackend($this->project());
        $o = $agentic->orchestrator();
        try {
            $o->report($id, 'backend', Task::DONE, 'Tout est fait, vraiment');
            $this->fail('clôture acceptée sans preuve');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('aucun contrôle qualité enregistré', $e->getMessage());
            $this->assertStringContainsString("agentic verify {$id} backend", $e->getMessage());
        }
        $this->assertSame(Task::IN_PROGRESS, $o->tasks($id)->get('backend')->status, 'l\'état n\'a pas bougé');
    }

    public function testGreenVerifyAllowsCompletion(): void
    {
        $root = $this->project($this->passingTools());
        chmod($root . '/vendor/bin/phpunit', 0755);
        [$agentic, $id] = $this->missionReadyForBackend($root);
        $results = $agentic->quality()->run(['tests']);
        $agentic->evidence()->recordChecks($id, array_map(static fn ($r) => ['id' => $r->id, 'status' => $r->status], $results), $agentic->git()->fingerprint(), 'backend');
        $task = $agentic->orchestrator()->report($id, 'backend', Task::DONE, 'API livrée, tests verts');
        $this->assertSame(Task::DONE, $task->status);
    }

    public function testFailedOrNeverExecutedChecksDoNotCount(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true])->id;
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $o->startTask($id, $phase);
            $o->report($id, $phase, Task::DONE, 'ok');
        }
        $o->startTask($id, 'backend');
        $store = $agentic->evidence();

        $store->recordChecks($id, [['id' => 'tests', 'status' => 'fail']], null, 'backend');
        $this->assertStringContainsString('ont échoué', $this->refusal($o, $id));

        $store->recordChecks($id, [['id' => 'tests', 'status' => 'skipped']], null, 'backend');
        $this->assertStringContainsString("aucun contrôle n'a pu s'exécuter", $this->refusal($o, $id), 'tout « skipped » n\'est pas une preuve');
    }

    private function refusal(\AgenticDev\Core\Orchestration\Orchestrator $o, string $id): string
    {
        try {
            $o->report($id, 'backend', Task::DONE, 'fini');
        } catch (\DomainException $e) {
            return $e->getMessage();
        }
        $this->fail('clôture acceptée');
    }

    public function testWaiverNeedsWrittenReasonAndIsTraced(): void
    {
        [$agentic, $id] = $this->missionReadyForBackend($this->project());
        $o = $agentic->orchestrator();
        try {
            $o->report($id, 'backend', Task::DONE, 'fini', 'court');
            $this->fail('dérogation trop courte acceptée');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $task = $o->report($id, 'backend', Task::DONE, 'fini', 'Projet sans outils de test, validé avec le propriétaire');
        $this->assertSame(Task::DONE, $task->status);
        $this->assertStringStartsWith('[dérogation aux preuves]', $task->result);
        $decisions = (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md'));
        $this->assertStringContainsString('Dérogation aux preuves pour « backend »', $decisions);
        $this->assertStringContainsString('aucun contrôle qualité enregistré', $decisions);
    }

    public function testEvidencePhaseCannotBeSkippedByHandWithoutWaiver(): void
    {
        [$agentic, $id] = $this->missionReadyForBackend($this->project());
        $this->expectException(\DomainException::class);
        $agentic->orchestrator()->report($id, 'backend', Task::SKIPPED, 'pas nécessaire');
    }

    public function testDeliverablesMustExistAndBeNonEmpty(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        $id = $o->start('audit', 'Audit du projet')->id;
        $o->startTask($id, 'inventory');
        try {
            $o->report($id, 'inventory', Task::DONE, 'inventaire fait');
            $this->fail('clôture sans rapport');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('livrable absent ou vide : reports/inventory.md', $e->getMessage());
        }
        file_put_contents($agentic->state()->missionPath($id, 'reports/inventory.md'), '');
        $this->expectException(\DomainException::class);
        $o->report($id, 'inventory', Task::DONE, 'inventaire fait');
    }

    public function testDeliverablePresentLetsTaskComplete(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        $id = $o->start('audit', 'Audit du projet')->id;
        $o->startTask($id, 'inventory');
        file_put_contents($agentic->state()->missionPath($id, 'reports/inventory.md'), "# Inventaire\n");
        $this->assertSame(Task::DONE, $o->report($id, 'inventory', Task::DONE, 'inventaire fait')->status);
    }

    public function testMissionRecordsGitBaseRefAndDirtyState(): void
    {
        $git = static function (string $root, string ...$args): void {
            $p = new \Symfony\Component\Process\Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]);
            $p->mustRun();
        };
        $root = $this->project();
        $git($root, 'init', '-q');
        $git($root, 'add', '-A');
        $git($root, 'commit', '-q', '-m', 'base');
        $head = (new GitState($root))->head();
        $this->assertNotNull($head);

        $clean = (new Agentic($root))->orchestrator()->start('feature', 'Mission propre', ['split' => true])->id;
        file_put_contents($root . '/dirty.txt', 'x');
        $dirty = (new Agentic($root))->orchestrator()->start('feature', 'Mission sale', ['split' => true])->id;

        $state = (new Agentic($root))->state();
        $this->assertSame($head, $state->load($clean)->baseRef);
        $this->assertFalse($state->load($clean)->baseDirty);
        $this->assertTrue($state->load($dirty)->baseDirty);
        $this->assertStringContainsString($head, (string) file_get_contents($state->missionPath($clean, 'brief.md')));
        $this->assertStringContainsString('NON propre', (string) file_get_contents($state->missionPath($dirty, 'brief.md')));
    }

    public function testFingerprintChangesWithCodeButNotWithMissionReports(): void
    {
        $git = static function (string $root, string ...$args): void {
            (new \Symfony\Component\Process\Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        };
        $root = $this->project(['src.php' => '<?php // v1']);
        $git($root, 'init', '-q');
        $git($root, 'add', '-A');
        $git($root, 'commit', '-q', '-m', 'base');
        $g = new GitState($root);
        $before = $g->fingerprint();
        $this->assertNotNull($before);

        mkdir($root . '/.agentic/missions/x', 0775, true);
        file_put_contents($root . '/.agentic/missions/x/rapport.md', 'rapport');
        $this->assertSame($before, $g->fingerprint(), 'les fichiers de mission ne doivent pas invalider la preuve');

        file_put_contents($root . '/src.php', '<?php // v2');
        $afterEdit = $g->fingerprint();
        $this->assertNotSame($before, $afterEdit, 'modifier du code invalide la preuve');
        file_put_contents($root . '/src.php', '<?php // v3');
        $this->assertNotSame($afterEdit, $g->fingerprint(), 'même statut, contenu différent : empreinte différente');
        $this->assertNull((new GitState($this->project()))->fingerprint(), 'hors dépôt Git : pas d\'empreinte');
    }

    public function testStaleEvidenceIsRefusedWhenCodeChangesAfterVerify(): void
    {
        $git = static function (string $root, string ...$args): void {
            (new \Symfony\Component\Process\Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        };
        $root = $this->project(['src.php' => '<?php // v1']);
        $git($root, 'init', '-q');
        $git($root, 'add', '-A');
        $git($root, 'commit', '-q', '-m', 'base');
        [$agentic, $id] = $this->missionReadyForBackend($root);
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'backend');

        file_put_contents($root . '/src.php', '<?php // modifié après les tests');
        $this->assertStringContainsString('le code a changé', $this->refusal($agentic->orchestrator(), $id));

        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'backend');
        $this->assertSame(Task::DONE, $agentic->orchestrator()->report($id, 'backend', Task::DONE, 'ok')->status);
    }

    public function testMissionsCreatedBeforeThisFeatureAreNotBlocked(): void
    {
        [$agentic, $id] = $this->missionReadyForBackend($this->project());
        $file = $agentic->state()->missionPath($id, 'tasks.json');
        $data = json_decode((string) file_get_contents($file), true);
        foreach ($data['tasks'] as &$t) {
            unset($t['requires']);
        }
        file_put_contents($file, json_encode($data));
        $this->assertSame(Task::DONE, $agentic->orchestrator()->report($id, 'backend', Task::DONE, 'ancienne mission')->status);
    }
}
