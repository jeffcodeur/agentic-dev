<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Core\Orchestration\Orchestrator;
use AgenticDev\Core\Security\RiskAssessment;
use AgenticDev\Core\Security\SecurityRisk;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Process\Process;

/** P0-4, étape 2 : Security réévaluée pendant la mission (livrables, fichiers modifiés, instantané Git), tracée et rouverte. */
final class MissionRiskTest extends TestCase
{
    private const WAIVE = 'Pas d\'outils de test dans ce scénario';
    private const RICH = 'Lister les commandes du catalogue avec des filtres par date et par statut, puis les présenter dans un tableau trié et paginé pour les équipes internes du service.';

    private function gitRepo(): string
    {
        $root = $this->project();
        foreach ([['init', '-q'], ['add', '-A'], ['commit', '-q', '-m', 'base']] as $args) {
            (new Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        }

        return $root;
    }

    /** @param array<string, bool> $flags */
    private function start(Agentic $agentic, array $flags = ['security_sensitive' => false], string $description = 'Exporter les commandes'): string
    {
        return $agentic->orchestrator()->start('feature', $description, ['split' => true, 'flags' => ['has_backend' => true, 'has_frontend' => false, ...$flags]])->id;
    }

    private function deliverable(Agentic $agentic, string $id, string $file, ?string $content = null): void
    {
        $path = $agentic->state()->missionPath($id, $file);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content ?? "# {$file}\n" . self::RICH);
    }

    private function advance(Agentic $agentic, string $id, string $task, bool $withDeliverables = true): void
    {
        $o = $agentic->orchestrator();
        if ($withDeliverables) {
            foreach ($o->tasks($id)->get($task)->deliverables as $d) {
                if (str_ends_with($d, '.md')) {
                    $this->deliverable($agentic, $id, $d);
                }
            }
        }
        $o->startTask($id, $task);
        $o->report($id, $task, Task::DONE, 'ok ' . $task, self::WAIVE);
    }

    private function statusOf(Agentic $agentic, string $id, string $task): string
    {
        return $agentic->orchestrator()->tasks($id)->get($task)->status;
    }

    /** @return list<array<string, mixed>> */
    private function assessments(Agentic $agentic, string $id): array
    {
        $risk = json_decode((string) file_get_contents($agentic->state()->missionPath($id, 'risk.json')), true);

        return $risk['assessments'];
    }

    /** @return array<string, mixed> */
    private function last(Agentic $agentic, string $id): array
    {
        $all = $this->assessments($agentic, $id);

        return $all[array_key_last($all)];
    }

    private function decisions(Agentic $agentic, string $id): string
    {
        return (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md'));
    }

    private function toBackend(Agentic $agentic, string $id): void
    {
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $this->advance($agentic, $id, $phase);
        }
    }

    public function testStartTakesAGitSnapshotAndTracesTheFirstVerdict(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic);

