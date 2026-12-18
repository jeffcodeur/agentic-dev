<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/** P0-4, étape 3 : Security conditionnelle dans le workflow bugfix, boucles P0-3 et commande `agentic risk`. */
final class BugfixRiskTest extends TestCase
{
    private const WAIVE = 'Pas d\'outils de test dans ce scénario';
    private const RICH = 'Lister les commandes annulées dans le tableau, avec leur statut, leur date et le motif d\'annulation, puis vérifier que l\'export CSV les contient bien toutes.';

    private function gitRepo(): string
    {
        $root = $this->project(['.claude/.keep' => '']);
        foreach ([['init', '-q'], ['add', '-A'], ['commit', '-q', '-m', 'base']] as $args) {
            (new Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        }

        return $root;
    }

    private function statusOf(Agentic $agentic, string $id, string $task): string
    {
        return $agentic->orchestrator()->tasks($id)->get($task)->status;
    }

    private function write(Agentic $agentic, string $id, string $file, string $content): void
    {
        $path = $agentic->state()->missionPath($id, $file);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);
    }

    /** reproduce et diagnose terminés ; fix prêt. */
    private function toFix(Agentic $agentic, string $description = 'Export vide pour les commandes annulées', array $flags = []): string
    {
        $o = $agentic->orchestrator();
        $id = $o->start('bugfix', $description, ['flags' => $flags])->id;
        $o->startTask($id, 'reproduce');
        $o->report($id, 'reproduce', Task::DONE, 'ok', self::WAIVE);
        $this->write($agentic, $id, 'reports/diagnosis.md', "# Diagnostic\n" . self::RICH);
        $o->startTask($id, 'diagnose');
        $o->report($id, 'diagnose', Task::DONE, 'ok');

        return $id;
    }

    private function closeFix(Agentic $agentic, string $id): void
    {
        $o = $agentic->orchestrator();
        $o->startTask($id, 'fix');
        $agentic->evidence()->recordChecks($id, [['id' => 'tests', 'status' => 'pass']], $agentic->git()->fingerprint(), 'fix');
        $o->report($id, 'fix', Task::DONE, 'corrigé et vérifié');
    }

    public function testBugfixHasAConditionalSecurityPhaseBeforeReview(): void
    {
        $agentic = new Agentic($this->project());
        $workflow = $agentic->workflows()->get('bugfix');
        $this->assertContains('security', $workflow->order());
        $this->assertSame('security_sensitive', $workflow->phase('security')->when);
        $this->assertSame('security-engineer', $workflow->phase('security')->agent);
        $this->assertSame(['fix'], $workflow->phase('security')->dependsOn);
        $this->assertContains('security', $workflow->phase('review')->dependsOn);
        $this->assertContains('regression', $workflow->phase('review')->dependsOn);

        $o = $agentic->orchestrator();
        $plain = $o->start('bugfix', 'Export vide pour les commandes annulées')->id;
        $this->assertSame('skipped', $this->statusOf($agentic, $plain, 'security'));
        $sensitive = $o->start('bugfix', 'Le login échoue après changement du mot de passe')->id;
        $this->assertSame('pending', $this->statusOf($agentic, $sensitive, 'security'));
    }

    public function testReadOnlyDiagnosisDoesNotCountAsCode(): void
    {
        $agentic = new Agentic($this->project()); // hors Git
        $id = $this->toFix($agentic);
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'), 'aucun code produit : rien à juger, pas de doute hors Git');
        $this->assertSame('none_detected', $agentic->orchestrator()->risk($id)['verdict']['level']);
    }

    public function testFixTouchingASensitivePathReopensSecurityBeforeReview(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->toFix($agentic);
        mkdir($root . '/src/Auth', 0775, true);
        file_put_contents($root . '/src/Auth/Login.php', '<?php // fix');
        $this->closeFix($agentic, $id);

        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
        $ready = array_map(static fn (Task $t): string => $t->id, $agentic->orchestrator()->next($id));
        $this->assertContains('security', $ready);
        $this->assertNotContains('review', $ready);
        $this->assertStringContainsString('src/Auth/Login.php', implode(' ', $agentic->orchestrator()->risk($id)['verdict']['reasons']));
    }

