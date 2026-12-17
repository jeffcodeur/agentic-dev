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
    private const MAX_SNAPSHOT_FILES = 2000;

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

    /**
     * Instantané des fichiers modifiés (chemin => état + contenu haché), pour savoir plus tard QUELS fichiers ont changé.
     * Null hors dépôt Git ou si l'arbre est trop sale pour être mémorisé (l'appelant doit alors rester prudent).
     *
     * @return array{head: ?string, files: array<string, string>}|null
     */
    public function snapshot(): ?array
    {
        if (!$this->isRepository()) {
            return null;
        }
        $files = [];
        foreach ($this->changes() as $status => $path) {
            $abs = rtrim($this->root, '/') . '/' . $path;
            $content = match (true) {
                !is_file($abs) || is_link($abs) => '-',
                (int) filesize($abs) <= self::MAX_HASHED_BYTES => (string) sha1_file($abs),
                default => 'big:' . filesize($abs) . ':' . filemtime($abs), // trop gros pour être haché : taille et date évitent un faux « inchangé »
            };
            $files[$path] = $status . ' ' . $content;
        }
        if (count($files) > self::MAX_SNAPSHOT_FILES) {
            return null;
        }

        return ['head' => $this->head(), 'files' => $files];
    }

    /**
     * Fichiers modifiés depuis un instantané (commits compris). Null = indéterminable : l'appelant doit rester prudent.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return list<string>|null
     */
    public function changedSince(array $snapshot): ?array
    {
        $before = $snapshot['files'] ?? null;
        $now = $this->snapshot();
        if (!is_array($before) || $now === null || !array_key_exists('head', $snapshot)) {
            return null;
        }
        $changed = [];
        foreach (array_unique([...array_keys($before), ...array_keys($now['files'])]) as $path) {
            if (($before[$path] ?? null) !== ($now['files'][$path] ?? null)) {
                $changed[] = (string) $path;
            }
        }
        if (($snapshot['head'] ?? null) !== $now['head']) {
            if (!is_string($snapshot['head'] ?? null) || $now['head'] === null) {
                return null;
            }
            $diff = $this->git(['diff', '--name-only', '-z', $snapshot['head'], $now['head'], '--', '.', ':(exclude).agentic'], false);
            if ($diff === null) {
                return null;
            }
            array_push($changed, ...array_filter(explode("\0", $diff), static fn (string $p): bool => $p !== ''));
        }
        $changed = array_values(array_unique($changed));
        sort($changed);

        return $changed;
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
