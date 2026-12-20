<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Core\Correction\CorrectionLog;
use AgenticDev\Core\Orchestration\Orchestrator;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;

/** P0-3 : QA et revue renvoient le travail au développeur responsable, avec une limite de cycles et une trace complète. */
final class CorrectionTest extends TestCase
{
    private const WAIVE = 'Pas d\'outils de test dans ce scénario';

    /** @return array{0: Agentic, 1: string} mission feature dont le code est écrit et la QA démarrée */
    private function atQa(string $root, bool $backend = true, bool $frontend = true): array
    {
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true, 'flags' => ['has_backend' => $backend, 'has_frontend' => $frontend, 'security_sensitive' => false]])->id;
        // Dérogation explicite et tracée : sans elle, des fichiers indéterminables (hors Git) rouvrent Security (P0-4).
        $o->report($id, 'security', Task::SKIPPED, 'sans objet', 'Scénario de test sans enjeu de sécurité');
        foreach (['analysis', 'architecture', 'planning'] as $phase) {
            $this->advance($o, $id, $phase);
        }
        foreach (array_filter(['backend' => $backend, 'frontend' => $frontend]) as $dev => $_) {
            $this->advance($o, $id, $dev);
        }
        $o->startTask($id, 'qa');
        $this->report($agentic, $id, 'qa', 'Rapport QA : défauts');

        return [$agentic, $id];
    }

    private function advance(Orchestrator $o, string $id, string $task): void
    {
        $o->startTask($id, $task);
        $o->report($id, $task, Task::DONE, 'ok ' . $task, self::WAIVE);
    }

    private function report(Agentic $agentic, string $id, string $task, string $content): void
    {
        $path = $agentic->state()->missionPath($id, "reports/{$task}.md");
        file_put_contents($path, $content);
    }

    private function statusOf(Agentic $agentic, string $id, string $task): string
    {
        return $agentic->orchestrator()->tasks($id)->get($task)->status;
    }

    public function testQaFailureReopensBackendOnly(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $result = $agentic->orchestrator()->reject($id, 'qa', 'Export CSV : en-tête manquant (tests/ExportTest)', ['backend']);

        $this->assertSame('reopened', $result['status']);
        $this->assertSame(1, $result['cycle']);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'backend'));
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'frontend'), 'le frontend, non concerné, n\'est pas refait');
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'qa'), 'la QA est à refaire après la correction');
        $this->assertSame(['backend'], array_map(static fn (Task $t) => $t->id, $agentic->orchestrator()->next($id)));
        $this->assertSame(1, $agentic->orchestrator()->tasks($id)->get('backend')->reopened);
    }

    public function testQaFailureReopensFrontend(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $agentic->orchestrator()->reject($id, 'qa', 'Le bouton Exporter reste désactivé après chargement', ['frontend']);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'frontend'));
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'backend'));
        $this->assertSame(['frontend'], array_map(static fn (Task $t) => $t->id, $agentic->orchestrator()->next($id)));
    }

    public function testSingleDeveloperIsDeducedWithoutGuessing(): void
    {
        [$agentic, $id] = $this->atQa($this->project(), true, false);
        $result = $agentic->orchestrator()->reject($id, 'qa', 'Export CSV : en-tête manquant');

        $this->assertSame('reopened', $result['status']);
        $this->assertSame(['backend'], $result['targets']);
    }

    public function testReviewFailureReopensTheRightTaskAndInvalidatesDownstream(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        $o->report($id, 'qa', Task::DONE, 'qa ok', self::WAIVE);
        $this->assertSame(Task::SKIPPED, $this->statusOf($agentic, $id, 'security'));
        $o->startTask($id, 'review');
        $this->report($agentic, $id, 'review', 'Revue : requête N+1 dans le contrôleur');

        $result = $o->reject($id, 'review', 'Requête N+1 dans ExportController::index', ['backend']);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'backend'));
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'frontend'));
        $this->assertSame(Task::SKIPPED, $this->statusOf($agentic, $id, 'security'), 'une phase non applicable reste ignorée');
        $this->assertEqualsCanonicalizing(['qa', 'review'], $result['reset']);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'qa'));
    }

    public function testAmbiguousResponsibilityEscalatesInsteadOfGuessing(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $result = $agentic->orchestrator()->reject($id, 'qa', 'L\'export échoue mais la cause n\'est pas identifiée');

        $this->assertSame('escalated', $result['status']);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'backend'), 'aucune tâche rouverte');
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'frontend'));
        $this->assertSame(Task::BLOCKED, $this->statusOf($agentic, $id, 'qa'));
        $this->assertSame(MissionState::BLOCKED, $agentic->state()->load($id)->status);
        $this->assertSame(0, (new CorrectionLog($agentic->state()))->cyclesUsed($id), 'une escalade ne consomme pas de cycle');
        $this->assertStringContainsString('backend ou frontend', (string) file_get_contents($agentic->state()->missionPath($id, 'reports/escalation.md')));

        // La décision humaine : désigner la cible, la phase bloquée est acceptée.
        $resolved = $agentic->orchestrator()->reject($id, 'qa', 'Décision humaine : la cause est côté API', ['backend']);
        $this->assertSame('reopened', $resolved['status']);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'backend'));
    }

    public function testRejectionMustTargetAnUpstreamDeveloperTask(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        foreach (['analysis', 'final', 'inconnue'] as $bad) {
            try {
                $o->reject($id, 'qa', 'Motif suffisamment long ici', [$bad]);
                $this->fail("cible invalide acceptée : {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\DomainException::class);
        $o->reject($id, 'backend', 'Un développeur ne se rejette pas lui-même', ['backend']);
    }

    public function testTwoSuccessfulCyclesThenValidation(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        foreach ([1, 2] as $cycle) {
            $this->assertSame($cycle, $o->reject($id, 'qa', "Défaut n°{$cycle} dans l'export", ['backend'])['cycle']);
            $this->advance($o, $id, 'backend');
            $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'qa'));
            $o->startTask($id, 'qa');
            $this->report($agentic, $id, 'qa', "QA relue après correction {$cycle}");
        }
        $o->report($id, 'qa', Task::DONE, 'qa ok', self::WAIVE);

        $log = (new CorrectionLog($agentic->state()))->all($id);
        $this->assertSame([CorrectionLog::VALIDATED, CorrectionLog::VALIDATED], array_column($log, 'status'));
        $this->assertSame(2, $o->tasks($id)->get('backend')->reopened);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'frontend'));
    }

    public function testThirdRejectionEscalatesAndHumanCanAllowOneMoreCycle(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        foreach ([1, 2] as $cycle) {
            $o->reject($id, 'qa', "Défaut n°{$cycle} dans l'export", ['backend']);
            $this->advance($o, $id, 'backend');
            $o->startTask($id, 'qa');
        }
        $third = $o->reject($id, 'qa', 'Encore un défaut dans l\'export', ['backend']);

        $this->assertSame('escalated', $third['status']);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'backend'), 'pas de troisième cycle automatique');
        $this->assertSame(Task::BLOCKED, $this->statusOf($agentic, $id, 'qa'));
        $this->assertSame(MissionState::BLOCKED, $agentic->state()->load($id)->status);
        $report = (string) file_get_contents($agentic->state()->missionPath($id, 'reports/escalation.md'));
        $this->assertStringContainsString('Défaut n°1', $report);
        $this->assertStringContainsString('Défaut n°2', $report);
        $this->assertStringContainsString('Limite de cycles', $report);
        $this->assertSame(2, (new CorrectionLog($agentic->state()))->cyclesUsed($id));

        try {
            $o->reject($id, 'qa', 'Encore un défaut dans l\'export', ['backend'], 'ok');
            $this->fail('raison trop courte acceptée');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $extra = $o->reject($id, 'qa', 'Encore un défaut dans l\'export', ['backend'], 'Client prioritaire : un cycle de plus accepté');
        $this->assertSame('reopened', $extra['status']);
        $this->assertSame(3, $extra['cycle']);
        $this->assertStringContainsString('autorisé par un humain', (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md')));
    }

    public function testStateSurvivesInterruptionAndDeveloperSeesTheRejection(): void
    {
        $root = $this->project();
        [$agentic, $id] = $this->atQa($root);
        $agentic->orchestrator()->reject($id, 'qa', 'Export CSV : en-tête manquant', ['backend']);

        $fresh = new Agentic($root); // nouvelle session : tout vient du disque
        $o = $fresh->orchestrator();
        $this->assertSame(['backend'], array_column(array_map(static fn (Task $t) => $t->toArray(), $o->next($id)), 'id'));
        $kickoff = $o->kickoff($id);
        $this->assertStringContainsString('Correction 1/2 demandée par « qa »', $kickoff);
        $this->assertStringContainsString('en-tête manquant', $kickoff);
        $this->assertStringContainsString('frontend', explode('Tâches à traiter', $kickoff)[0], 'le frontend est listé parmi les tâches à ne pas refaire');
        $summary = $o->summary($id);
        $this->assertSame(1, $summary['corrections']['cycles_used']);
        $this->assertSame(2, $summary['corrections']['limit']);
    }

    public function testInterruptionBetweenLogAndTaskUpdateDoesNotConsumeASecondCycle(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $reason = 'Export CSV : en-tête manquant';
        // Le journal a été écrit, mais le processus s'est arrêté avant l'écriture des tâches.
        (new CorrectionLog($agentic->state()))->append($id, [
            'cycle' => 1, 'rejected_by' => 'qa', 'phase' => 'qa', 'targets' => ['backend'], 'reason' => $reason,
            'status' => CorrectionLog::OPEN, 'fingerprint' => null, 'archived' => [], 'reset' => [],
        ]);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'backend'));

        $result = $agentic->orchestrator()->reject($id, 'qa', $reason, ['backend']);

        $this->assertSame(1, $result['cycle']);
        $this->assertCount(1, (new CorrectionLog($agentic->state()))->all($id));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'backend'));
    }

    public function testPreviousReportsAreKeptAndCannotSatisfyTheNextValidation(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $result = $agentic->orchestrator()->reject($id, 'qa', 'Export CSV : en-tête manquant', ['backend']);

        $this->assertFileDoesNotExist($agentic->state()->missionPath($id, 'reports/qa.md'));
        $archive = $agentic->state()->missionPath($id, 'reports/history/cycle-1/reports__qa.md');
        $this->assertFileExists($archive);
        $this->assertSame('Rapport QA : défauts', file_get_contents($archive));
        $this->assertSame(['reports/history/cycle-1/reports__qa.md'], $result['archived']);
        $qa = $agentic->orchestrator()->tasks($id)->get('qa');
        $this->assertSame(['reports/qa.md'], $agentic->completionGate()->missingDeliverables($id, $qa), 'un nouveau rapport est exigé');

        $entry = (new CorrectionLog($agentic->state()))->all($id)[0];
        $this->assertSame('qa', $entry['rejected_by']);
        $this->assertSame(['backend'], $entry['targets']);
        $this->assertStringContainsString('en-tête manquant', $entry['reason']);
        $this->assertStringContainsString('Rejet n°1', (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md')));
    }

    public function testClosingTheFixRequiresChangedCodeAndFreshEvidence(): void
    {
        $git = static function (string $root, string ...$args): void {
            (new \Symfony\Component\Process\Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        };
        $root = $this->project(['src.php' => '<?php // v1']);
        $git($root, 'init', '-q');
        $git($root, 'add', '-A');
        $git($root, 'commit', '-q', '-m', 'base');
        [$agentic, $id] = $this->atQa($root);
        $o = $agentic->orchestrator();
        $verify = static fn () => $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'backend');

        $verify(); // preuve verte sur l'état rejeté
        $o->reject($id, 'qa', 'Export CSV : en-tête manquant', ['backend']);
        $o->startTask($id, 'backend');
        try {
            $o->report($id, 'backend', Task::DONE, 'corrigé (en théorie)');
            $this->fail('clôture acceptée sans modification du code');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('aucune modification du code depuis le rejet n°1', $e->getMessage());
        }

        file_put_contents($root . '/src.php', '<?php // v2 : en-tête ajouté');
        try {
            $o->report($id, 'backend', Task::DONE, 'corrigé');
            $this->fail('preuve périmée acceptée');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('le code a changé', $e->getMessage());
        }
        $verify();
        $this->assertSame(Task::DONE, $o->report($id, 'backend', Task::DONE, 'corrigé et vérifié')->status);
        $this->assertSame(CorrectionLog::FIXED, (new CorrectionLog($agentic->state()))->all($id)[0]['status']);
    }

    public function testCompletedTasksNotConcernedAreNeverReexecuted(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        $before = $o->tasks($id)->get('frontend');
        $finishedAt = $before->finishedAt;
        $o->reject($id, 'qa', 'Export CSV : en-tête manquant', ['backend']);

        foreach (['analysis', 'architecture', 'planning', 'frontend'] as $kept) {
            $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, $kept));
            $this->assertNotContains($kept, array_map(static fn (Task $t) => $t->id, $o->next($id)));
        }
        $this->assertSame($finishedAt, $o->tasks($id)->get('frontend')->finishedAt);
        $this->assertStringContainsString('analysis', $o->kickoff($id));
    }

    // ───────────────────────── Durcissement : contournement, Security sélective, bugfix, clôture ─────────────────────────

    private function gitRepo(array $files = []): string
    {
        $root = $this->project($files);
        $this->git($root, 'init', '-q');
        $this->git($root, 'add', '-A');
        $this->git($root, 'commit', '-q', '-m', 'base');

        return $root;
    }

    private function git(string $root, string ...$args): void
    {
        (new \Symfony\Component\Process\Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
    }

    /** Mission feature sensible, QA et Security validées, revue en cours (backend seul). */
    private function atReviewWithSecurity(string $root): array
    {
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true, 'flags' => ['has_backend' => true, 'has_frontend' => false, 'security_sensitive' => true]])->id;
        foreach (['analysis', 'architecture', 'planning', 'backend'] as $phase) {
            $this->advance($o, $id, $phase);
        }
        $o->startTask($id, 'qa');
        $this->report($agentic, $id, 'qa', 'QA ok');
        $o->report($id, 'qa', Task::DONE, 'qa ok', self::WAIVE);
        $o->startTask($id, 'security');
        $this->report($agentic, $id, 'security', 'Sécurité : RAS');
        $o->report($id, 'security', Task::DONE, 'sécurité ok', self::WAIVE);
        $o->startTask($id, 'review');
        $this->report($agentic, $id, 'review', 'Revue : N+1');

        return [$agentic, $id];
    }

    /** Le développeur corrige : vérification fraîche, puis clôture. */
    private function closeFix(Agentic $agentic, string $id, string $task = 'backend'): void
    {
        $o = $agentic->orchestrator();
        $o->startTask($id, $task);
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), $task);
        $o->report($id, $task, Task::DONE, 'corrigé et vérifié');
    }

    public function testFailedOnAValidationPhaseCannotBypassReject(): void
    {
        [$agentic, $id] = $this->atQa($this->project());
        $o = $agentic->orchestrator();
        try {
            $o->report($id, 'qa', Task::FAILED, 'Tests rouges, à corriger');
            $this->fail('« failed » accepté sur une phase de validation');
        } catch (\DomainException $e) {
            $this->assertStringContainsString("agentic reject {$id} qa --target", $e->getMessage());
        }
        $qa = $o->tasks($id)->get('qa');
        $this->assertSame(Task::IN_PROGRESS, $qa->status);
        $this->assertSame(0, $qa->attempts, 'aucune tentative consommée en douce');

        // Mécanismes légitimes conservés : bloquer pour une décision humaine, et l'échec d'une tâche de développement.
        $this->assertSame(Task::BLOCKED, $o->report($id, 'qa', Task::BLOCKED, 'Environnement de test indisponible')->status);
        $o->unblock($id, 'qa', 'Environnement rétabli');
    }

    public function testFailedStaysLegitimateOnDeveloperAndUpstreamPhases(): void
    {
        $agentic = new Agentic($this->project());
        $o = $agentic->orchestrator();
        $id = $o->start('feature', 'Exporter les commandes', ['split' => true])->id;
        $o->startTask($id, 'analysis');
        $this->assertSame(Task::FAILED, $o->report($id, 'analysis', Task::FAILED, 'Brief incomplet')->status);
        $this->advance($o, $id, 'analysis');
        $this->advance($o, $id, 'architecture');
        $this->advance($o, $id, 'planning');
        $o->startTask($id, 'backend');
        $this->assertSame(Task::FAILED, $o->report($id, 'backend', Task::FAILED, 'Tests rouges')->status);

        $bug = $o->start('bugfix', 'Export vide')->id;
        $o->startTask($bug, 'reproduce');
        $this->assertSame(Task::FAILED, $o->report($bug, 'reproduce', Task::FAILED, 'Non reproductible')->status, 'reproduce n\'a aucun développeur en amont');
    }

    public function testSecurityValidationIsKeptWhenFixTouchesNothingSensitive(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        $o = $agentic->orchestrator();
        $o->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);

        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'security'), 'conservée tant que la correction n\'est pas connue');
        $entry = (new CorrectionLog($agentic->state()))->all($id)[0];
        $this->assertSame(['security'], $entry['security_retained']);

        file_put_contents($root . '/src/Export/Formatter.php', '<?php // v2 sans N+1');
        $this->closeFix($agentic, $id);

        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'security'));
        $decision = (new CorrectionLog($agentic->state()))->all($id)[0]['security_decision'];
        $this->assertFalse($decision['revalidate']);
        $this->assertSame(['src/Export/Formatter.php'], $decision['files']);
        $this->assertFileExists($agentic->state()->missionPath($id, 'reports/security.md'), 'rapport Security conservé en place');
        $this->assertStringContainsString('validation précédente conservée', (string) file_get_contents($agentic->state()->missionPath($id, 'decisions.md')));

        $this->advance($o, $id, 'qa');
        $this->assertSame(['review'], array_map(static fn (Task $t) => $t->id, $o->next($id)), 'Security n\'est pas relancée');
    }

    public function testSecurityIsRerunWhenFixTouchesSensitiveArea(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1', 'app/Policies/OrderPolicy.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        $o = $agentic->orchestrator();
        $o->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);

        file_put_contents($root . '/src/Export/Formatter.php', '<?php // v2');
        file_put_contents($root . '/app/Policies/OrderPolicy.php', '<?php // v2 : autorisation modifiée');
        $this->closeFix($agentic, $id);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'));
        $decision = (new CorrectionLog($agentic->state()))->all($id)[0]['security_decision'];
        $this->assertTrue($decision['revalidate']);
        $this->assertStringContainsString('OrderPolicy.php', $decision['reason']);
        $this->assertFileDoesNotExist($agentic->state()->missionPath($id, 'reports/security.md'));
        $this->assertFileExists($agentic->state()->missionPath($id, 'reports/history/cycle-1/reports__security.md'));
        $this->advance($o, $id, 'qa');
        $this->assertSame(['security'], array_map(static fn (Task $t) => $t->id, $o->next($id)));
    }

    public function testSecurityIsRerunWhenSensitiveChangeIsCommitted(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1', 'src/Auth/Login.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        $agentic->orchestrator()->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);

        file_put_contents($root . '/src/Auth/Login.php', '<?php // v2');
        $this->git($root, 'add', '-A');
        $this->git($root, 'commit', '-q', '-m', 'fix');
        $this->closeFix($agentic, $id);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'), 'un changement committé est vu comme un changement');
    }

    public function testSecurityIsRerunByPrecautionWhenChangesCannotBeDetermined(): void
    {
        // Hors Git : pas d'instantané, donc rien n'est conservé dès le rejet.
        [$agentic, $id] = $this->atReviewWithSecurity($this->project());
        $result = $agentic->orchestrator()->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'));
        $this->assertContains('security', $result['reset']);

        // Instantané perdu après coup : la décision au moment de la clôture reste prudente.
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        $agentic->orchestrator()->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);
        (new CorrectionLog($agentic->state()))->recordValidation($id, 'security', ['head' => 'abc', 'files' => ['inexploitable' => 'x']]);
        file_put_contents($root . '/src/Export/Formatter.php', '<?php // v2');
        $this->closeFix($agentic, $id);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'));
        $this->assertStringContainsString('par prudence', (new CorrectionLog($agentic->state()))->all($id)[0]['security_decision']['reason']);
    }

    public function testSensitiveChangeBetweenSecurityValidationAndRejectionIsSeen(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1', 'src/Auth/Login.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        // Modification sensible faite après la validation Security, avant le rejet : invisible pour un instantané pris au rejet.
        file_put_contents($root . '/src/Auth/Login.php', '<?php // v2 : session modifiée');
        $agentic->orchestrator()->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'security'), 'conservée provisoirement, décision à la clôture');

        file_put_contents($root . '/src/Export/Formatter.php', '<?php // v2');
        $this->closeFix($agentic, $id);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'));
        $decision = (new CorrectionLog($agentic->state()))->all($id)[0]['security_decision'];
        $this->assertTrue($decision['revalidate']);
        $this->assertStringContainsString('Login.php', $decision['reason']);
    }

    public function testSecurityIsResetAtRejectionWhenItsSnapshotIsMissing(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        (new CorrectionLog($agentic->state()))->recordValidation($id, 'security', null);

        $result = $agentic->orchestrator()->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'security'), 'sans instantané de validation, rien ne prouve que le code n\'a pas bougé');
        $this->assertContains('security', $result['reset']);
        $this->assertSame([], (new CorrectionLog($agentic->state()))->all($id)[0]['security_retained']);
    }

    public function testSecuritySnapshotIsReplacedByEachNewValidation(): void
    {
        $root = $this->gitRepo(['src/Export/Formatter.php' => '<?php // v1', 'src/Auth/Login.php' => '<?php // v1']);
        [$agentic, $id] = $this->atReviewWithSecurity($root);
        $o = $agentic->orchestrator();
        $log = new CorrectionLog($agentic->state());
        $first = $log->validationSnapshot($id, 'security');
        $this->assertNotNull($first);

        // Cycle 1 : correction sensible → Security refaite, nouvel instantané.
        $o->reject($id, 'review', 'Requête N+1 dans le formateur d\'export', ['backend']);
        file_put_contents($root . '/src/Auth/Login.php', '<?php // v2');
        $this->closeFix($agentic, $id);
        $this->advance($o, $id, 'qa');
        $o->startTask($id, 'security');
        $this->report($agentic, $id, 'security', 'Sécurité : Login revu');
        $o->report($id, 'security', Task::DONE, 'sécurité ok', self::WAIVE);
        $this->assertNotSame($first, $log->validationSnapshot($id, 'security'), 'ancien instantané remplacé');

        // Cycle 2 : correction anodine ; seul ce qui a changé depuis la NOUVELLE validation compte (Login.php n'y figure plus).
        $o->startTask($id, 'review');
        $this->report($agentic, $id, 'review', 'Revue : nommage');
        $o->reject($id, 'review', 'Nommage ambigu dans le formateur d\'export', ['backend']);
        file_put_contents($root . '/src/Export/Formatter.php', '<?php // v3');
        $this->closeFix($agentic, $id);

        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'security'));
        $decision = $log->all($id)[1]['security_decision'];
        $this->assertFalse($decision['revalidate']);
        $this->assertSame(['src/Export/Formatter.php'], $decision['files']);
    }

    public function testSecurityImpactClassification(): void
    {
        $impact = new \AgenticDev\Core\Correction\SecurityImpact();
        foreach (['src/Export/CsvFormatter.php', 'tests/Unit/CsvTest.php', 'README.md', 'resources/views/orders/index.blade.php'] as $path) {
            $this->assertNull($impact->reason($path), $path);
        }
        foreach (['routes/web.php', 'composer.json', 'src/Auth/Login.php', 'app/Http/Middleware/Throttle.php', 'database/migrations/2026_create_orders.php', '.env.example', 'config/services.php', '../etc/passwd', '.github/workflows/ci.yml'] as $path) {
            $this->assertNotNull($impact->reason($path), $path);
        }
        $laravel = new \AgenticDev\Core\Correction\SecurityImpact((new Agentic($this->project([], 'laravel')))->approvals());
        $this->assertNotNull($laravel->reason('app/Policies/OrderPolicy.php'), 'règle de chemins de l\'adaptateur');
    }

    public function testGitChangedSinceListsExactlyTheNewChanges(): void
    {
        $root = $this->gitRepo(['a.php' => '<?php // a', 'b.php' => '<?php // b']);
        $git = new \AgenticDev\Support\GitState($root);
        file_put_contents($root . '/a.php', '<?php // a modifié avant le rejet');
        $snapshot = $git->snapshot();
        $this->assertNotNull($snapshot);
        $this->assertSame([], $git->changedSince($snapshot));

        file_put_contents($root . '/b.php', '<?php // b modifié');
        file_put_contents($root . '/c.php', '<?php // c nouveau');
        $this->assertSame(['b.php', 'c.php'], $git->changedSince($snapshot), 'a.php, modifié avant l\'instantané, ne compte pas');
        $this->assertNull($git->changedSince(['files' => 'x']), 'instantané inexploitable : indéterminable');
        $this->assertNull((new \AgenticDev\Support\GitState($this->project()))->snapshot());
    }

    public function testSnapshotDetectsChangesInFilesTooLargeToHash(): void
    {
        $root = $this->gitRepo(['a.php' => '<?php']);
        $big = $root . '/dump.sql';
        file_put_contents($big, str_repeat('a', 5_000_001));
        $git = new \AgenticDev\Support\GitState($root);
        $snapshot = $git->snapshot();
        $this->assertSame([], $git->changedSince((array) $snapshot));

        file_put_contents($big, str_repeat('b', 5_000_001)); // même taille, contenu différent
        touch($big, time() + 60);
        $this->assertSame(['dump.sql'], $git->changedSince((array) $snapshot), 'un gros fichier modifié ne doit pas passer pour inchangé');
    }

    /** @return array{0: Agentic, 1: string} bugfix dont la correction est faite, régression en cours */
    private function bugfixAtRegression(string $root): array
    {
        $agentic = new Agentic($root);
        $o = $agentic->orchestrator();
        $id = $o->start('bugfix', 'Export vide pour les commandes annulées')->id;
        $o->report($id, 'security', Task::SKIPPED, 'sans objet', 'Scénario de test sans enjeu de sécurité'); // dérogation explicite (hors Git, fichiers indéterminables)
        $this->advance($o, $id, 'reproduce');
        file_put_contents($agentic->state()->missionPath($id, 'reports/diagnosis.md'), 'Cause : filtre sur le statut');
        $this->advance($o, $id, 'diagnose');
        $this->advance($o, $id, 'fix');
        $o->startTask($id, 'regression');

        return [$agentic, $id];
    }

    public function testBugfixRegressionFailureReopensFixAndNotDiagnose(): void
    {
        [$agentic, $id] = $this->bugfixAtRegression($this->project());
        $o = $agentic->orchestrator();
        try {
            $o->reject($id, 'regression', 'Cible invalide : reproduce n\'est pas un développeur', ['reproduce']);
            $this->fail('cible non développeur acceptée');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $result = $o->reject($id, 'regression', 'Le test de non-régression échoue pour les commandes remboursées');

        $this->assertSame('reopened', $result['status']);
        $this->assertSame(['fix'], $result['targets'], 'le développeur le plus proche, sans deviner entre diagnose et fix');
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'diagnose'));
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'reproduce'));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'fix'));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'regression'));
        $this->assertFileExists($agentic->state()->missionPath($id, 'reports/diagnosis.md'), 'le diagnostic, non concerné, est conservé');
        $this->assertSame(['fix'], array_map(static fn (Task $t) => $t->id, $o->next($id)));
        try {
            $o->report($id, 'regression', Task::FAILED, 'rouge');
            $this->fail('failed accepté sur regression');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testBugfixRejectionCanTargetDiagnoseExplicitlyAndResetsFix(): void
    {
        [$agentic, $id] = $this->bugfixAtRegression($this->project());
        $result = $agentic->orchestrator()->reject($id, 'regression', 'Le diagnostic est faux : la vraie cause est le fuseau horaire', ['diagnose']);

        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'diagnose'));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'fix'), 'le correctif repose sur le diagnostic : à refaire');
        $this->assertContains('fix', $result['reset']);
        $this->assertFileExists($agentic->state()->missionPath($id, 'reports/history/cycle-1/reports__diagnosis.md'));
    }

    public function testBugfixEvidenceIsInvalidatedByTheRejection(): void
    {
        $root = $this->gitRepo(['src.php' => '<?php // v1']);
        [$agentic, $id] = $this->bugfixAtRegression($root);
        $o = $agentic->orchestrator();
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'fix');
        $o->reject($id, 'regression', 'Le test de non-régression échoue pour les commandes remboursées');
        $o->startTask($id, 'fix');
        try {
            $o->report($id, 'fix', Task::DONE, 'corrigé');
            $this->fail('la preuve antérieure au rejet a servi');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('aucune modification du code depuis le rejet', $e->getMessage());
        }
        file_put_contents($root . '/src.php', '<?php // v2');
        try {
            $o->report($id, 'fix', Task::DONE, 'corrigé');
            $this->fail('preuve périmée acceptée');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('le code a changé', $e->getMessage());
        }
        $this->closeFixOpen($agentic, $id, 'fix');
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'fix'));
    }

    private function closeFixOpen(Agentic $agentic, string $id, string $task): void
    {
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), $task);
        $agentic->orchestrator()->report($id, $task, Task::DONE, 'corrigé et vérifié');
    }

    public function testBugfixCycleCapThenHumanEscalation(): void
    {
        [$agentic, $id] = $this->bugfixAtRegression($this->project());
        $o = $agentic->orchestrator();
        foreach ([1, 2] as $cycle) {
            $this->assertSame($cycle, $o->reject($id, 'regression', "Régression n°{$cycle} sur les commandes remboursées")['cycle']);
            $this->advance($o, $id, 'fix');
            $o->startTask($id, 'regression');
        }
        $third = $o->reject($id, 'regression', 'Régression n°3 sur les commandes remboursées');

        $this->assertSame('escalated', $third['status']);
        $this->assertSame(Task::DONE, $this->statusOf($agentic, $id, 'fix'));
        $this->assertSame(Task::BLOCKED, $this->statusOf($agentic, $id, 'regression'));
        $this->assertSame(MissionState::BLOCKED, $agentic->state()->load($id)->status);
        $this->assertStringContainsString('Régression n°2', (string) file_get_contents($agentic->state()->missionPath($id, 'reports/escalation.md')));
        $this->assertStringContainsString('Décision humaine requise', $agentic->state()->load($id)->nextAction);
    }

    public function testBugfixResumeAfterInterruption(): void
    {
        $root = $this->project();
        [$agentic, $id] = $this->bugfixAtRegression($root);
        $agentic->orchestrator()->reject($id, 'regression', 'Le test de non-régression échoue pour les commandes remboursées');

        $fresh = new Agentic($root);
        $this->assertStringContainsString('Correction 1/2 demandée par « regression »', $fresh->orchestrator()->kickoff($id));
        $this->assertSame(1, (new CorrectionLog($fresh->state()))->cyclesUsed($id));

        // Interruption entre le journal et les tâches : la reprise ne consomme pas de second cycle.
        [$agentic2, $id2] = $this->bugfixAtRegression($this->project());
        $reason = 'Le test de non-régression échoue pour les commandes remboursées';
        (new CorrectionLog($agentic2->state()))->append($id2, [
            'cycle' => 1, 'rejected_by' => 'regression', 'phase' => 'regression', 'targets' => ['fix'], 'reason' => $reason,
            'status' => CorrectionLog::OPEN, 'fingerprint' => null, 'snapshot' => null, 'security_retained' => [], 'archived' => [], 'reset' => [],
        ]);
        $this->assertSame(1, $agentic2->orchestrator()->reject($id2, 'regression', $reason)['cycle']);
        $this->assertCount(1, (new CorrectionLog($agentic2->state()))->all($id2));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic2, $id2, 'fix'));
    }

    /** Feature backend seule, jusqu'à `final` en cours. */
    private function featureAtFinal(string $root): array
    {
        [$agentic, $id] = $this->atQa($root, true, false);
        $o = $agentic->orchestrator();
        $o->report($id, 'qa', Task::DONE, 'qa ok', self::WAIVE);
        $o->startTask($id, 'review');
        $this->report($agentic, $id, 'review', 'Revue ok');
        $o->report($id, 'review', Task::DONE, 'revue ok', self::WAIVE);
        $o->startTask($id, 'final');
        $this->report($agentic, $id, 'final', 'Rapport final');

        return [$agentic, $id];
    }

    public function testRejectAfterFinalValidationReopensTheCompletedMission(): void
    {
        [$agentic, $id] = $this->featureAtFinal($this->project());
        $o = $agentic->orchestrator();
        $o->report($id, 'final', Task::DONE, 'terminé', self::WAIVE);
        $this->assertSame(MissionState::COMPLETED, $agentic->state()->load($id)->status);

        $o->reject($id, 'review', 'Défaut découvert après la validation finale : export tronqué', ['backend']);

        $this->assertSame(MissionState::ACTIVE, $agentic->state()->load($id)->status, 'plus « completed » : une correction est ouverte');
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'final'));
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'review'));
        $this->assertStringContainsString('backend', $agentic->state()->load($id)->nextAction);
        $this->assertFileExists($agentic->state()->missionPath($id, 'reports/history/cycle-1/reports__final.md'), 'rapport final conservé');

        // La mission ne redevient terminée qu'après correction, nouvelle revue et nouveau final.
        $this->advance($o, $id, 'backend');
        $this->assertNotSame(MissionState::COMPLETED, $agentic->state()->load($id)->status);
        $o->startTask($id, 'qa');
        $this->report($agentic, $id, 'qa', 'QA relue');
        $o->report($id, 'qa', Task::DONE, 'ok', self::WAIVE);
        foreach (['review', 'final'] as $phase) {
            $o->startTask($id, $phase);
            $this->report($agentic, $id, $phase, "{$phase} relu");
            $o->report($id, $phase, Task::DONE, 'ok', self::WAIVE);
        }
        $this->assertSame(MissionState::COMPLETED, $agentic->state()->load($id)->status);
        $this->assertSame(CorrectionLog::VALIDATED, (new CorrectionLog($agentic->state()))->all($id)[0]['status']);
    }

    public function testMissionNeverCompletesWhileACorrectionIsStillOpen(): void
    {
        [$agentic, $id] = $this->featureAtFinal($this->project());
        $o = $agentic->orchestrator();
        // Rejet interrompu : journal écrit, tâches non mises à jour, toutes les tâches paraissent terminées.
        (new CorrectionLog($agentic->state()))->append($id, [
            'cycle' => 1, 'rejected_by' => 'review', 'phase' => 'review', 'targets' => ['backend'], 'reason' => 'Export tronqué au-delà de 1000 lignes',
            'status' => CorrectionLog::OPEN, 'fingerprint' => null, 'snapshot' => null, 'security_retained' => [], 'archived' => [], 'reset' => [],
        ]);
        $o->report($id, 'final', Task::DONE, 'terminé', self::WAIVE);

        $state = $agentic->state()->load($id);
        $this->assertSame(MissionState::ACTIVE, $state->status);
        $this->assertStringContainsString('Correction n°1 ouverte', $state->nextAction);

        // Relancer le même rejet termine la correction et la mission repart proprement.
        $o->reject($id, 'review', 'Export tronqué au-delà de 1000 lignes', ['backend']);
        $this->assertSame(Task::PENDING, $this->statusOf($agentic, $id, 'backend'));
        $this->assertSame(MissionState::ACTIVE, $agentic->state()->load($id)->status);
    }
}