    public function testNonSensitiveFixKeepsSecuritySkipped(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->toFix($agentic);
        file_put_contents($root . '/ExportFilter.php', '<?php // fix');
        $this->closeFix($agentic, $id);

        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));
        $this->assertSame('none_detected', $agentic->orchestrator()->risk($id)['verdict']['level']);
    }

    /** @return array{0: Agentic, 1: string} bugfix sensible : fix et Security terminés, régression en cours */
    private function atRegressionWithSecurity(string $root): array
    {
        $agentic = new Agentic($root);
        $id = $this->toFix($agentic, flags: ['security_sensitive' => true]);
        file_put_contents($root . '/ExportFilter.php', '<?php // fix v1');
        $this->closeFix($agentic, $id);
        $o = $agentic->orchestrator();
        $this->write($agentic, $id, 'reports/security.md', "# Sécurité\n" . self::RICH);
        $o->startTask($id, 'security');
        $o->report($id, 'security', Task::DONE, 'rien à signaler');
        $o->startTask($id, 'regression');

        return [$agentic, $id];
    }

    public function testRegressionRejectionKeepsSecurityWhenTheNewFixIsNotSensitive(): void
    {
        $root = $this->gitRepo();
        [$agentic, $id] = $this->atRegressionWithSecurity($root);
        $o = $agentic->orchestrator();
        $this->assertSame(['fix'], $o->reject($id, 'regression', 'Le test de régression échoue pour les commandes remboursées')['targets']);

        file_put_contents($root . '/ExportFilter.php', '<?php // fix v2');
        $this->closeFix($agentic, $id);
        $this->assertSame('done', $this->statusOf($agentic, $id, 'security'), 'validation conservée : rien de sensible n\'a changé');
    }

    public function testRegressionRejectionReopensSecurityWhenTheNewFixIsSensitive(): void
    {
        $root = $this->gitRepo();
        [$agentic, $id] = $this->atRegressionWithSecurity($root);
        $o = $agentic->orchestrator();
        $o->reject($id, 'regression', 'Le test de régression échoue pour les commandes remboursées');

        mkdir($root . '/src/Payment', 0775, true);
        file_put_contents($root . '/src/Payment/RefundGateway.php', '<?php // fix v2');
        $this->closeFix($agentic, $id);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'), 'zone sensible touchée : Security à refaire');
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'review'));
    }

    public function testRejectReopensIgnoredSecurityOfABugfix(): void
    {
        $root = $this->gitRepo();
        $agentic = new Agentic($root);
        $id = $this->toFix($agentic);
        file_put_contents($root . '/ExportFilter.php', '<?php // fix v1');
        $this->closeFix($agentic, $id);
        $o = $agentic->orchestrator();
        $o->startTask($id, 'regression');
        $this->assertSame('skipped', $this->statusOf($agentic, $id, 'security'));
        $o->reject($id, 'regression', 'Le test de régression échoue pour les commandes remboursées');

        mkdir($root . '/app/Policies', 0775, true);
        file_put_contents($root . '/app/Policies/OrderPolicy.php', '<?php');
        $this->closeFix($agentic, $id);
        $this->assertSame('pending', $this->statusOf($agentic, $id, 'security'));
    }

    /** @return array{0: int, 1: string} */
    private function cli(string $root, array $args): array
    {
        $app = ApplicationFactory::standalone($root);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $input = new ArgvInput(array_merge(['agentic'], $args, ['--project=' . $root]));
        $input->setInteractive(false);

        return [$app->run($input, $output), $output->fetch()];
    }

    public function testRiskCommandReportsVerdictFilesWaiversAndHistoryWithoutReassessing(): void
    {
        $root = $this->project(['.claude/.keep' => '']);
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);
        foreach ([['init', '-q'], ['add', '-A'], ['commit', '-q', '-m', 'base']] as $args) {
            (new Process(['git', '-C', $root, '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$args]))->mustRun();
        }
        $agentic = new Agentic($root);
        $id = $this->toFix($agentic, 'Export vide pour les commandes annulées');
        $agentic->orchestrator()->report($id, 'security', Task::SKIPPED, 'sans objet', 'Revue de sécurité faite hors outil par le RSSI');
        mkdir($root . '/src/Auth', 0775, true);
        file_put_contents($root . '/src/Auth/Login.php', '<?php');
        $this->closeFix($agentic, $id);
        $before = (string) file_get_contents($agentic->state()->missionPath($id, 'risk.json'));

        [$code, $out] = $this->cli($root, ['risk', $id]);
        $this->assertSame(0, $code, $out);
        foreach (['Dernier verdict : required', 'src/Auth/Login.php', 'Dérogations', 'invalidée', 'Réévaluations', 'Phase Security « security » : pending', 'Dérogation Security'] as $expected) {
            $this->assertStringContainsString($expected, $out);
        }
        $this->assertSame($before, (string) file_get_contents($agentic->state()->missionPath($id, 'risk.json')), 'la consultation n\'écrit rien');

        [$jsonCode, $json] = $this->cli($root, ['risk', $id, '--json']);
        $data = json_decode($json, true);
        $this->assertSame(0, $jsonCode);
        $this->assertSame('required', $data['verdict']['level']);
        $this->assertFalse($data['waivers']['security']['active']);
        $this->assertContains('src/Auth/Login.php', $data['verdict']['files']);
        $this->assertNotSame([], $data['decisions']);
        $this->assertGreaterThanOrEqual(2, count($data['history']));
    }

    public function testRiskCommandOnUnknownMissionAndOnMissionWithoutHistory(): void
    {
        $root = $this->project(['.claude/.keep' => '']);
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);
        [$code, $out] = $this->cli($root, ['risk', 'mission-inconnue']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Mission introuvable', $out);

        $agentic = new Agentic($root);
        $id = $agentic->orchestrator()->start('bugfix', 'Export vide pour les commandes annulées')->id;
        unlink($agentic->state()->missionPath($id, 'risk.json')); // mission antérieure à la réévaluation dynamique
        [$code, $out] = $this->cli($root, ['risk', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Aucune évaluation enregistrée', $out);
        $this->assertStringContainsString('Phase Security « security » : skipped', $out);
    }

    public function testRiskCommandIsRegisteredWithBothNamesAndDocumented(): void
    {
        $app = ApplicationFactory::standalone($this->project());
        $this->assertTrue($app->has('risk'));
        $this->assertTrue($app->has('agentic:risk'));
        $this->assertStringContainsString('`risk <mission>`', (string) file_get_contents(__DIR__ . '/../../docs/usage/COMMANDS.md'));
    }

    public function testExistingBugfixMissionsKeepTheirTasks(): void
    {
        $agentic = new Agentic($this->project());
        $id = $agentic->orchestrator()->start('bugfix', 'Export vide pour les commandes annulées')->id;
        // Mission créée avant l'étape 3 : sans phase security, et son risque se consulte quand même.
        $file = $agentic->state()->missionPath($id, 'tasks.json');
        $data = json_decode((string) file_get_contents($file), true);
        $data['tasks'] = array_values(array_filter($data['tasks'], static fn (array $t): bool => $t['id'] !== 'security'));
        file_put_contents($file, json_encode($data));
        $risk = $agentic->orchestrator()->risk($id);
        $this->assertSame([], $risk['security_tasks']);
    }
}
