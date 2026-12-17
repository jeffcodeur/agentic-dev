<?php

declare(strict_types=1);

namespace AgenticDev\Support;

use AgenticDev\Support\Exception\UnsafePathException;

final class Fs
{
    /**
     * Resolve a project-relative path to an absolute one, refusing anything that could leave $root.
     */
    public static function safePath(string $root, string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0")) {
            throw new UnsafePathException('Chemin vide ou invalide.');
        }
        $normalized = str_replace('\\', '/', $relative);
        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:/#', $normalized) === 1) {
            throw new UnsafePathException("Chemin absolu refusé : {$relative}");
        }
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                throw new UnsafePathException("Remontée de répertoire refusée : {$relative}");
            }
        }

        $rootReal = realpath($root);
        if ($rootReal === false) {
            throw new UnsafePathException("Racine du projet introuvable : {$root}");
        }

        $target = $rootReal . '/' . ltrim($normalized, '/');
        $probe = $target;
        while (!file_exists($probe) && !is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        $probeReal = realpath($probe);
        if ($probeReal === false || ($probeReal !== $rootReal && !str_starts_with($probeReal, $rootReal . '/'))) {
            throw new UnsafePathException("Le chemin sort du projet (lien symbolique ?) : {$relative}");
        }
        if (is_link($target)) {
            throw new UnsafePathException("Le chemin cible est un lien symbolique : {$relative}");
        }

        return $target;
    }

    public static function write(string $absolute, string $content): void
    {
        $dir = dirname($absolute);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Impossible de créer {$dir}");
        }
        $tmp = $absolute . '.agentic-tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content) === false) {
            throw new \RuntimeException("Écriture impossible : {$absolute}");
        }
        if (is_file($absolute)) {
            @chmod($tmp, fileperms($absolute) & 0777);
        }
        if (!rename($tmp, $absolute)) {
            @unlink($tmp);
            throw new \RuntimeException("Remplacement impossible : {$absolute}");
        }
    }

    public static function read(string $absolute): ?string
    {
        if (!is_file($absolute)) {
            return null;
        }
        $content = file_get_contents($absolute);

        return $content === false ? null : $content;
    }

    public static function hash(string $content): string
    {
        return hash('sha256', $content);
    }

    public static function removeEmptyDirs(string $root, string $startRelative): void
    {
        $dir = dirname(str_replace('\\', '/', $startRelative));
        $rootReal = realpath($root);
        while ($dir !== '.' && $dir !== '' && $dir !== '/') {
            $abs = $rootReal . '/' . $dir;
            if (!is_dir($abs) || count(scandir($abs) ?: []) > 2) {
                return;
            }
            @rmdir($abs);
            $dir = dirname($dir);
        }
    }
}
