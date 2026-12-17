<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

use AgenticDev\Integrations\GeneratedFile;
use AgenticDev\Project;
use AgenticDev\Support\Fs;
use AgenticDev\Version;

/**
 * Installation, mise à jour et désinstallation sûres.
 * Règle d'or : un fichier modifié par l'utilisateur n'est jamais écrasé ni supprimé en silence.
 */
final class Installer
{
    public function __construct(private readonly Project $project)
    {
    }

    /**
     * Installe ou met à jour. Idempotent : relancer sans changement ne produit que des « unchanged ».
     *
     * @param list<GeneratedFile> $files
     * @param list<string>        $adapters
     * @param list<string>        $integrations
     */
    public function sync(array $files, array $adapters, array $integrations, bool $dryRun = false, bool $force = false): Report
    {
        $report = new Report($dryRun);
        $manifest = Manifest::load($this->project);
        $backupDir = '.agentic/backups/' . date('Ymd-His');
        $seen = [];

        foreach ($files as $file) {
            $seen[$file->path] = true;
            $entry = match ($file->mode) {
                GeneratedFile::MANAGED => $this->syncManaged($file, $manifest->files[$file->path] ?? null, $report, $backupDir, $force),
                GeneratedFile::BLOCK => $this->syncBlock($file, $manifest->files[$file->path] ?? null, $report, $backupDir, $force),
                GeneratedFile::JSON => $this->syncJson($file, $manifest->files[$file->path] ?? null, $report, $backupDir),
                GeneratedFile::SEED => $this->syncSeed($file, $report),
                default => throw new \LogicException("Mode inconnu : {$file->mode}"),
            };
            if ($entry !== []) {
                $manifest->files[$file->path] = $entry;
            }
        }

        // Fichiers suivis qui ne sont plus générés (agent retiré, intégration désactivée).
        foreach ($manifest->files as $path => $entry) {
            if (!isset($seen[$path])) {
                $this->removeEntry($path, $entry, $report, $backupDir, $force);
                unset($manifest->files[$path]);
            }
        }

        if (!$dryRun) {
            $manifest->adapters = $adapters;
            $manifest->integrations = $integrations;
            $manifest->version = Version::CURRENT;
            $manifest->templates = Version::TEMPLATES;
            $manifest->save($this->project);
        }

        return $report;
    }

    /** Retire ce que le package a installé ; les fichiers modifiés et les données utilisateur sont conservés. */
    public function uninstall(bool $dryRun = false, bool $force = false): Report
    {
        $report = new Report($dryRun);
        $manifest = Manifest::load($this->project);
        $backupDir = '.agentic/backups/' . date('Ymd-His');
        foreach ($manifest->files as $path => $entry) {
            $this->removeEntry($path, $entry, $report, $backupDir, $force);
        }
        if (!$dryRun) {
            $file = $this->project->stateDir('manifest.json');
            if (is_file($file)) {
                unlink($file);
            }
        }

        return $report;
    }

    /** Supprime tout `.agentic/` (missions, journaux, sauvegardes). Destructif : l'appelant doit avoir obtenu une confirmation. */
    public function purgeState(): void
    {
        $dir = $this->project->stateDir();
        $real = realpath($dir);
        $root = realpath($this->project->root);
        if ($real === false || $root === false || is_link($dir) || !str_starts_with($real, $root . '/')) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($real);
    }

    /**
     * @param array<string, mixed>|null $m
     *
     * @return array<string, mixed>
     */
    private function syncManaged(GeneratedFile $f, ?array $m, Report $r, string $backupDir, bool $force): array
    {
        $abs = Fs::safePath($this->project->root, $f->path);
        $disk = Fs::read($abs);
        $h = Fs::hash($f->content);
        $entry = ['mode' => GeneratedFile::MANAGED, 'hash' => $h, 'template_version' => Version::TEMPLATES];

        if ($disk === null) {
            $r->add(new Change($f->path, $f->mode, Change::CREATE));
            $this->write($abs, $f->content, $r->dryRun);

            return $entry;
        }
        $dh = Fs::hash($disk);
        if ($dh === $h) {
            $r->add(new Change($f->path, $f->mode, Change::UNCHANGED));

            return $entry;
        }
        if ($m !== null && ($m['hash'] ?? null) === $dh) {
            $r->add(new Change($f->path, $f->mode, Change::UPDATE, 'nouvelle version du modèle'));
            $this->write($abs, $f->content, $r->dryRun);

            return $entry;
        }
        if ($m !== null && ($m['hash'] ?? null) === $h) {
            return $this->unresolved($f, $m, $r, $backupDir, $force, Change::KEEP, 'modifié localement (conservé)', function () use ($abs, $f, $r): void {
                $this->write($abs, $f->content, $r->dryRun);
            }, $entry);
        }

        return $this->unresolved($f, $m, $r, $backupDir, $force, Change::CONFLICT, $m === null ? 'fichier existant non géré par Agentic Dev' : 'modifié localement ET modèle mis à jour', function () use ($abs, $f, $r): void {
            $this->write($abs, $f->content, $r->dryRun);
        }, $entry);
    }

