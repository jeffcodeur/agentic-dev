<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Core\Project\ModuleExpander;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** P0-5, étape 3 : expansion des modules validés en missions feature, ordre des dépendances, idempotence. */
final class ModuleExpansionTest extends TestCase
{
    private const REQS = ['REQ-001', 'REQ-002', 'REQ-003', 'REQ-004'];

    private function cli(string $root, array $args): array
    {
        $app = ApplicationFactory::standalone($root);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $input = new ArgvInput(array_merge(['agentic'], $args, ['--project=' . $root]));
        $input->setInteractive(false);

        return [$app->run($input, $output), (string) preg_replace('/\s+/', ' ', $output->fetch())]; // les blocs d'erreur sont renvoyés à la ligne
    }

    /** @return array<string, mixed> */
    private function module(string $id, array $over = []): array
    {
        return $over + [
            'id' => $id,
            'title' => 'Module ' . $id,
            'goal' => 'Fournir la fonctionnalité du module ' . $id . ' aux utilisateurs.',
            'depends_on' => [],
            'files_scope' => ["src/{$id}/**"],
            'acceptance_criteria' => ['Le module répond correctement aux cas nominaux décrits.'],
            'requirements' => ['REQ-001'],
            'security_sensitive' => false,
        ];
    }

    /** catalog et accounts sont indépendants ; orders dépend de catalog ; reports de orders et accounts. */
    private function plan(): array
    {
        return ['schema' => 1, 'modules' => [
            $this->module('catalog', ['requirements' => ['REQ-001']]),
            $this->module('accounts', ['requirements' => ['REQ-002']]),
            $this->module('orders', ['requirements' => ['REQ-003'], 'depends_on' => ['catalog']]),
            $this->module('reports', ['requirements' => ['REQ-004'], 'depends_on' => ['orders', 'accounts']]),
        ]];
    }

