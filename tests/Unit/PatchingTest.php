<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Installation\BlockEditor;
use AgenticDev\Installation\JsonPatch;
use AgenticDev\Installation\ManifestMigrator;
use AgenticDev\Tests\TestCase;

final class PatchingTest extends TestCase
{
    public function testMergeUnionsListsKeepsScalarsAndEmptyObjects(): void
    {
        $doc = JsonPatch::decode('{"permissions":{"allow":["A"],"deny":["X"]},"env":{},"model":"opus"}');
        $merged = JsonPatch::merge($doc, ['permissions' => ['deny' => ['X', 'Y']], 'model' => 'sonnet']);

        self::assertSame(['A'], $merged['permissions']['allow']);
        self::assertSame(['X', 'Y'], $merged['permissions']['deny']);
        self::assertSame('opus', $merged['model'], 'un scalaire utilisateur n’est jamais écrasé');
        self::assertStringContainsString('"env": {}', JsonPatch::encode($merged));
    }

    public function testUnmergeRemovesOnlyPatchEntries(): void
    {
        $patch = ['permissions' => ['deny' => ['Y']], 'hooks' => ['PreToolUse' => [['matcher' => 'Bash']]]];
        $doc = JsonPatch::merge(JsonPatch::decode('{"permissions":{"deny":["X"]}}'), $patch);
        $back = JsonPatch::unmerge($doc, $patch);

        self::assertSame(['X'], $back['permissions']['deny']);
        self::assertArrayNotHasKey('hooks', $back);
    }

    public function testBlockUpsertIsIdempotentAndRemovable(): void
    {
        $doc = "# Titre\n\ntexte perso\n";
        $once = BlockEditor::upsert($doc, "règle\n", 'html');
        $twice = BlockEditor::upsert($once, "règle\n", 'html');

        self::assertSame($once, $twice);
        self::assertSame('règle', trim((string) BlockEditor::extract($once, 'html')));
        self::assertSame($doc, BlockEditor::remove($once, 'html'));
    }

    public function testBlockUpsertReplacesPreviousBody(): void
    {
        $v1 = BlockEditor::upsert("a\n", "v1\n", 'hash');
        $v2 = BlockEditor::upsert($v1, "v2\n", 'hash');

        self::assertStringNotContainsString('v1', $v2);
        self::assertStringContainsString('v2', $v2);
        self::assertSame(1, substr_count($v2, 'agentic-dev:begin'));
    }

    public function testManifestFromTheFutureIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        ManifestMigrator::migrate(['schema' => 999]);
    }

    public function testCurrentManifestPassesThrough(): void
    {
        self::assertSame(['schema' => 1, 'x' => 1], ManifestMigrator::migrate(['schema' => 1, 'x' => 1]));
    }
}