        $risk = json_decode((string) file_get_contents($agentic->state()->missionPath($id, 'risk.json')), true);
        $this->assertIsArray($risk['start_snapshot']);
        $this->assertNotEmpty($risk['start_snapshot']['head']);
        $first = $risk['assessments'][0];
        $this->assertSame('start', $first['trigger']);
        $this->assertSame(RiskAssessment::NONE, $first['level']);
        $this->assertStringContainsString('Risque de sécurité (start) : none_detected', $this->decisions($agentic, $id));
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));
    }

    public function testNonSensitiveWorkKeepsSecuritySkipped(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        file_put_contents($root . '/src_export.php', '<?php // export CSV');
        $this->advance($agentic, $id, 'backend');

        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));
        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::NONE, $last['level']);
        $this->assertSame(['src_export.php'], $last['files']);
        $this->assertSame([], $last['incomplete']);
    }

    public function testSensitiveFileModifiedByTheMissionReopensSkippedSecurity(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));

        mkdir($root . '/src/Auth', 0775, true);
        file_put_contents($root . '/src/Auth/Login.php', '<?php // login');
        $this->advance($agentic, $id, 'backend');

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $this->assertTrue($agentic->state()->load($id)->flags['security_sensitive']);
        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::REQUIRED, $last['level']);
        $this->assertSame('task_done:backend', $last['trigger']);
        $this->assertStringContainsString('src/Auth/Login.php', implode(' ', $last['reasons']));
        $this->assertStringContainsString('Security « security » rouverte', $this->decisions($agentic, $id));
        $events = array_column($agentic->state()->load($id)->history, 'event');
        $this->assertContains('security_reopened', $events);
        $this->assertContains('risk_assessed', $events);
    }

    public function testRiskInADeliverableReopensSecurityEvenWithoutSensitiveFiles(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic);
        $this->deliverable($agentic, $id, 'DESIGN.md', "# Design\n" . self::RICH . "\nLes images sont déposées par un upload côté admin.");
        $this->advance($agentic, $id, 'analysis');
        $this->advance($agentic, $id, 'architecture', false);

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::REQUIRED, $last['level']);
        $this->assertStringContainsString('DESIGN.md', implode(' ', $last['reasons']));
    }

    public function testIncompleteDeliverableIsUnknownAndReopensSecurity(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic, []);
        $this->deliverable($agentic, $id, 'PRD.md', 'ok');
        $this->advance($agentic, $id, 'analysis', false);

        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::UNKNOWN, $last['level']);
        $this->assertStringContainsString('PRD.md', implode(' ', $last['incomplete']));
        $this->assertStringContainsString('USER_STORIES.md (absent', implode(' ', $last['incomplete']));
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    public function testShortDescriptionStaysUsable(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic, [], 'Tri des commandes');
        $this->assertSame(RiskAssessment::NONE, $this->assessments($agentic, $id)[0]['level']);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));
    }

    public function testOutsideGitFilesAreUndeterminableOnceCodeExists(): void
    {
        $agentic = new Agentic($this->project());
        $id = $this->start($agentic, []);
        $this->assertSame(RiskAssessment::NONE, $this->assessments($agentic, $id)[0]['level'], 'avant tout développement, aucun fichier à examiner');
        $this->toBackend($agentic, $id);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));

        $this->advance($agentic, $id, 'backend');
        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::UNKNOWN, $last['level']);
        $this->assertNull($last['files']);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'), 'unknown se traite comme required');
    }

    private function waive(Agentic $agentic, string $id): void
    {
        $agentic->orchestrator()->report($id, 'security', Task::SKIPPED, 'sans objet', 'Revue de sécurité faite hors outil par le RSSI');
    }

    public function testForcedFalseFlagIsNoLongerABypass(): void
    {
        $agentic = new Agentic($this->project());
        $id = $this->start($agentic); // security_sensitive=false explicite, aucune dérogation
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');

        $this->assertSame(RiskAssessment::UNKNOWN, $this->last($agentic, $id)['level']);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    public function testWrittenWaiverCoversUnknownButANewFirmRiskInvalidatesIt(): void
    {
        $agentic = new Agentic($this->project());
        $id = $this->start($agentic);
        $this->waive($agentic, $id);
        $this->assertStringContainsString('Dérogation Security « security » liée à la dernière évaluation', $this->decisions($agentic, $id));
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');
        $this->assertSame(RiskAssessment::UNKNOWN, $this->last($agentic, $id)['level']);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'), 'unknown couvert par une dérogation explicite');
        $this->assertStringContainsString('maintenue', $this->decisions($agentic, $id));

        $o = $agentic->orchestrator();
        $this->deliverable($agentic, $id, 'reports/qa.md', "# QA\n" . self::RICH . "\nVérifier le paiement par carte.");
        $o->startTask($id, 'qa');
        $o->report($id, 'qa', Task::DONE, 'qa', self::WAIVE);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $this->assertStringContainsString('Dérogation Security « security » invalidée', $this->decisions($agentic, $id));
        $risk = json_decode((string) file_get_contents($agentic->state()->missionPath($id, 'risk.json')), true);
        $this->assertFalse($risk['waivers']['security']['active']);
        $this->assertSame('task_done:qa', $risk['waivers']['security']['invalidated_by']);
    }

    public function testWaiverIsTiedToTheFirmRisksOfItsEvaluation(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic, ['security_sensitive' => false], 'Ajouter le login des utilisateurs');
        $this->assertSame(RiskAssessment::REQUIRED, $this->last($agentic, $id)['level']);
        $this->waive($agentic, $id);
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');
        $this->assertSame(RiskAssessment::REQUIRED, $this->last($agentic, $id)['level']);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'), 'mêmes risques fermes que ceux couverts');

        $this->deliverable($agentic, $id, 'reports/qa.md', "# QA\n" . self::RICH . "\nTester l'upload des avatars.");
        $o = $agentic->orchestrator();
        $o->startTask($id, 'qa');
        $o->report($id, 'qa', Task::DONE, 'qa', self::WAIVE);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'), 'un risque ferme absent de l\'évaluation couverte invalide la dérogation');
    }

    public function testOldWaiverNeverNeutralisesANewSensitiveFile(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->waive($agentic, $id);
        $this->toBackend($agentic, $id);
        mkdir($root . '/src/Auth', 0775, true);
        file_put_contents($root . '/src/Auth/Login.php', '<?php');
        $this->advance($agentic, $id, 'backend');

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $this->assertStringContainsString('Dérogation Security « security » invalidée', $this->decisions($agentic, $id));
        $this->assertStringContainsString('src/Auth/Login.php', $this->decisions($agentic, $id));
    }

    public function testRepositoryWithoutInitialCommitStaysCautious(): void
    {
        $root = $this->project();
        (new Process(['git', '-C', $root, 'init', '-q']))->mustRun();
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        file_put_contents($root . '/export.php', '<?php // export');
        $this->advance($agentic, $id, 'backend');

        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::UNKNOWN, $last['level']);
        $this->assertNull($last['files']);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    public function testMoreThanTwoThousandModifiedFilesAtStartStaysCautious(): void
    {
        $root = $this->gitRepo();
        mkdir($root . '/bulk');
        for ($i = 0; $i <= 2000; ++$i) {
            file_put_contents($root . "/bulk/f{$i}.txt", (string) $i);
        }
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->assertNull(json_decode((string) file_get_contents($agentic->state()->missionPath($id, 'risk.json')), true)['start_snapshot']);
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');

        $this->assertSame(RiskAssessment::UNKNOWN, $this->last($agentic, $id)['level']);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    public function testMoreThanTwoThousandFilesModifiedDuringTheMissionStaysCautious(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        mkdir($root . '/bulk');
        for ($i = 0; $i <= 2000; ++$i) {
            file_put_contents($root . "/bulk/f{$i}.txt", (string) $i);
        }
        $this->advance($agentic, $id, 'backend');

        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::UNKNOWN, $last['level']);
        $this->assertNull($last['files']);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    public function testRejectCorrectionTouchingASensitivePathReopensIgnoredSecurity(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        file_put_contents($root . '/export.php', '<?php // export');
        $this->advance($agentic, $id, 'backend');
        $this->deliverable($agentic, $id, 'reports/qa.md', "# QA\n" . self::RICH . "\nDéfaut : la pagination est fausse.");
        $o->startTask($id, 'qa');
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));

        $o->reject($id, 'qa', 'La pagination est fausse', ['backend']);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'), 'rien de sensible tant que la correction n\'est pas faite');

        mkdir($root . '/app/Policies', 0775, true);
        file_put_contents($root . '/app/Policies/OrderPolicy.php', '<?php // policy');
        $o->startTask($id, 'backend');
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'backend');
        $o->report($id, 'backend', Task::DONE, 'corrigé');

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'qa'));
        $last = $this->last($agentic, $id);
        $this->assertSame(RiskAssessment::REQUIRED, $last['level']);
        $this->assertStringContainsString('OrderPolicy.php', implode(' ', $last['reasons']));
        $this->assertContains('app/Policies/OrderPolicy.php', $last['files']);
    }

    public function testReopenedSecurityInvalidatesAndArchivesWhatHadAdvanced(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $this->start($agentic);
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');
        $this->advance($agentic, $id, 'qa');
        $o->startTask($id, 'review');
        $this->deliverable($agentic, $id, 'reports/review.md', 'Revue : RAS');
        $o->report($id, 'review', Task::DONE, 'ok', self::WAIVE);
        // Un risque apparaît ensuite dans un livrable d'une phase terminée.
        $this->deliverable($agentic, $id, 'DESIGN.md', "# Design\n" . self::RICH . "\nAuthentification par mot de passe.");
        $o->startTask($id, 'final');
        $this->deliverable($agentic, $id, 'reports/final.md', "# Final\n" . self::RICH);
        $o->report($id, 'final', Task::DONE, 'ok', self::WAIVE);

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'review'));
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'final'));
        $this->assertFileDoesNotExist($agentic->state()->missionPath($id, 'reports/review.md'));
        $this->assertNotSame([], glob($agentic->state()->missionPath($id, 'reports/history/risk-*/*')));
        $this->assertNotSame('completed', $agentic->state()->load($id)->status);
    }

    public function testReportsOfSecurityAndReviewAreNotReadAsInput(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic, ['security_sensitive' => true]);
        $this->toBackend($agentic, $id);
        $this->advance($agentic, $id, 'backend');
        $this->advance($agentic, $id, 'qa');
        $this->deliverable($agentic, $id, 'reports/security.md', "# Sécurité\n" . self::RICH . "\nAucun problème de mot de passe ni de paiement.");
        $o = $agentic->orchestrator();
        $o->startTask($id, 'security');
        $o->report($id, 'security', Task::DONE, 'ok', self::WAIVE);

        foreach ($this->assessments($agentic, $id) as $a) {
            $this->assertStringNotContainsString('security.md', implode(' ', $a['reasons']));
        }
    }

    public function testRiskAssessmentLogIsBoundedAndSerializable(): void
    {
        $agentic = new Agentic($this->gitRepo());
        $id = $this->start($agentic);
        $first = $this->assessments($agentic, $id)[0];
        foreach (['at', 'trigger', 'level', 'demands_security', 'changed', 'reasons', 'ignored', 'files', 'incomplete'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }
    }

    public function testSecurityRiskTreatsIncompleteSourcesAsUnknownButFirmRiskWins(): void
    {
        $risk = new SecurityRisk();
        $unknown = $risk->assess(['description' => 'Tri des commandes'], [], ['DESIGN.md (absent)']);
        $this->assertSame(RiskAssessment::UNKNOWN, $unknown->level);
        $this->assertStringContainsString('DESIGN.md', implode(' ', $unknown->reasons));
        $firm = $risk->assess(['description' => 'Ajouter le login'], [], ['DESIGN.md (absent)']);
        $this->assertSame(RiskAssessment::REQUIRED, $firm->level);
        $this->assertSame(RiskAssessment::NONE, $risk->assess(['description' => 'Tri des commandes'])->level, 'sans source incomplète : inchangé');
    }

    public function testOrchestratorWithoutMonitorBehavesAsBefore(): void
    {
        $agentic = new Agentic($this->project());
        $o = new Orchestrator($agentic->state(), $agentic->workflows(), $agentic->agents(), $agentic->budget(), $agentic->analysis());
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true, 'flags' => ['security_sensitive' => false]])->id;
        $this->assertFileDoesNotExist($agentic->state()->missionPath($id, 'risk.json'));
        $this->assertSame('skipped', $o->tasks($id)->get('security')->status);
    }
}
