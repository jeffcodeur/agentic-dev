<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Integration;

use AgenticDev\Agentic;
use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Core\Project\ModulesContract;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** P0-5, parcours complet sur un projet Symfony : project → validation → relecture → project:expand → project:status. Aucun modèle n'est lancé. */
final class ProjectJourneyTest extends TestCase
{
    /** @return array{0: int, 1: string} */
    private function cli(string $root, array $args): array
    {
        $app = ApplicationFactory::standalone($root);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $input = new ArgvInput(array_merge(['agentic'], $args, ['--project=' . $root]));
        $input->setInteractive(false);

        return [$app->run($input, $output), (string) preg_replace('/\s+/', ' ', $output->fetch())];
    }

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

    /** @return array{0: string, 1: string, 2: Agentic} racine Symfony, mission de projet, façade */
    private function symfonyProject(string $integrations = 'all'): array
    {
        $root = $this->project(['src/Kernel.php' => '<?php'], 'symfony');
        $this->assertSame(0, $this->cli($root, ['install', '-i', $integrations])[0]);
        file_put_contents($root . '/cahier.md', "# Boutique en ligne\n\n" . str_repeat('Les clients commandent des produits artisanaux et suivent leur livraison. ', 6));
        [$code, $out] = $this->cli($root, ['project', $root . '/cahier.md']);
        $this->assertSame(0, $code, $out);
        $agentic = new Agentic($root);

        return [$root, $agentic->state()->all()[0]->id, $agentic];
    }

