<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Core\Project\ModulesValidator;
use AgenticDev\Core\Security\SecurityRisk;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** P0-5, étape 2 : contrat MODULES.json, validateur PHP et preuve de clôture de la phase `modules`. */
final class ModulesContractTest extends TestCase
{
    private const REQS = ['REQ-001', 'REQ-002', 'REQ-003'];

    private function validator(): ModulesValidator
    {
        return new ModulesValidator((new Agentic($this->project()))->state(), new SecurityRisk());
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

    /** Trois modules valides qui couvrent REQ-001 à REQ-003. */
    private function plan(?array $modules = null): array
    {
        return ['schema' => 1, 'modules' => $modules ?? [
            $this->module('catalog', ['requirements' => ['REQ-001']]),
            $this->module('orders', ['requirements' => ['REQ-002'], 'depends_on' => ['catalog']]),
            $this->module('reports', ['requirements' => ['REQ-003'], 'depends_on' => ['orders']]),
        ]];
    }

    private function errors(array $plan, ?array $reqs = self::REQS, ?string $view = null): array
    {
        return $this->validator()->validateData($plan, $reqs, $view)->errors;
    }

    private function assertError(string $needle, array $errors): void
    {
        foreach ($errors as $e) {
            if (str_contains($e, $needle)) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("Aucune erreur ne contient « {$needle} » : " . json_encode($errors, JSON_UNESCAPED_UNICODE));
    }

    public function testValidPlanIsAcceptedWithNormalizedModulesAndTopologicalOrder(): void
    {
        $report = $this->validator()->validateData($this->plan([
            $this->module('reports', ['requirements' => ['REQ-003'], 'depends_on' => ['orders']]),
            $this->module('orders', ['requirements' => ['REQ-002'], 'depends_on' => ['catalog']]),
            $this->module('catalog'),
        ]), self::REQS, 'catalog orders reports');
        $this->assertSame([], $report->errors);
        $this->assertSame(['catalog', 'orders', 'reports'], $report->order, 'les dépendances passent avant leurs dépendants');
        $this->assertSame('feature', $report->modules[0]['workflow']);
        $this->assertFalse($report->modules[0]['security']['effective']);
        $this->assertSame('none_detected', $report->modules[0]['security']['verdict']);
    }

    public function testRejectsMalformedRoot(): void
    {
        $this->assertError('objet attendu', $this->errors([1, 2]));
        $this->assertError('"schema"', $this->errors(['schema' => 2, 'modules' => [$this->module('catalog')]], ['REQ-001']));
        $this->assertError('"modules" doit être une liste non vide', $this->errors(['schema' => 1, 'modules' => []]));
        $this->assertError('clé inconnue « extra »', $this->errors(['schema' => 1, 'extra' => 1, 'modules' => [$this->module('catalog')]], ['REQ-001']));
        $this->assertError('maximum 50', $this->errors(['schema' => 1, 'modules' => array_map(fn (int $i): array => $this->module('m' . $i), range(1, 51))]));
    }

    public function testRejectsDuplicateAndInvalidIds(): void
    {
        $errors = $this->errors($this->plan([$this->module('catalog'), $this->module('catalog', ['files_scope' => ['src/other/**']]), $this->module('Bad_Id'), $this->module('x')]), ['REQ-001']);
        $this->assertError('identifiant en double', $errors);
        $this->assertError('"id" invalide', $errors);
    }

    public function testRejectsMissingUnknownAndMistypedFields(): void
    {
        $bare = ['id' => 'catalog'];
        $errors = $this->errors($this->plan([$bare]), ['REQ-001']);
        foreach (['title', 'goal', 'files_scope', 'acceptance_criteria', 'requirements', 'security_sensitive'] as $key) {
            $this->assertError("\"{$key}\" manquant", $errors);
        }
        $errors = $this->errors($this->plan([$this->module('catalog', ['depend_on' => ['x'], 'security_sensitive' => 'non', 'title' => 'ab', 'workflow' => 'bugfix'])]), ['REQ-001']);
        $this->assertError('clé inconnue « depend_on »', $errors);
        $this->assertError('security_sensitive', $errors);
        $this->assertError('"title"', $errors);
        $this->assertError('"workflow"', $errors);
    }

    public function testRejectsUnknownSelfAndCircularDependencies(): void
    {
        $errors = $this->errors($this->plan([
            $this->module('mod-a', ['depends_on' => ['mod-a', 'ghost'], 'requirements' => ['REQ-001']]),
        ]), ['REQ-001']);
        $this->assertError('dépend de lui-même', $errors);
        $this->assertError('dépendance inconnue « ghost »', $errors);

        $errors = $this->errors($this->plan([
            $this->module('mod-a', ['depends_on' => ['mod-c'], 'requirements' => ['REQ-001']]),
            $this->module('mod-b', ['depends_on' => ['mod-a'], 'requirements' => ['REQ-002']]),
            $this->module('mod-c', ['depends_on' => ['mod-b'], 'requirements' => ['REQ-003']]),
        ]));
        $this->assertError('dépendances circulaires : mod-a → mod-c → mod-b → mod-a', $errors);
    }

    public function testRequirementsMustCoverThePrdExactly(): void
    {
        $this->assertError('couvertes par aucun module : REQ-003', $this->errors($this->plan([
            $this->module('catalog', ['requirements' => ['REQ-001']]),
            $this->module('orders', ['requirements' => ['REQ-002'], 'depends_on' => ['catalog']]),
        ])));
        $this->assertError('REQ-009 n\'existe pas dans PRD.md', $this->errors($this->plan([
            $this->module('catalog', ['requirements' => ['REQ-001', 'REQ-009']]),
        ]), ['REQ-001']));
        $this->assertError('"requirements"', $this->errors($this->plan([$this->module('catalog', ['requirements' => []])]), ['REQ-001']));
        $this->assertError('"requirements" : valeur « FOO-1 » invalide', $this->errors($this->plan([$this->module('catalog', ['requirements' => ['FOO-1']])]), ['REQ-001']));
        $this->assertError('PRD.md introuvable', $this->errors($this->plan(), null));
        $this->assertError('aucun identifiant REQ-xxx', $this->errors($this->plan(), []));
    }

    public function testRejectsEmptyOrVagueAcceptanceCriteria(): void
    {
        $this->assertError('"acceptance_criteria"', $this->errors($this->plan([$this->module('catalog', ['acceptance_criteria' => []])]), ['REQ-001']));
        $this->assertError('critère d\'acceptation', $this->errors($this->plan([$this->module('catalog', ['acceptance_criteria' => ['ok']])]), ['REQ-001']));
        $this->assertError('en double', $this->errors($this->plan([$this->module('catalog', ['acceptance_criteria' => ['Le catalogue liste les produits.', 'le catalogue liste les produits.']])]), ['REQ-001']));
    }

    /** @return iterable<string, array{0: string}> */
    public static function unsafeScopes(): iterable
    {
        yield 'absolue' => ['/etc/passwd'];
        yield 'remontée' => ['src/../../secret/**'];
        yield 'joker initial' => ['**/*.php'];
        yield 'toute la racine' => ['*'];
        yield 'point' => ['./.'];
        yield 'segment vide' => ['src//Catalog'];
        yield 'antislash' => ['src\\Catalog'];
        yield 'caractère exotique' => ['src/$(id)/**'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeScopes')]
    public function testRejectsUnsafeOrTooBroadFileScopes(string $scope): void
    {
        $this->assertError('files_scope', $this->errors($this->plan([$this->module('catalog', ['files_scope' => [$scope]])]), ['REQ-001']));
    }

    public function testIndependentModulesCannotShareFilesButDependentOnesCan(): void
    {
        $shared = [
            $this->module('catalog', ['files_scope' => ['src/Shop/**'], 'requirements' => ['REQ-001']]),
            $this->module('orders', ['files_scope' => ['src/Shop/Order/*.php'], 'requirements' => ['REQ-002']]),
        ];
        $this->assertError('indépendants mais leurs zones se chevauchent', $this->errors($this->plan($shared), ['REQ-001', 'REQ-002']));

        $shared[1]['depends_on'] = ['catalog'];
        $this->assertSame([], $this->errors($this->plan($shared), ['REQ-001', 'REQ-002']), 'ordonnés : le partage est possible');

        $indirect = [
            $this->module('mod-a', ['files_scope' => ['src/Core/**'], 'requirements' => ['REQ-001']]),
            $this->module('mod-b', ['files_scope' => ['src/B/**'], 'depends_on' => ['mod-a'], 'requirements' => ['REQ-002']]),
            $this->module('mod-c', ['files_scope' => ['src/Core/Extra.php'], 'depends_on' => ['mod-b'], 'requirements' => ['REQ-003']]),
        ];
        $this->assertSame([], $this->errors($this->plan($indirect)), 'la dépendance indirecte compte');

        $disjoint = [
            $this->module('mod-a', ['files_scope' => ['src/Catalog/*.php'], 'requirements' => ['REQ-001']]),
            $this->module('mod-b', ['files_scope' => ['src/Catalog/Order/*.php', 'tests/Catalog/**'], 'requirements' => ['REQ-002']]),
        ];
        $this->assertSame([], $this->errors($this->plan($disjoint), ['REQ-001', 'REQ-002']));
    }

    public function testScopeOverlapRules(): void
    {
        $this->assertTrue(ModulesValidator::scopesOverlap('src/Catalog', 'src/Catalog/Product.php'));
        $this->assertTrue(ModulesValidator::scopesOverlap('src/**', 'src/Catalog/Product.php'));
        $this->assertTrue(ModulesValidator::scopesOverlap('src/Catalog/*.php', 'src/Catalog/Product.php'));
        $this->assertFalse(ModulesValidator::scopesOverlap('src/Catalog/**', 'src/Orders/**'));
        $this->assertFalse(ModulesValidator::scopesOverlap('src/Catalog/*.php', 'src/Catalog/Sub/Foo.php'));
        $this->assertFalse(ModulesValidator::scopesOverlap('templates/**', 'src/**'));
    }

    public function testHumanViewMustMentionEveryModule(): void
    {
        $this->assertError('MODULES.md ne mentionne pas le module « reports »', $this->errors($this->plan(), self::REQS, "# Modules\ncatalog\norders\n"));
        $this->assertSame([], $this->errors($this->plan(), self::REQS, 'catalog orders reports'));
    }

    public function testDeclaredNonSensitiveModuleIsHardenedNeverRelaxed(): void
    {
        $risky = $this->module('auth', ['title' => 'Authentification', 'goal' => 'Connexion des utilisateurs par mot de passe et gestion des sessions.', 'files_scope' => ['src/Auth/**']]);
        $report = $this->validator()->validateData($this->plan([$risky]), ['REQ-001']);
        $this->assertSame([], $report->errors);
        $this->assertFalse($report->modules[0]['security']['declared']);
        $this->assertTrue($report->modules[0]['security']['effective'], 'security_sensitive=false ne contourne pas SecurityRisk');
        $this->assertNotSame('none_detected', $report->modules[0]['security']['verdict']);
        $this->assertNotSame([], $report->warnings);

        $declared = $this->validator()->validateData($this->plan([$this->module('catalog', ['security_sensitive' => true])]), ['REQ-001']);
        $this->assertTrue($declared->modules[0]['security']['effective'], 'une décision explicite « sensible » est conservée');
        $this->assertSame([], $declared->warnings);
    }

    public function testInvalidReportExposesNoUsableModules(): void
    {
        $report = $this->validator()->validateData($this->plan([$this->module('catalog', ['depends_on' => ['ghost']])]), ['REQ-001']);
        $this->assertFalse($report->ok());
        $this->assertSame([], $report->modules);
        $this->assertSame([], $report->order);
    }

    // --- Intégration : lecture des fichiers de la mission et clôture de la phase ---

    private function missionAtModules(): array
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
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.md'), "# Modules\n\ncatalog, orders, reports\n");

        return [$agentic, $id, $root];
    }

    private function cli(string $root, array $args): array
    {
        $app = ApplicationFactory::standalone($root);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $input = new ArgvInput(array_merge(['agentic'], $args, ['--project=' . $root]));
        $input->setInteractive(false);

        return [$app->run($input, $output), $output->fetch()];
    }

    private function writeJson(Agentic $agentic, string $id, string $content): void
    {
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), $content);
    }

    public function testModulesPhaseCannotCloseWithoutAValidModulesJson(): void
    {
        [$agentic, $id, $root] = $this->missionAtModules();
        $o = $agentic->orchestrator();

        $this->assertStringContainsString('MODULES.json absent', implode("\n", $agentic->completionGate()->missing($id, $o->tasks($id)->get('modules'))));
        $this->writeJson($agentic, $id, '{ pas du json');
        [$code, $out] = $this->cli($root, ['verify', $id, 'modules']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('MODULES.json invalide', $out);
        $this->assertStringContainsString('JSON valide', $out);

        $this->writeJson($agentic, $id, json_encode($this->plan([$this->module('catalog', ['requirements' => ['REQ-001']])])));
        try {
            $o->report($id, 'modules', Task::DONE, 'découpage rédigé');
            $this->fail('REQ-002 et REQ-003 ne sont couverts par aucun module');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('couvertes par aucun module : REQ-002, REQ-003', $e->getMessage());
        }
        $this->assertSame(Task::IN_PROGRESS, $o->tasks($id)->get('modules')->status);

        $this->writeJson($agentic, $id, json_encode($this->plan()));
        $done = $o->report($id, 'modules', Task::DONE, 'découpage valide en trois modules');
        $this->assertSame(Task::DONE, $done->status);
        $this->assertSame([], $agentic->completionGate()->missing($id, $o->tasks($id)->get('modules')));
    }

    public function testRejectsOversizedAndNonObjectFiles(): void
    {
        [$agentic, $id] = $this->missionAtModules();
        $gate = $agentic->completionGate();
        $task = $agentic->orchestrator()->tasks($id)->get('modules');

        $this->writeJson($agentic, $id, str_repeat(' ', ModulesValidator::MAX_BYTES + 1));
        $this->assertStringContainsString('trop volumineux', implode("\n", $gate->missing($id, $task)));
        $this->writeJson($agentic, $id, '[1, 2]');
        $this->assertStringContainsString('objet attendu', implode("\n", $gate->missing($id, $task)));
        $this->writeJson($agentic, $id, '');
        $this->assertStringContainsString('vide', implode("\n", $gate->missing($id, $task)));
    }

    public function testManyErrorsAreCappedInTheGateMessage(): void
    {
        [$agentic, $id] = $this->missionAtModules();
        $modules = array_map(fn (int $i): array => ['id' => 'm' . $i], range(1, 30));
        $this->writeJson($agentic, $id, json_encode(['schema' => 1, 'modules' => $modules]));
        $missing = $agentic->completionGate()->missing($id, $agentic->orchestrator()->tasks($id)->get('modules'));
        $this->assertLessThanOrEqual(14, count($missing));
        $this->assertStringContainsString('autre(s) erreur(s)', implode("\n", $missing));
    }

    public function testOtherWorkflowsDoNotRequireModules(): void
    {
        $wfs = (new Agentic($this->project()))->workflows();
        foreach (['feature', 'bugfix', 'init', 'audit', 'release'] as $id) {
            foreach ($wfs->get($id)->phases() as $phase) {
                $this->assertNotContains('modules', $phase->requires, "{$id}/{$phase->id}");
            }
        }
        $this->assertContains('modules', $wfs->get('project')->phase('modules')->requires);
    }

    public function testWorkflowAcceptsModulesAsKnownRequirement(): void
    {
        $this->assertContains('modules', \AgenticDev\Core\Workflow\Workflow::REQUIREMENTS);
        $this->expectException(\InvalidArgumentException::class);
        \AgenticDev\Core\Workflow\Workflow::fromArray(['id' => 'w', 'name' => 'W', 'phases' => [['id' => 'a', 'agent' => 'orchestrator', 'requires' => ['inconnu']]]]);
    }
}