    /**
     * @param array<string, mixed>|null $m
     *
     * @return array<string, mixed>
     */
    private function syncBlock(GeneratedFile $f, ?array $m, Report $r, string $backupDir, bool $force): array
    {
        $abs = Fs::safePath($this->project->root, $f->path);
        $style = (string) ($f->patch['style'] ?? 'html');
        $body = trim($f->content);
        $h = Fs::hash($body);
        $disk = Fs::read($abs);
        $created = $disk === null ? true : (bool) ($m['created'] ?? false);
        $entry = ['mode' => GeneratedFile::BLOCK, 'hash' => $h, 'style' => $style, 'template_version' => Version::TEMPLATES, 'created' => $created];

        if ($disk === null) {
            $r->add(new Change($f->path, $f->mode, Change::CREATE));
            $this->write($abs, BlockEditor::upsert('', $body, $style), $r->dryRun);

            return $entry;
        }
        $current = BlockEditor::extract($disk, $style);
        $apply = function () use ($abs, $disk, $body, $style, $r, $f, $backupDir): void {
            $this->backup($f->path, $r, $backupDir);
            $this->write($abs, BlockEditor::upsert($disk, $body, $style), $r->dryRun);
        };
        if ($current === null) {
            $r->add(new Change($f->path, $f->mode, Change::UPDATE, 'bloc ajouté, contenu existant préservé'));
            $apply();

            return $entry;
        }
        $ch = Fs::hash($current);
        if ($ch === $h) {
            $r->add(new Change($f->path, $f->mode, Change::UNCHANGED));

            return $entry;
        }
        if ($m !== null && ($m['hash'] ?? null) === $ch) {
            $r->add(new Change($f->path, $f->mode, Change::UPDATE, 'bloc mis à jour'));
            $apply();

            return $entry;
        }
        if ($m !== null && ($m['hash'] ?? null) === $h) {
            return $this->resolveBlock($f, $m, $r, $force, Change::KEEP, 'bloc modifié localement (conservé)', $apply, $entry);
        }

        return $this->resolveBlock($f, $m, $r, $force, Change::CONFLICT, 'bloc modifié localement ET modèle mis à jour', $apply, $entry);
    }

    /**
     * @param array<string, mixed>|null $m
     * @param array<string, mixed>      $entry
     *
     * @return array<string, mixed>
     */
    private function resolveBlock(GeneratedFile $f, ?array $m, Report $r, bool $force, string $action, string $detail, callable $apply, array $entry): array
    {
        if ($force) {
            $r->add(new Change($f->path, $f->mode, Change::OVERWRITE, $detail . ' → écrasé (--force, sauvegardé)'));
            $apply();

            return $entry;
        }
        $r->add(new Change($f->path, $f->mode, $action, $detail));

        return $m ?? [];
    }

    /**
     * @param array<string, mixed>|null $m
     *
     * @return array<string, mixed>
     */
    private function syncJson(GeneratedFile $f, ?array $m, Report $r, string $backupDir): array
    {
        $abs = Fs::safePath($this->project->root, $f->path);
        $patch = (array) $f->patch;
        $disk = Fs::read($abs);
        $entry = ['mode' => GeneratedFile::JSON, 'patch' => $patch, 'template_version' => Version::TEMPLATES, 'created' => $disk === null ? true : (bool) ($m['created'] ?? false)];

        if ($disk === null || trim($disk) === '') {
            $r->add(new Change($f->path, $f->mode, Change::CREATE));
            $this->write($abs, JsonPatch::encode(JsonPatch::merge([], $patch)), $r->dryRun);

            return $entry;
        }
        try {
            $doc = JsonPatch::decode($disk);
        } catch (\JsonException) {
            $r->add(new Change($f->path, $f->mode, Change::CONFLICT, 'JSON invalide : fusion impossible, fichier intact'));

            return $m ?? [];
        }
        $doc = is_array($doc) ? $doc : [];
        $before = JsonPatch::encode($doc);
        if (isset($m['patch']) && is_array($m['patch']) && $m['patch'] !== $patch) {
            $doc = JsonPatch::unmerge($doc, $m['patch']);
        }
        $merged = JsonPatch::merge($doc, $patch);
        if (JsonPatch::encode($merged) === $before) {
            $r->add(new Change($f->path, $f->mode, Change::UNCHANGED));

            return $entry;
        }
        $r->add(new Change($f->path, $f->mode, Change::UPDATE, 'fusion idempotente, clés existantes préservées'));
        $this->backup($f->path, $r, $backupDir);
        $this->write($abs, JsonPatch::encode($merged), $r->dryRun);

        return $entry;
    }

