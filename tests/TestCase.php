<?php

declare(strict_types=1);

namespace AgenticDev\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    /** Crée un projet temporaire. $files : chemin relatif => contenu. */
    protected function project(array $files = [], string $kind = 'generic'): string
    {
        $dir = sys_get_temp_dir() . '/agentic-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0775, true);
        $this->tmpDirs[] = $dir;
        $root = realpath($dir);
        $presets = [
            'generic' => ['composer.json' => '{"name":"acme/app","require":{"php":"^8.2"}}'],
            'laravel' => ['composer.json' => '{"name":"acme/shop","require":{"php":"^8.2","laravel/framework":"^11.0"}}', 'artisan' => "#!/usr/bin/env php\n", 'bootstrap/app.php' => '<?php'],
            'symfony' => ['composer.json' => '{"name":"acme/sf","require":{"php":"^8.2","symfony/framework-bundle":"^7.0"}}', 'bin/console' => '<?php', 'symfony.lock' => '{}'],
            'empty' => [],
        ];
        foreach (array_merge($presets[$kind], $files) as $path => $content) {
            $abs = $root . '/' . $path;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0775, true);
            }
            file_put_contents($abs, $content);
        }

        return $root;
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->rrmdir($dir);
        }
        $this->tmpDirs = [];
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir)) {
            unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) && !is_link($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
