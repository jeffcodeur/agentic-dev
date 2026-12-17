<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Integration;

use AgenticDev\Console\ApplicationFactory;
use AgenticDev\Tests\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class CliTest extends TestCase
{
    /** @param list<string> $args */
    private function cli(string $root, array $args): CliResult
    {
        $app = ApplicationFactory::standalone($root);
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $input = new ArgvInput(array_merge(['agentic'], $args, ['--project=' . $root]));
        $input->setInteractive(false);
        $code = $app->run($input, $output);

        return new CliResult($code, $output->fetch());
    }

    public function testAllDocumentedCommandsExistWithBothNames(): void
    {
        $app = ApplicationFactory::standalone($this->project());
        foreach (['install', 'doctor', 'feature', 'audit', 'status', 'resume', 'update', 'uninstall', 'config'] as $name) {
            self::assertTrue($app->has($name), $name);
            self::assertTrue($app->has('agentic:' . $name), 'alias agentic:' . $name);
        }
    }

    public function testLaravelPrefixNamesCommandsForArtisan(): void
    {
        foreach (ApplicationFactory::commands(static fn (): string => '.', 'agentic:') as $c) {
            self::assertStringStartsWith('agentic:', (string) $c->getName());
        }
    }

    public function testInstallRequiresIntegrationWhenNoneDetectedNonInteractive(): void
    {
        $t = $this->cli($this->project(), ['install']);
        self::assertSame(1, $t->code);
        self::assertStringContainsString('Aucune intégration détectée', $t->out);
    }

    public function testInstallDetectsClaudeFolderAndWorksOnSymfony(): void
    {
        $root = $this->project(['.claude/.keep' => ''], 'symfony');
        $t = $this->cli($root, ['install']);
        self::assertSame(0, $t->code, $t->out);
        self::assertStringContainsString('symfony', $t->out);
        self::assertFileExists($root . '/.claude/agents/orchestrator.md');
    }

    public function testFullFeatureMissionLifecycle(): void
    {
        $root = $this->project(kind: 'laravel');
        self::assertSame(0, $this->cli($root, ['install', '-i', 'claude', '-i', 'cursor'])->code);

        $t = $this->cli($root, ['feature', 'Ajouter un panier']);
        self::assertSame(0, $t->code, $t->out);
        $missions = glob($root . '/.agentic/missions/*', GLOB_ONLYDIR) ?: [];
        self::assertCount(1, $missions);
        self::assertFileExists($missions[0] . '/brief.md');
        self::assertFileExists($missions[0] . '/tasks.json');
        $id = basename($missions[0]);

        $status = $this->cli($root, ['status', '--json']);
        $data = json_decode($status->out, true);
        self::assertIsArray($data);

        $resume = $this->cli($root, ['resume', $id]);
        self::assertSame(0, $resume->code, $resume->out);
        self::assertStringContainsString('business-analyst', $resume->out);
    }

    public function testTaskReportRequiresSummary(): void
    {
        $root = $this->project();
        $this->cli($root, ['install', '-i', 'claude']);
        $this->cli($root, ['feature', 'X feature']);
        $id = basename((glob($root . '/.agentic/missions/*', GLOB_ONLYDIR) ?: [''])[0]);
        $tasks = json_decode((string) file_get_contents($root . "/.agentic/missions/$id/tasks.json"), true);
        $taskId = (string) $tasks['tasks'][0]['id'];

        $noSummary = $this->cli($root, ['task', $id, $taskId, '--status=done']);
        self::assertSame(1, $noSummary->code);
        self::assertStringContainsString('summary', strtolower($noSummary->out));

        $ok = $this->cli($root, ['task', $id, $taskId, '--status=done', '--summary=Analyse terminée']);
        self::assertSame(0, $ok->code, $ok->out);
        $after = json_decode((string) file_get_contents($root . "/.agentic/missions/$id/tasks.json"), true);
        self::assertSame('done', $after['tasks'][0]['status']);
    }

    public function testLightModeNeedsJustification(): void
    {
        $t = $this->cli($this->project(), ['feature', 'Petit correctif', '--light']);
        self::assertSame(1, $t->code);
    }

    public function testConfigRefusesSecretKeys(): void
    {
        $root = $this->project();
        $t = $this->cli($root, ['config', 'set', 'api_key', 'sk-xxx']);
        self::assertSame(1, $t->code);
        self::assertFileDoesNotExist($root . '/.agentic/config.json');
    }

    public function testUninstallDryRunThenReal(): void
    {
        $root = $this->project();
        $this->cli($root, ['install', '-i', 'claude']);
        $dry = $this->cli($root, ['uninstall', '--dry-run']);
        self::assertSame(0, $dry->code);
        self::assertFileExists($root . '/.claude/agents/orchestrator.md');
        $this->cli($root, ['uninstall']);
        self::assertFileDoesNotExist($root . '/.claude/agents/orchestrator.md');
    }

    public function testDoctorRuns(): void
    {
        $root = $this->project(kind: 'laravel');
        $t = $this->cli($root, ['doctor']);
        self::assertStringContainsString('PHP', $t->out);
    }
}

final class CliResult
{
    public function __construct(public readonly int $code, public readonly string $out)
    {
    }
}