    /** @return array{0: Agentic, 1: string, 2: string} projet, mission mère, racine — phase `modules` en cours, fichiers prêts */
    private function projectAtModules(?array $plan = null): array
    {
        $root = $this->project(['.claude/.keep' => '']);
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);
        $text = "# Boutique\n\n" . str_repeat('Les clients commandent des produits artisanaux et suivent leur livraison. ', 6);
        $this->assertSame(0, $this->cli($root, ['project', '--text=' . $text])[0]);
        $agentic = new Agentic($root);
        $id = $agentic->state()->all()[0]->id;
        $o = $agentic->orchestrator();
        foreach (['analysis' => ['PRD.md', 'BUSINESS_RULES.md', 'OPEN_QUESTIONS.md'], 'architecture' => ['ARCHITECTURE.md']] as $phase => $files) {
            $o->startTask($id, $phase);
            foreach ($files as $f) {
                file_put_contents($agentic->state()->missionPath($id, $f), "# {$f}\n" . implode(' ', self::REQS) . " exigences de la boutique en ligne.\n");
            }
            $o->report($id, $phase, Task::DONE, 'rédigé');
        }
        $o->startTask($id, 'modules');
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.md'), "# Modules\n\ncatalog, accounts, orders, reports\n");
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), json_encode($plan ?? $this->plan()));

        return [$agentic, $id, $root];
    }

    /** Projet dont la phase `modules` est close et prêt à être étendu. */
    private function readyProject(?array $plan = null): array
    {
        [$agentic, $id, $root] = $this->projectAtModules($plan);
        $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'découpage valide');

        return [$agentic, $id, $root];
    }

    private function complete(Agentic $agentic, string $mission): void
    {
        $state = $agentic->state();
        $m = $state->load($mission);
        $m->status = MissionState::COMPLETED;
        $state->save($m, $agentic->orchestrator()->tasks($mission));
    }

    /** @return array<string, string> module → mission */
    private function ledger(Agentic $agentic, string $parent): array
    {
        $data = json_decode((string) file_get_contents($agentic->state()->missionPath($parent, 'expansion.json')), true);

        return array_map(static fn (array $e): string => $e['mission'], $data['modules']);
    }

    private function featureMissions(string $root): array
    {
        return array_values(array_filter((new Agentic($root))->state()->all(), static fn (MissionState $m): bool => $m->workflow === 'feature'));
    }

    public function testFirstRunCreatesOnlyModulesWithoutPendingDependencies(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(0, $code, $out);

        $ledger = $this->ledger($agentic, $id);
        $this->assertSame(['catalog', 'accounts'], array_keys($ledger));
        $this->assertCount(2, $this->featureMissions($root));
        $this->assertStringContainsString('en attente orders (attend : catalog)', $out);
        $this->assertStringContainsString('en attente reports (attend : orders, accounts)', $out);
        $this->assertStringContainsString('ne lance aucun modèle', $out);

        $child = $agentic->state()->load($ledger['catalog']);
        $this->assertSame('feature', $child->workflow);
        $this->assertStringContainsString(ModuleExpander::marker($id, 'catalog'), $child->description);
        $tasks = $agentic->orchestrator()->tasks($ledger['catalog']);
        $this->assertSame(Task::SKIPPED, $tasks->get('analysis')->status, 'analyse faite au niveau du projet');
        $this->assertSame(Task::SKIPPED, $tasks->get('architecture')->status);
        $this->assertStringContainsString($id, $tasks->get('architecture')->result);
        $this->assertSame('planning', array_map(static fn (Task $t): string => $t->id, $tasks->ready())[0]);
    }

    public function testChildMissionCarriesTheModuleContextAndPointsToParentDocuments(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $child = $this->ledger($agentic, $id)['catalog'];
        $state = $agentic->state();

        $module = json_decode((string) file_get_contents($state->missionPath($child, 'module.json')), true);
        $this->assertSame($id, $module['parent']);
        $this->assertSame('catalog', $module['module']['id']);
        $brief = (string) file_get_contents($state->missionPath($child, 'brief.md'));
        $this->assertStringContainsString('Contexte projet (module « catalog »)', $brief);
        $this->assertStringContainsString(".agentic/missions/{$id}/ARCHITECTURE.md", $brief);
        $this->assertStringContainsString('ne relisez pas le cahier des charges', $brief);
        $this->assertStringContainsString('REQ-001', $brief);
        $this->assertStringContainsString('Le module répond correctement', $brief);
        $this->assertStringContainsString('src/catalog/**', $brief);
        $this->assertStringNotContainsString('SPEC.md', $brief, 'le cahier des charges n\'est pas dans le contexte du module');
        $this->assertStringContainsString("module « catalog » du projet {$id}", (string) file_get_contents($state->missionPath($child, 'decisions.md')));
        $this->assertStringContainsString('Module « catalog » : mission', (string) file_get_contents($state->missionPath($id, 'decisions.md')));
    }

    public function testRerunIsIdempotent(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $before = $this->ledger($agentic, $id);
        $briefBefore = (string) file_get_contents($agentic->state()->missionPath($before['catalog'], 'brief.md'));

        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->ledger($agentic, $id));
        $this->assertCount(2, $this->featureMissions($root), 'aucun doublon');
        $this->assertSame($briefBefore, (string) file_get_contents($agentic->state()->missionPath($before['catalog'], 'brief.md')), 'le contexte n\'est pas ajouté deux fois');
        $this->assertStringContainsString('Aucune nouvelle mission', $out);
        $this->assertStringContainsString('existante catalog', $out);
    }

    public function testDependenciesAreStrictlyOrderedInWaves(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $ledger = $this->ledger($agentic, $id);

        // Une mission en cours (ou bloquée) ne débloque rien.
        $this->cli($root, ['project:expand', $id]);
        $this->assertArrayNotHasKey('orders', $this->ledger($agentic, $id));

        $this->complete($agentic, $ledger['catalog']);
        $this->cli($root, ['project:expand', $id]);
        $after = $this->ledger($agentic, $id);
        $this->assertArrayHasKey('orders', $after);
        $this->assertArrayNotHasKey('reports', $after, 'reports attend aussi accounts');

        $this->complete($agentic, $after['orders']);
        $this->cli($root, ['project:expand', $id]);
        $this->assertArrayNotHasKey('reports', $this->ledger($agentic, $id), 'accounts n\'est pas terminé');

        $this->complete($agentic, $ledger['accounts']);
        $this->cli($root, ['project:expand', $id]);
        $final = $this->ledger($agentic, $id);
        $this->assertSame(['catalog', 'accounts', 'orders', 'reports'], array_keys($final));
        $this->assertCount(4, $this->featureMissions($root));

        $this->cli($root, ['project:expand', $id]);
        $this->assertCount(4, $this->featureMissions($root), 'idempotent après la dernière vague');
        $brief = (string) file_get_contents($agentic->state()->missionPath($final['reports'], 'brief.md'));
        $this->assertStringContainsString("orders (mission `{$final['orders']}`, terminée)", $brief);
    }

    public function testValidatorRunsAgainEvenWhenModulesPhaseWasClosedWithAWaiver(): void
    {
        [$agentic, $id, $root] = $this->projectAtModules(['schema' => 1, 'modules' => [$this->module('catalog', ['depends_on' => ['ghost']])]]);
        $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'clôturé malgré tout', 'Découpage à corriger plus tard, clôture forcée');
        $this->assertSame(Task::DONE, $agentic->orchestrator()->tasks($id)->get('modules')->status);

        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('aucune mission créée', $out);
        $this->assertStringContainsString('dépendance inconnue « ghost »', $out);
        $this->assertSame([], $this->featureMissions($root));
        $this->assertFileDoesNotExist($agentic->state()->missionPath($id, 'expansion.json'));
    }

    public function testValidatorRunsAgainWhenModulesJsonIsEditedAfterClosure(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->assertSame(0, $this->cli($root, ['project:expand', $id])[0]);
        $created = $this->ledger($agentic, $id);
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), '{ cassé');

        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('JSON valide', $out);
        $this->assertSame($created, $this->ledger($agentic, $id), 'rien ne change');
    }

    public function testRefusesBeforeModulesPhaseIsDoneAndOnOtherMissions(): void
    {
        [$agentic, $id, $root] = $this->projectAtModules();
        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('« modules »', $out);
        $this->assertSame([], $this->featureMissions($root));

        $feature = $agentic->orchestrator()->start('feature', 'Ajouter un export CSV des commandes annulées pour la comptabilité')->id;
        [$code, $out] = $this->cli($root, ['project:expand', $feature]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pas une mission de projet', $out);

        $this->assertSame(1, $this->cli($root, ['project:expand', 'mission-inconnue-1234'])[0]);
        $this->assertSame(1, $this->cli($root, ['project:expand', '../etc'])[0]);
    }

    public function testRecoversFromALostLedgerWithoutDuplicates(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $before = $this->ledger($agentic, $id);
        unlink($agentic->state()->missionPath($id, 'expansion.json'));

        $this->assertSame(0, $this->cli($root, ['project:expand', $id])[0]);
        $this->assertSame($before, $this->ledger($agentic, $id), 'les missions sont ré-adoptées par leur repère');
        $this->assertCount(2, $this->featureMissions($root));
    }

    public function testResumesAnInterruptedCreationByCompletingTheMissingContext(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        // Simule une interruption : mission créée, mais ni registre ni contexte.
        $orphan = $agentic->orchestrator()->start('feature', sprintf('Module « Module catalog » %s — objectif', ModuleExpander::marker($id, 'catalog')), ['light' => true, 'justification' => 'Analyse faite au niveau du projet.'])->id;

        $this->assertSame(0, $this->cli($root, ['project:expand', $id])[0]);
        $ledger = $this->ledger($agentic, $id);
        $this->assertSame($orphan, $ledger['catalog']);
        $this->assertCount(2, $this->featureMissions($root), 'catalog (adoptée) et accounts');
        $this->assertStringContainsString('Contexte projet (module « catalog »)', (string) file_get_contents($agentic->state()->missionPath($orphan, 'brief.md')));
    }

    public function testConcurrentExpansionIsRefused(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $lock = fopen($agentic->state()->missionPath($id, 'expansion.lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        flock($lock, LOCK_UN);
        fclose($lock);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('déjà en cours', $out);
        $this->assertSame([], $this->featureMissions($root));
        $this->assertSame(0, $this->cli($root, ['project:expand', $id])[0], 'après libération, l\'expansion fonctionne');
    }

    public function testModuleEditedAfterCreationWarnsAndKeepsTheExistingMission(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $created = $this->ledger($agentic, $id);
        $plan = $this->plan();
        $plan['modules'][0]['goal'] = 'Un objectif complètement différent pour le catalogue produits.';
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), json_encode($plan));

        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Module « catalog » modifié depuis la création', $out);
        $this->assertSame($created, $this->ledger($agentic, $id));
        $this->assertCount(2, $this->featureMissions($root));
    }

    public function testModuleRemovedAfterCreationIsReportedNotDeleted(): void
    {
        [$agentic, $id, $root] = $this->readyProject();
        $this->cli($root, ['project:expand', $id]);
        $plan = $this->plan();
        $plan['modules'] = array_slice($plan['modules'], 0, 1);
        $plan['modules'][0]['requirements'] = ['REQ-001', 'REQ-002', 'REQ-003', 'REQ-004'];
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), json_encode($plan));
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.md'), "catalog\n");

        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Module « accounts » absent de MODULES.json', $out);
        $this->assertCount(2, $this->featureMissions($root));
    }

    public function testSecuritySensitivityIsCarriedAndNeverRelaxed(): void
    {
        $plan = ['schema' => 1, 'modules' => [
            $this->module('catalog', ['requirements' => ['REQ-001', 'REQ-003', 'REQ-004']]),
            $this->module('auth', [
                'title' => 'Authentification',
                'goal' => 'Connexion des utilisateurs par mot de passe et gestion des sessions.',
                'files_scope' => ['src/Auth/**'],
                'requirements' => ['REQ-002'],
                'security_sensitive' => false, // déclaré à tort : SecurityRisk le durcit
            ]),
        ]];
        [$agentic, $id, $root] = $this->projectAtModules($plan);
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.md'), "catalog auth\n");
        $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'découpage valide');
        $this->assertSame(0, $this->cli($root, ['project:expand', $id])[0]);
        $ledger = $this->ledger($agentic, $id);

        $this->assertTrue($agentic->state()->load($ledger['auth'])->flags['security_sensitive']);
        $this->assertNotSame(Task::SKIPPED, $agentic->orchestrator()->tasks($ledger['auth'])->get('security')->status);
        $this->assertFalse($agentic->state()->load($ledger['catalog'])->flags['security_sensitive']);
        $this->assertSame(Task::SKIPPED, $agentic->orchestrator()->tasks($ledger['catalog'])->get('security')->status);
        $this->assertStringContainsString('déclaré non sensible, effectif sensible', (string) file_get_contents($agentic->state()->missionPath($ledger['auth'], 'brief.md')));
    }

    public function testCommandIsRegisteredUnderBothNamesAndOtherWorkflowsUntouched(): void
    {
        $app = ApplicationFactory::standalone($this->project());
        $this->assertTrue($app->has('project:expand'));
        $this->assertTrue($app->has('agentic:project:expand'));
        $wfs = (new Agentic($this->project()))->workflows();
        $this->assertSame(['analysis', 'architecture', 'planning', 'fullstack', 'backend', 'frontend', 'qa', 'security', 'review', 'final'], $wfs->get('feature')->order());
    }
}