    private function produce(Agentic $agentic, string $id, array $plan): void
    {
        $o = $agentic->orchestrator();
        $reqs = 'REQ-001 REQ-002 REQ-003';
        foreach (['analysis' => ['PRD.md', 'BUSINESS_RULES.md', 'OPEN_QUESTIONS.md'], 'architecture' => ['ARCHITECTURE.md']] as $phase => $files) {
            $o->startTask($id, $phase);
            foreach ($files as $f) {
                file_put_contents($agentic->state()->missionPath($id, $f), "# {$f}\n{$reqs}\n");
            }
            $o->report($id, $phase, Task::DONE, 'rédigé');
        }
        $o->startTask($id, 'modules');
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.md'), "# Modules\n\ncatalog orders accounts\n");
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), json_encode($plan));
    }

    private function plan(): array
    {
        return ['schema' => 1, 'modules' => [
            $this->module('catalog', ['requirements' => ['REQ-001']]),
            $this->module('orders', ['requirements' => ['REQ-002'], 'depends_on' => ['catalog']]),
            $this->module('accounts', ['requirements' => ['REQ-003'], 'security_sensitive' => true]),
        ]];
    }

    /** @return array<string, string> chemin → empreinte, pour prouver qu'une commande n'a rien écrit */
    private function snapshot(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $files[$f->getPathname()] = md5_file($f->getPathname()) . filemtime($f->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    public function testFullJourneyOnSymfonyProject(): void
    {
        [$root, $id, $agentic] = $this->symfonyProject();
        $this->assertSame('symfony', $agentic->analysis()->framework);

        // 1. Phase de découpage invalide : le statut le dit, la clôture est refusée.
        $this->produce($agentic, $id, ['schema' => 1, 'modules' => [$this->module('catalog', ['requirements' => ['REQ-001']])]]);
        [$code, $out] = $this->cli($root, ['project:status', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('non valide', $out);
        $this->assertStringContainsString('REQ-002', $out);
        $refused = false;
        try {
            $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'tentative');
        } catch (\DomainException $e) {
            $refused = true;
            $this->assertStringContainsString('MODULES.json invalide', $e->getMessage());
        }
        $this->assertTrue($refused, 'la clôture doit être refusée tant que le découpage est invalide');
        $this->assertSame([], array_filter($agentic->state()->all(), static fn (MissionState $m): bool => $m->workflow === 'feature'));

        // 2. Découpage corrigé et clos.
        file_put_contents($agentic->state()->missionPath($id, 'MODULES.json'), json_encode($this->plan()));
        [, $out] = $this->cli($root, ['project:status', $id]);
        $this->assertStringContainsString('MODULES.json valide', $out);
        $this->assertStringContainsString('phase « modules » n\'est pas terminée', $out);
        $this->assertSame(1, $this->cli($root, ['project:expand', $id])[0], 'pas d\'expansion avant la clôture');
        $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'découpage relu');

        // 3. Statut avant expansion : lecture seule, rien n'est créé.
        $before = $this->snapshot($root . '/.agentic');
        [$code, $out] = $this->cli($root, ['project:status', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->snapshot($root . '/.agentic'), 'project:status ne doit rien écrire');
        $this->assertStringContainsString('project:expand', $out);
        $this->assertStringContainsString('en attente', $out);
        $this->assertStringContainsString('catalog (pas encore de mission)', $out);
        $this->assertStringContainsString('🔒', $out);

        // 4. Expansion : vague 1 = catalog et accounts.
        [$code, $out] = $this->cli($root, ['project:expand', $id]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 mission(s) créée(s)', $out);
        $report = $agentic->projectStatus()->report($id);
        $states = array_column($report['modules'], 'state', 'id');
        $this->assertSame(['catalog' => 'active', 'orders' => 'waiting', 'accounts' => 'active'], $states);
        $this->assertSame(['total' => 3, 'completed' => 0, 'active' => 2, 'blocked' => 0, 'ready' => 0, 'waiting' => 1], $report['progress']);

        // 5. Idempotence.
        $this->assertStringContainsString('Aucune nouvelle mission', $this->cli($root, ['project:expand', $id])[1]);
        $this->assertCount(2, array_filter($agentic->state()->all(), static fn (MissionState $m): bool => $m->workflow === 'feature'));

        // 6. La mission de module sensible hérite de la sécurité ; la mission de catalog ne la reçoit pas.
        $byModule = array_column($report['modules'], 'mission', 'id');
        $this->assertTrue($agentic->state()->load($byModule['accounts'])->flags['security_sensitive'] ?? false);
        $this->assertFalse($agentic->state()->load($byModule['catalog'])->flags['security_sensitive'] ?? false);

        // 7. Catalog terminé : « orders » devient prêt (statut), puis créé par l'expansion suivante.
        $m = $agentic->state()->load($byModule['catalog']);
        $m->status = MissionState::COMPLETED;
        $agentic->state()->save($m, $agentic->orchestrator()->tasks($byModule['catalog']));
        $states = array_column($agentic->projectStatus()->report($id)['modules'], 'state', 'id');
        $this->assertSame('ready', $states['orders']);
        $this->assertStringContainsString('1 mission(s) créée(s)', $this->cli($root, ['project:expand', $id])[1]);

        // 8. Sortie JSON exploitable.
        [$code, $json] = $this->cli($root, ['project:status', $id, '--json']);
        $data = json_decode($json, true);
        $this->assertSame(0, $code);
        $this->assertSame($id, $data['mission']['id']);
        $this->assertTrue($data['expandable']);
        $this->assertSame(['REQ-001', 'REQ-002', 'REQ-003'], $data['requirements']);
        $this->assertSame(1, $data['progress']['completed']);
    }

    public function testStatusCommandIsRegisteredUnderBothNames(): void
    {
        $app = ApplicationFactory::standalone($this->project([], 'symfony'));
        $this->assertTrue($app->has('project:status'));
        $this->assertTrue($app->has('agentic:project:status'));
        $this->assertTrue($app->get('project:status')->getDefinition()->hasOption('json'));
    }

    public function testStatusRefusesOtherWorkflowsAndUnknownMissions(): void
    {
        $root = $this->project([], 'symfony');
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);
        $this->assertSame(0, $this->cli($root, ['feature', 'Ajouter un panier'])[0]);
        $feature = (new Agentic($root))->state()->all()[0]->id;

        [$code, $out] = $this->cli($root, ['project:status', $feature]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pas une mission de projet', $out);
        $this->assertSame(1, $this->cli($root, ['project:status', 'inconnue'])[0]);
        $this->assertSame(1, $this->cli($root, ['project:status', '../etc'])[0]);
    }

    public function testStatusReportsAMissionLostFromDisk(): void
    {
        [$root, $id, $agentic] = $this->symfonyProject('claude');
        $this->produce($agentic, $id, $this->plan());
        $agentic->orchestrator()->report($id, 'modules', Task::DONE, 'ok');
        $this->cli($root, ['project:expand', $id]);
        $missions = array_column($agentic->projectStatus()->report($id)['modules'], 'mission', 'id');
        $this->recursiveDelete($agentic->state()->missionPath($missions['catalog']));

        $states = array_column($agentic->projectStatus()->report($id)['modules'], 'state', 'id');
        $this->assertSame('missing', $states['catalog']);
    }

    private function recursiveDelete(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function testAgentInstructionsReachClaudeAndCursorAndStayWithinBudget(): void
    {
        $root = $this->project([], 'symfony');
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'all'])[0]);

        $expected = [
            'business-analyst' => ['REQ-001', 'OPEN_QUESTIONS.md', 'spec/SPEC.md'],
            'software-architect' => ['ARCHITECTURE.md', 'zones sensibles pour la sécurité', 'ne relis pas `spec/SPEC.md`'],
            'orchestrator' => ['MODULES.json', 'brief.md', 'project:status', 'project:expand'],
        ];
        foreach (['.claude', '.cursor'] as $dir) {
            foreach ($expected as $agent => $needles) {
                $content = (string) file_get_contents("{$root}/{$dir}/agents/{$agent}.md");
                foreach ($needles as $needle) {
                    $this->assertStringContainsString($needle, $content, "{$dir}/agents/{$agent}.md doit contenir « {$needle} »");
                }
            }
        }
        $this->assertCount(10, glob($root . '/.claude/agents/*.md'), 'aucun agent ajouté');
        $this->assertCount(10, glob($root . '/.cursor/agents/*.md'), 'aucun agent ajouté');
    }

    public function testBriefCarriesTheContractAndItsExampleIsValid(): void
    {
        [$root, $id, $agentic] = $this->symfonyProject('claude');
        $brief = (string) file_get_contents($agentic->state()->missionPath($id, 'brief.md'));
        foreach (['## Contrat de MODULES.json', 'files_scope', 'acceptance_criteria', 'depends_on', 'security_sensitive', 'requirements', 'REQ-', 'project:status'] as $needle) {
            $this->assertStringContainsString($needle, $brief);
        }
        $this->assertSame(1, substr_count($brief, '## Contrat de MODULES.json'));

        // L'exemple donné aux agents est accepté par le validateur : le contrat ne peut pas diverger du code.
        $report = $agentic->modulesValidator()->validateData(ModulesContract::example(), ['REQ-001', 'REQ-002'], 'catalog accounts');
        $this->assertSame([], $report->errors);
        $this->assertSame(['catalog', 'accounts'], $report->order);
    }

    public function testExistingWorkflowsAreUnchanged(): void
    {
        $root = $this->project([], 'symfony');
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);
        $agentic = new Agentic($root);
        $ids = array_map(static fn ($w): string => $w->id, $agentic->workflows()->all());
        sort($ids);
        $this->assertSame(['audit', 'bugfix', 'feature', 'init', 'project', 'release'], $ids);

        foreach (['feature' => ['analysis', 'architecture'], 'bugfix' => []] as $workflow => $phases) {
            $this->assertSame(0, $this->cli($root, [$workflow, 'Description de test pour ' . $workflow])[0]);
        }
        $this->assertSame(0, $this->cli($root, ['init'])[0]);
        $workflows = array_map(static fn (MissionState $m): string => $m->workflow, $agentic->state()->all());
        sort($workflows);
        $this->assertSame(['bugfix', 'feature', 'init'], $workflows);
        $this->assertNotContains('project', $workflows);
    }
}
