<?php

declare(strict_types=1);

namespace AgenticDev;

use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/** Le projet consommateur : racine, emplacements `.agentic/` et configuration. */
final class Project
{
    public const STATE_DIR = '.agentic';

    public readonly string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("Racine de projet introuvable : {$root}");
        }
        $this->root = rtrim($real, '/');
    }

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->root : Fs::safePath($this->root, $relative);
    }

    public function stateDir(string $relative = ''): string
    {
        return $this->path(self::STATE_DIR . ($relative === '' ? '' : '/' . $relative));
    }

    /** @return array<string, mixed> */
    public static function defaultConfig(): array
    {
        return [
            'schema' => 1,
            'budget' => new \stdClass(),
            'quality' => ['skip' => []],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        $file = $this->stateDir('config.json');
        $data = Json::readFile($file);
        $defaults = self::defaultConfig();
        $defaults['budget'] = [];

        return array_replace_recursive($defaults, $data);
    }

    /** @param array<string, mixed> $config */
    public function saveConfig(array $config): void
    {
        Fs::write($this->stateDir('config.json'), Json::encode($config));
    }

    public function isInstalled(): bool
    {
        return is_file($this->stateDir('manifest.json'));
    }
}
