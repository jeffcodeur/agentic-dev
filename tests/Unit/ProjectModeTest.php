<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Agentic;
use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Core\Project\ProjectSpec;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** P0-5, étape 1 : commande `agentic project`, stockage du cahier des charges, workflow `project`. */
final class ProjectModeTest extends TestCase
{
    private function spec(string $extra = ''): string
    {
        return "# Boutique en ligne\n\n## Contexte\n\nLes clients commandent des produits artisanaux, paient en ligne et suivent leur livraison. "
            . "Les vendeurs gèrent leur catalogue, leurs stocks et leurs remboursements depuis un tableau de bord dédié.\n\n"
            . "## Règles\n\nUne commande annulée avant expédition est remboursée intégralement. Un vendeur ne voit que ses propres commandes. "
            . "Les prix sont exprimés en euros avec deux décimales.\n\n```\n# pas un titre\n```\n\n### Contraintes\n\nHébergement en Europe, pages rapides.\n" . $extra;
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

    private function installed(array $files = []): string
    {
        $root = $this->project($files + ['.claude/.keep' => '']);
        $this->assertSame(0, $this->cli($root, ['install', '-i', 'claude'])[0]);

        return $root;
    }

    private function missionId(string $root): string
    {
        $missions = (new Agentic($root))->state()->all();
        $this->assertCount(1, $missions);

        return $missions[0]->id;
    }

    public function testProjectWorkflowHasTheThreePlanningPhasesAndNoCode(): void
    {
        $wf = (new Agentic($this->project()))->workflows()->get('project');
        $this->assertSame(['analysis', 'architecture', 'modules', 'final'], $wf->order());
        $this->assertSame(['PRD.md', 'BUSINESS_RULES.md', 'OPEN_QUESTIONS.md'], $wf->phase('analysis')->deliverables);
        $this->assertSame(['ARCHITECTURE.md'], $wf->phase('architecture')->deliverables);
        $this->assertSame(['MODULES.md', 'MODULES.json'], $wf->phase('modules')->deliverables);
        $this->assertSame(['analysis'], $wf->phase('architecture')->dependsOn);
        $this->assertSame(['architecture'], $wf->phase('modules')->dependsOn);
        foreach ($wf->phases() as $phase) {
            $this->assertNull($phase->when, "{$phase->id} : aucune phase conditionnelle");
            $this->assertContains('deliverables', $phase->requires);
            $this->assertNotContains('checks', $phase->requires, 'Project Mode ne produit pas de code');
        }
        $this->assertStringContainsString('SPEC.md', $wf->phase('analysis')->gate);
        $this->assertStringContainsString('sans relire SPEC.md', $wf->phase('architecture')->gate);
        $this->assertStringContainsString('sans relire SPEC.md', $wf->phase('modules')->gate);
    }

    public function testExistingWorkflowsAreUnchanged(): void
    {
        $wfs = (new Agentic($this->project()))->workflows();
        $this->assertSame(['analysis', 'architecture', 'planning', 'fullstack', 'backend', 'frontend', 'qa', 'security', 'review', 'final'], $wfs->get('feature')->order());
        $this->assertSame(['detection', 'scoping', 'architecture'], array_slice($wfs->get('init')->order(), 0, 3));
    }

    public function testProjectFromFileStoresSpecOutlineAndMetaAndCreatesMission(): void
    {
        $root = $this->installed(['docs/cahier.md' => $this->spec()]);
        [$code, $out] = $this->cli($root, ['project', $root . '/docs/cahier.md']);
        $this->assertSame(0, $code, $out);
        $id = $this->missionId($root);
        $state = (new Agentic($root))->state();

        $mission = $state->load($id);
        $this->assertSame('project', $mission->workflow);
        $this->assertSame('Projet : Boutique en ligne', $mission->description);
        $this->assertSame(trim($this->spec()) . "\n", file_get_contents($state->missionPath($id, 'spec/SPEC.md')));

        $outline = (string) file_get_contents($state->missionPath($id, 'spec/OUTLINE.md'));
        $this->assertStringContainsString('L1 — Boutique en ligne', $outline);
        $this->assertStringContainsString('  - L3 — Contexte', $outline);
        $this->assertStringContainsString('    - L', $outline); // « Contraintes » (niveau 3)
        $this->assertStringNotContainsString('pas un titre', $outline, 'un « titre » dans un bloc de code est ignoré');

        $meta = json_decode((string) file_get_contents($state->missionPath($id, 'spec/meta.json')), true);
        $this->assertSame('cahier.md', $meta['source'], 'nom de fichier seul, jamais le chemin absolu');
        $this->assertSame(hash('sha256', $this->spec() === '' ? '' : trim($this->spec()) . "\n"), $meta['sha256']);
        $this->assertFalse($meta['secrets_masked']);
        $this->assertStringNotContainsString($root, (string) file_get_contents($state->missionPath($id, 'spec/meta.json')));

        $this->assertStringContainsString('Cahier des charges enregistré', (string) file_get_contents($state->missionPath($id, 'decisions.md')));
        $this->assertStringContainsString('analysis', $out);
        $this->assertStringContainsString('ne lance aucun modèle', $out);
    }

    public function testBriefTellsEachPhaseWhatToReadSoSpecIsReadOnce(): void
    {
        $root = $this->installed();
        $this->assertSame(0, $this->cli($root, ['project', '--text=' . $this->spec()])[0]);
        $id = $this->missionId($root);
        $brief = (string) file_get_contents((new Agentic($root))->state()->missionPath($id, 'brief.md'));

        $this->assertStringContainsString('Règles de lecture', $brief);
        $this->assertMatchesRegularExpression('/\| analysis \| `spec\/SPEC\.md` en entier/', $brief);
        $this->assertMatchesRegularExpression('/\| architecture \| `PRD\.md`.*\| `SPEC\.md`/', $brief);
        $this->assertMatchesRegularExpression('/\| modules \| `ARCHITECTURE\.md`, `PRD\.md` \| `SPEC\.md` \|/', $brief);
        $this->assertStringContainsString('REQ-001', $brief);
    }

    public function testSpecIsRedactedBeforeStorage(): void
    {
        $root = $this->installed();
        $secret = 'sk-' . str_repeat('a1B2c3D4', 4);
        [$code, $out] = $this->cli($root, ['project', '--text=' . $this->spec("\nClé API : {$secret}\nDB_PASSWORD=hunter2hunter2\n")]);
        $this->assertSame(0, $code, $out);
        $id = $this->missionId($root);
        $state = (new Agentic($root))->state();
        $stored = (string) file_get_contents($state->missionPath($id, 'spec/SPEC.md'));

        $this->assertStringNotContainsString($secret, $stored);
        $this->assertStringNotContainsString('hunter2hunter2', $stored);
        $this->assertStringContainsString('[SECRET MASQUÉ]', $stored);
        $this->assertTrue(json_decode((string) file_get_contents($state->missionPath($id, 'spec/meta.json')), true)['secrets_masked']);
        $this->assertStringContainsString('secrets probables', $out);
        foreach (['spec/meta.json', 'spec/OUTLINE.md', 'brief.md', 'decisions.md', 'state.json'] as $file) {
            $this->assertStringNotContainsString($secret, (string) file_get_contents($state->missionPath($id, $file)));
        }
    }

    public function testRejectsInvalidSourcesWithoutCreatingAMission(): void
    {
        $root = $this->installed([
            'vide.md' => "  \n",
            'court.md' => "# Titre\n\nUne boutique.\n",
            'gros.md' => str_repeat('mot ', (int) (ProjectSpec::MAX_BYTES / 4) + 10),
            'cahier.pdf' => '%PDF-1.4 ' . $this->spec(),
            'cahier.docx' => 'PK' . $this->spec(),
            'binaire.md' => $this->spec() . "\0\1\2",
            'latin1.md' => $this->spec() . "\xE9t\xE9",
            '.env' => 'APP_KEY=base64:secret',
            'sans-extension' => $this->spec(),
        ]);
        $expectations = [
            ['vide.md', 'vide'],
            ['court.md', 'trop court'],
            ['gros.md', 'trop volumineux'],
            ['cahier.pdf', 'Format refusé'],
            ['cahier.docx', 'Format refusé'],
            ['binaire.md', 'binaire'],
            ['latin1.md', 'UTF-8'],
            ['.env', 'Format refusé'],
            ['sans-extension', 'Format refusé'],
            ['absent.md', 'introuvable'],
        ];
        foreach ($expectations as [$file, $message]) {
            [$code, $out] = $this->cli($root, ['project', $root . '/' . $file]);
            $this->assertSame(1, $code, $file);
            $this->assertStringContainsString($message, $out, $file);
        }
        $this->assertSame([], (new Agentic($root))->state()->all(), 'aucune mission orpheline après un refus');
    }

    public function testSymlinkedSpecIsRefused(): void
    {
        $root = $this->installed(['reel.md' => $this->spec()]);
        symlink($root . '/reel.md', $root . '/lien.md');
        [$code, $out] = $this->cli($root, ['project', $root . '/lien.md']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('lien symbolique', $out);
    }

    public function testNeedsExactlyOneSourceAndAnInstalledProject(): void
    {
        $root = $this->installed(['c.md' => $this->spec()]);
        $this->assertSame(1, $this->cli($root, ['project'])[0]);
        $this->assertSame(1, $this->cli($root, ['project', $root . '/c.md', '--text=' . $this->spec()])[0]);
        $this->assertSame([], (new Agentic($root))->state()->all());

        $bare = $this->project();
        [$code, $out] = $this->cli($bare, ['project', '--text=' . $this->spec()]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pas installé', $out);
    }

    public function testExplicitTitleOverridesAndFallbackUsesFirstLine(): void
    {
        $this->assertSame('Projet : Mon titre', ProjectSpec::fromText($this->spec())->title('Mon titre'));
        $plain = ProjectSpec::fromText(str_repeat('Application de gestion des réservations pour des salles de sport. ', 8));
        $this->assertStringStartsWith('Projet : Application de gestion', $plain->title());
        $this->assertLessThanOrEqual(120 + 9, mb_strlen($plain->title()));
        $this->assertSame([], $plain->headings());
    }

    public function testNormalizesLineEndingsAndBom(): void
    {
        $spec = ProjectSpec::fromText("\xEF\xBB\xBF" . str_replace("\n", "\r\n", $this->spec()));
        $this->assertStringNotContainsString("\r", $spec->text);
        $this->assertStringStartsWith('# Boutique', $spec->text);
    }

    public function testPhasesFollowTheDependencyChainAndDeliverablesAreEnforced(): void
    {
        $root = $this->installed();
        $this->assertSame(0, $this->cli($root, ['project', '--text=' . $this->spec()])[0]);
        $agentic = new Agentic($root);
        $id = $this->missionId($root);
        $o = $agentic->orchestrator();
        $ready = fn (): array => array_map(static fn (Task $t): string => $t->id, $o->tasks($id)->ready());

        $this->assertSame(['analysis'], $ready());
        $o->startTask($id, 'analysis');
        try {
            $o->report($id, 'analysis', Task::DONE, 'terminé');
            $this->fail('analysis ne peut pas se clore sans PRD.md, BUSINESS_RULES.md et OPEN_QUESTIONS.md');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('PRD.md', $e->getMessage());
        }
        $state = $agentic->state();
        foreach (['PRD.md', 'BUSINESS_RULES.md', 'OPEN_QUESTIONS.md'] as $file) {
            file_put_contents($state->missionPath($id, $file), "# {$file}\nREQ-001 : les clients commandent des produits artisanaux et suivent leur livraison.\n");
        }
        $o->report($id, 'analysis', Task::DONE, 'PRD, règles et questions rédigés');
        $this->assertSame(['architecture'], $ready());
    }

    public function testCommandIsRegisteredUnderBothNamesAndDocumentedWithoutTouchingOtherCommands(): void
    {
        $short = ApplicationFactory::standalone($this->project());
        $this->assertTrue($short->has('project'));
        $this->assertTrue($short->has('agentic:project'));
        $this->assertTrue($short->has('feature') && $short->has('risk'));
    }
}
