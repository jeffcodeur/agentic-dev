<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Integration;

use AgenticDev\Agentic;
use AgenticDev\Installation\Change;
use AgenticDev\Installation\Installer;
use AgenticDev\Installation\Report;
use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Tests\TestCase;

final class InstallerTest extends TestCase
{
    /** @param list<string> $ids */
    private function install(string $root, array $ids = ['claude', 'cursor'], bool $dry = false, bool $force = false): Report
    {
        $a = new Agentic($root);

        return $a->installer()->sync($a->integrations()->files($ids, $a->integrationContext()), $a->analysis()->adapterIds(), $ids, $dry, $force);
    }

    private function uninstall(string $root, bool $dry = false, bool $force = false): Report
    {
        return (new Agentic($root))->installer()->uninstall($dry, $force);
    }

    public function testInstallCreatesFilesAndManifest(): void
    {
        $root = $this->project(kind: 'laravel');
        $report = $this->install($root);

        self::assertFalse($report->hasConflicts());
        self::assertFileExists($root . '/.claude/agents/backend-engineer.md');
        self::assertFileExists($root . '/.cursor/agents/backend-engineer.md');
        self::assertFileExists($root . '/.claude/settings.json');
        self::assertFileExists($root . '/AGENTS.md');
        self::assertFileExists($root . '/.agentic/config.json');
        $manifest = json_decode((string) file_get_contents($root . '/.agentic/manifest.json'), true);
        self::assertSame(['claude', 'cursor'], $manifest['integrations']);
        self::assertContains('laravel', $manifest['adapters']);
        self::assertArrayHasKey('.claude/agents/backend-engineer.md', $manifest['files']);
    }

    public function testClaudeHookMatcherCoversDelegationToolNames(): void
    {
        // Claude Code 2.1.x nomme l'outil de délégation « Agent » (« Task » dans l'événement d'init) : les deux doivent être gardés.
        $root = $this->project();
        $this->install($root, ['claude']);
        $settings = json_decode((string) file_get_contents($root . '/.claude/settings.json'), true);
        $matcher = $settings['hooks']['PreToolUse'][0]['matcher'];

        foreach (['Bash', 'Write', 'Edit', 'Read', 'Task', 'Agent'] as $tool) {
            self::assertMatchesRegularExpression('/^(' . $matcher . ')$/', $tool);
        }
    }

    public function testInstallIsIdempotent(): void
    {
        $root = $this->project();
        $this->install($root);
        $second = $this->install($root);

        self::assertSame([Change::UNCHANGED], array_keys($second->counts()));
    }

    public function testDryRunWritesNothing(): void
    {
        $root = $this->project(['CLAUDE.md' => "# Mien\n"]);
        $before = $this->snapshot($root);
        $report = $this->install($root, dry: true);

        self::assertNotEmpty($report->of(Change::CREATE));
        self::assertSame($before, $this->snapshot($root));
        self::assertDirectoryDoesNotExist($root . '/.agentic');
    }

    public function testClaudeAloneDoesNotGenerateCursorFiles(): void
    {
        $root = $this->project();
        $this->install($root, ['claude']);

        self::assertFileExists($root . '/.claude/agents/orchestrator.md');
        self::assertDirectoryDoesNotExist($root . '/.cursor');
    }

    public function testCursorAloneDoesNotGenerateClaudeFiles(): void
    {
        $root = $this->project();
        $this->install($root, ['cursor']);

        self::assertFileExists($root . '/.cursor/rules/agentic-dev.mdc');
        self::assertFileExists($root . '/.cursor/agents/orchestrator.md');
        self::assertDirectoryDoesNotExist($root . '/.claude');
        self::assertFileDoesNotExist($root . '/CLAUDE.md');
    }

    public function testCustomisedManagedFileIsKeptOnUpdate(): void
    {
        $root = $this->project();
        $this->install($root);
        $path = $root . '/.claude/agents/qa-engineer.md';
        self::assertFileExists($path);
        file_put_contents($path, "perso\n");

        $report = $this->install($root);

        self::assertSame("perso\n", file_get_contents($path));
        self::assertFalse($report->hasConflicts());
        self::assertNotEmpty($report->of(Change::KEEP));
    }

    public function testUntrackedExistingFileIsAConflictAndNotOverwritten(): void
    {
        $root = $this->project(['.claude/agents/qa-engineer.md' => "à moi\n"]);
        $report = $this->install($root);

        self::assertTrue($report->hasConflicts());
        self::assertSame("à moi\n", file_get_contents($root . '/.claude/agents/qa-engineer.md'));
    }

    public function testForceOverwritesWithBackup(): void
    {
        $root = $this->project(['.claude/agents/qa-engineer.md' => "à moi\n"]);
        $this->install($root);
        $report = $this->install($root, force: true);

        self::assertNotEmpty($report->of(Change::OVERWRITE));
        self::assertNotSame("à moi\n", file_get_contents($root . '/.claude/agents/qa-engineer.md'));
        $found = glob($root . '/.agentic/backups/*/.claude/agents/qa-engineer.md') ?: [];
        self::assertCount(1, $found);
        self::assertSame("à moi\n", file_get_contents($found[0]));
    }

