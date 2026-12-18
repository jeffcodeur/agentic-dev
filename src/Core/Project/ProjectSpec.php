<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

use AgenticDev\Support\Redactor;

/**
 * Cahier des charges validé et nettoyé, prêt à être stocké.
 *
 * Format accepté : Markdown ou texte brut, UTF-8, au plus MAX_BYTES octets. Les secrets probables sont masqués
 * avant tout stockage. PDF et Word sont refusés : les lire exigerait une dépendance.
 */
final class ProjectSpec
{
    public const MAX_BYTES = 512000; // 500 Ko
    public const MIN_WORDS = 50;
    public const EXTENSIONS = ['md', 'markdown', 'txt'];

    private function __construct(
        public readonly string $text,
        public readonly string $source,
        public readonly int $bytes,
        public readonly int $words,
        public readonly int $lines,
        public readonly bool $secretsMasked,
    ) {
    }

    /** @throws \InvalidArgumentException si le fichier est absent, illisible ou hors format */
    public static function fromFile(string $path): self
    {
        if (is_link($path) || !is_file($path)) {
            throw new \InvalidArgumentException("Cahier des charges introuvable (ou lien symbolique refusé) : {$path}");
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Format refusé : seuls ' . implode(', ', array_map(static fn (string $e): string => '.' . $e, self::EXTENSIONS))
                . ' sont acceptés (Markdown ou texte brut). Convertissez le document, ou passez le texte avec --text.');
        }
        $size = @filesize($path);
        if ($size === false) {
            throw new \InvalidArgumentException("Cahier des charges illisible : {$path}");
        }
        self::assertSize($size);
        // Lecture bornée : le fichier a pu grossir entre la vérification et la lecture.
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($raw === false) {
            throw new \InvalidArgumentException("Cahier des charges illisible : {$path}");
        }

        return self::fromText($raw, basename($path));
    }

    /** @throws \InvalidArgumentException */
    public static function fromText(string $raw, string $source = 'texte'): self
    {
        self::assertSize(strlen($raw));
        if (str_contains($raw, "\0")) {
            throw new \InvalidArgumentException('Contenu binaire refusé : le cahier des charges doit être du texte (Markdown ou brut).');
        }
        if (preg_match('//u', $raw) !== 1) {
            throw new \InvalidArgumentException('Encodage refusé : le cahier des charges doit être en UTF-8.');
        }
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $clean));
        if ($clean === '') {
            throw new \InvalidArgumentException('Le cahier des charges est vide.');
        }
        $words = self::countWords($clean);
        if ($words < self::MIN_WORDS) {
            throw new \InvalidArgumentException("Cahier des charges trop court ({$words} mots, minimum " . self::MIN_WORDS . ') : décrivez le besoin, les utilisateurs, les règles et les contraintes.');
        }
        $redacted = Redactor::redact($clean);
        if (trim($redacted) === '') {
            // Un échec de regex (preg_replace → null) ne doit jamais produire un fichier vide en silence.
            throw new \InvalidArgumentException('Masquage des secrets impossible : cahier des charges non stocké.');
        }

        return new self($redacted . "\n", self::cleanSource($source), strlen($redacted) + 1, self::countWords($redacted), substr_count($redacted, "\n") + 1, $redacted !== $clean);
    }

    /** Titre court pour la mission : option explicite, sinon premier titre Markdown, sinon première ligne. */
    public function title(?string $explicit = null): string
    {
        $candidate = trim((string) $explicit);
        if ($candidate === '') {
            foreach (explode("\n", $this->text) as $line) {
                $line = trim((string) preg_replace('/^#{1,6}\s*/', '', trim($line)));
                if ($line !== '') {
                    $candidate = $line;
                    break;
                }
            }
        }

        return 'Projet : ' . mb_substr(trim((string) preg_replace('/\s+/u', ' ', Redactor::redact($candidate))), 0, 120);
    }

    /**
     * Plan déterministe (titres et numéros de ligne) : permet aux agents de lire une section sans relire tout le fichier.
     *
     * @return list<array{level: int, title: string, line: int}>
     */
    public function headings(): array
    {
        $headings = [];
        $fence = false;
        foreach (explode("\n", $this->text) as $i => $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fence = !$fence;
                continue;
            }
            if (!$fence && preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                $headings[] = ['level' => strlen($m[1]), 'title' => mb_substr($m[2], 0, 120), 'line' => $i + 1];
            }
        }

        return $headings;
    }

    private static function assertSize(int $bytes): void
    {
        if ($bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('Cahier des charges trop volumineux (%d Ko, maximum %d Ko) : découpez-le en parties.', intdiv($bytes, 1024), intdiv(self::MAX_BYTES, 1024)));
        }
    }

    private static function countWords(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}]+/u', $text) ?: 0;
    }

    /** Nom de fichier seul : jamais de chemin absolu (il contiendrait le nom de l'utilisateur) ni de secret. */
    private static function cleanSource(string $source): string
    {
        return mb_substr(Redactor::redact(basename(str_replace('\\', '/', $source))), 0, 120);
    }
}