    /** @return array<string, mixed> */
    private function syncSeed(GeneratedFile $f, Report $r): array
    {
        $abs = Fs::safePath($this->project->root, $f->path);
        if (is_file($abs)) {
            $r->add(new Change($f->path, $f->mode, Change::UNCHANGED, 'configuration utilisateur, jamais écrasée'));
        } else {
            $r->add(new Change($f->path, $f->mode, Change::CREATE));
            $this->write($abs, $f->content, $r->dryRun);
        }

        return ['mode' => GeneratedFile::SEED, 'template_version' => Version::TEMPLATES];
    }

    /**
     * @param array<string, mixed>|null $m
     * @param array<string, mixed>      $entry
     *
     * @return array<string, mixed>
     */
    private function unresolved(GeneratedFile $f, ?array $m, Report $r, string $backupDir, bool $force, string $action, string $detail, callable $overwrite, array $entry): array
    {
        if ($force) {
            $r->add(new Change($f->path, $f->mode, Change::OVERWRITE, $detail . ' → écrasé (--force, sauvegardé)'));
            $this->backup($f->path, $r, $backupDir);
            $overwrite();

            return $entry;
        }
        $r->add(new Change($f->path, $f->mode, $action, $detail));

        return $m ?? [];
    }

    /** @param array<string, mixed> $entry */
    private function removeEntry(string $path, array $entry, Report $r, string $backupDir, bool $force): void
    {
        $mode = (string) ($entry['mode'] ?? GeneratedFile::MANAGED);
        $abs = Fs::safePath($this->project->root, $path);
        $disk = Fs::read($abs);
        if ($mode === GeneratedFile::SEED) {
            $r->add(new Change($path, $mode, Change::KEEP, 'configuration utilisateur conservée'));

            return;
        }
        if ($disk === null) {
            return;
        }

        if ($mode === GeneratedFile::MANAGED) {
            if (Fs::hash($disk) !== ($entry['hash'] ?? '') && !$force) {
                $r->add(new Change($path, $mode, Change::KEEP, 'modifié localement (conservé)'));

                return;
            }
            $this->backupIf(Fs::hash($disk) !== ($entry['hash'] ?? ''), $path, $r, $backupDir);
            $r->add(new Change($path, $mode, Change::REMOVE));
            if (!$r->dryRun) {
                unlink($abs);
                Fs::removeEmptyDirs($this->project->root, $path);
            }

            return;
        }

        if ($mode === GeneratedFile::BLOCK) {
            $style = (string) ($entry['style'] ?? 'html');
            $current = BlockEditor::extract($disk, $style);
            if ($current === null) {
                return;
            }
            if (Fs::hash($current) !== ($entry['hash'] ?? '') && !$force) {
                $r->add(new Change($path, $mode, Change::KEEP, 'bloc modifié localement (conservé)'));

                return;
            }
            $this->backupIf(Fs::hash($current) !== ($entry['hash'] ?? ''), $path, $r, $backupDir);
            $rest = BlockEditor::remove($disk, $style);
            $r->add(new Change($path, $mode, Change::REMOVE, 'bloc retiré, reste du fichier préservé'));
            $this->finishShared($abs, $path, $rest, (bool) ($entry['created'] ?? false), $r);

            return;
        }

        if ($mode === GeneratedFile::JSON) {
            try {
                $doc = JsonPatch::decode($disk);
            } catch (\JsonException) {
                $r->add(new Change($path, $mode, Change::KEEP, 'JSON invalide : fichier intact'));

                return;
            }
            $rest = JsonPatch::unmerge(is_array($doc) ? $doc : [], (array) ($entry['patch'] ?? []));
            $this->backup($path, $r, $backupDir);
            $r->add(new Change($path, $mode, Change::REMOVE, 'entrées Agentic Dev retirées, clés utilisateur préservées'));
            $this->finishShared($abs, $path, $rest === [] ? '' : JsonPatch::encode($rest), (bool) ($entry['created'] ?? false), $r);
        }
    }

    private function finishShared(string $abs, string $path, string $content, bool $created, Report $r): void
    {
        if ($r->dryRun) {
            return;
        }
        if ($created && trim($content) === '') {
            unlink($abs);
            Fs::removeEmptyDirs($this->project->root, $path);

            return;
        }
        Fs::write($abs, $content);
    }

    private function backupIf(bool $condition, string $path, Report $r, string $backupDir): void
    {
        if ($condition) {
            $this->backup($path, $r, $backupDir);
        }
    }

    /** Copie le fichier existant dans `.agentic/backups/<horodatage>/` avant toute modification. */
    private function backup(string $path, Report $r, string $backupDir): void
    {
        $abs = Fs::safePath($this->project->root, $path);
        $content = Fs::read($abs);
        if ($content === null) {
            return;
        }
        $target = $backupDir . '/' . $path;
        $r->backups[] = $target;
        if (!$r->dryRun) {
            Fs::write(Fs::safePath($this->project->root, $target), $content);
        }
    }

    private function write(string $abs, string $content, bool $dryRun): void
    {
        if (!$dryRun) {
            Fs::write($abs, $content);
        }
    }
}