    public function testSharedFilesAreMergedNotReplacedAndRestoredOnUninstall(): void
    {
        $settings = json_encode(['permissions' => ['allow' => ['Bash(ls:*)']], 'env' => new \stdClass()]);
        $root = $this->project([
            'CLAUDE.md' => "# Mon projet\n\nRègles perso.\n",
            '.gitignore' => "vendor/\n",
            '.claude/settings.json' => $settings,
        ]);
        $this->install($root, ['claude']);

        self::assertStringContainsString('Règles perso.', (string) file_get_contents($root . '/CLAUDE.md'));
        self::assertStringContainsString('@AGENTS.md', (string) file_get_contents($root . '/CLAUDE.md'));
        $merged = json_decode((string) file_get_contents($root . '/.claude/settings.json'), true);
        self::assertContains('Bash(ls:*)', $merged['permissions']['allow']);
        self::assertArrayHasKey('PreToolUse', $merged['hooks']);

        $this->uninstall($root);

        self::assertSame("# Mon projet\n\nRègles perso.\n", file_get_contents($root . '/CLAUDE.md'));
        self::assertSame("vendor/\n", file_get_contents($root . '/.gitignore'));
        $restored = json_decode((string) file_get_contents($root . '/.claude/settings.json'), true);
        self::assertSame(['Bash(ls:*)'], $restored['permissions']['allow']);
        self::assertArrayNotHasKey('hooks', $restored);
    }

    public function testUninstallKeepsUserFilesMissionsAndCustomisedFiles(): void
    {
        $root = $this->project(['.cursor/rules/mine.mdc' => "mien\n"]);
        $this->install($root);
        (new Agentic($root))->orchestrator()->start('feature', 'Ajouter un panier');
        file_put_contents($root . '/.claude/agents/orchestrator.md', "modifié\n");

        $report = $this->uninstall($root);

        self::assertFileExists($root . '/.cursor/rules/mine.mdc');
        self::assertFileExists($root . '/.claude/agents/orchestrator.md');
        self::assertFileDoesNotExist($root . '/.claude/agents/qa-engineer.md');
        self::assertFileExists($root . '/.agentic/config.json');
        self::assertNotEmpty(glob($root . '/.agentic/missions/*/state.json'));
        self::assertNotEmpty($report->of(Change::KEEP));
        self::assertFileDoesNotExist($root . '/.agentic/manifest.json');
    }

    public function testUninstallDryRunChangesNothing(): void
    {
        $root = $this->project();
        $this->install($root);
        $before = $this->snapshot($root);

        $report = $this->uninstall($root, dry: true);

        self::assertNotEmpty($report->of(Change::REMOVE));
        self::assertSame($before, $this->snapshot($root));
    }

    public function testUpdateAppliesNewTemplateOnUntouchedFileOnly(): void
    {
        $root = $this->project();
        $installer = new Installer((new Agentic($root))->project);
        $installer->sync([GeneratedFile::managed('.claude/a.md', "v1\n"), GeneratedFile::managed('.claude/b.md', "v1\n")], [], ['claude']);
        file_put_contents($root . '/.claude/b.md', "perso\n");

        $report = $installer->sync([GeneratedFile::managed('.claude/a.md', "v2\n"), GeneratedFile::managed('.claude/b.md', "v2\n")], [], ['claude']);

        self::assertSame("v2\n", file_get_contents($root . '/.claude/a.md'));
        self::assertSame("perso\n", file_get_contents($root . '/.claude/b.md'));
        self::assertTrue($report->hasConflicts(), 'modifié par l’utilisateur ET nouveau gabarit : conflit signalé');
    }

    public function testFilesNoLongerGeneratedAreRemovedWhenUntouched(): void
    {
        $root = $this->project();
        $installer = new Installer((new Agentic($root))->project);
        $installer->sync([GeneratedFile::managed('.claude/a.md', "x\n"), GeneratedFile::managed('.claude/b.md', "y\n")], [], ['claude']);
        $installer->sync([GeneratedFile::managed('.claude/a.md', "x\n")], [], ['claude']);

        self::assertFileExists($root . '/.claude/a.md');
        self::assertFileDoesNotExist($root . '/.claude/b.md');
    }

    public function testInvalidExistingSettingsJsonIsNotDestroyed(): void
    {
        $root = $this->project(['.claude/settings.json' => '{ pas du json']);
        $report = $this->install($root, ['claude']);

        self::assertSame('{ pas du json', file_get_contents($root . '/.claude/settings.json'));
        self::assertTrue($report->hasConflicts());
    }

    public function testPurgeStateRemovesAgenticDirectoryOnly(): void
    {
        $root = $this->project(['keep.txt' => 'k']);
        $this->install($root);
        (new Agentic($root))->installer()->purgeState();

        self::assertDirectoryDoesNotExist($root . '/.agentic');
        self::assertFileExists($root . '/keep.txt');
    }

    /** @return array<string, string> */
    private function snapshot(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[$f->getPathname()] = (string) file_get_contents($f->getPathname());
            }
        }
        ksort($out);

        return $out;
    }
}
