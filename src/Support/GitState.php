<?php

declare(strict_types=1);

namespace AgenticDev\Support;

use Symfony\Component\Process\Process;

/**
 * Lecture seule de l'état Git du projet (jamais d'écriture, jamais de réseau).
 * L'empreinte sert à savoir si le code a changé depuis un contrôle qualité ; `.agentic/` est exclu
 * pour que les rapports de mission n'invalident pas les preuves.
 */
class GitState
{
    private const MAX_HASHED_BYTES = 5_000_000;

    public function __construct(private readonly string $root)
    {
    }

    public function isRepository(): bool
    {
        return $this->git(['rev-parse', '--is-inside-work-tree']) === 'true';
    }

    /** Commit courant, ou null (pas de dépôt, ou dépôt sans commit). */
    public function head(): ?string
    {
        $head = $this->git(['rev-parse', '--verify', '--quiet', 'HEAD']);

        return $head === null || $head === '' ? null : $head;
    }

    public function isDirty(): bool
    {
        return $this->changes() !== [];
    }

    /**
     * Empreinte du code : commit courant + état et contenu des fichiers modifiés ou non suivis.
     * Null hors dépôt Git. Limite : un fichier ignoré par Git n'est pas pris en compte.
     */
    public function fingerprint(): ?string
    {
        if (!$this->isRepository()) {
            return null;
        }
        $parts = [$this->head() ?? 'no-commit'];
        foreach ($this->changes() as $status => $path) {
            $abs = rtrim($this->root, '/') . '/' . $path;
            $content = is_file($abs) && !is_link($abs) && (int) filesize($abs) <= self::MAX_HASHED_BYTES ? (string) sha1_file($abs) : '-';
            $parts[] = $status . ' ' . $path . ' ' . $content;
        }
        sort($parts);

        return sha1(implode("\n", $parts));
    }

    /** @return array<string, string> "XY chemin" => chemin, hors `.agentic/` */
    private function changes(): array
    {
        $raw = $this->git(['status', '--porcelain=v1', '-z', '-uall', '--', '.', ':(exclude).agentic'], false);
        if ($raw === null || $raw === '') {
            return [];
        }
        $entries = explode("\0", rtrim($raw, "\0"));
        $changes = [];
        for ($i = 0; $i < count($entries); ++$i) {
            $entry = $entries[$i];
            if (strlen($entry) < 4) {
                continue;
            }
            $xy = substr($entry, 0, 2);
            $path = substr($entry, 3);
            if ($xy[0] === 'R' || $xy[0] === 'C' || $xy[1] === 'R' || $xy[1] === 'C') {
                ++$i; // l'entrée suivante est l'ancien chemin
            }
            $changes[$xy . ' ' . $path] = $path;
        }

        return $changes;
    }

    /** @param list<string> $args */
    private function git(array $args, bool $trim = true): ?string
    {
        try {
            $process = new Process(['git', '-C', $this->root, ...$args], null, null, null, 30);
            $process->run();
        } catch (\Throwable) {
            return null;
        }
        if (!$process->isSuccessful()) {
            return null;
        }

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }
}
