<?php

declare(strict_types=1);

namespace AgenticDev\Support;

/**
 * Masque les secrets probables avant qu'un texte libre (résumé de tâche, décision) ne soit écrit dans `.agentic/`.
 * Heuristique : elle réduit le risque, elle ne le supprime pas.
 */
final class Redactor
{
    public const MASK = '[SECRET MASQUÉ]';

    /** @var list<string> */
    private const TOKEN_PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/su',
        '/\bsk-[A-Za-z0-9_\-]{16,}/',
        '/\b(?:ghp|gho|ghs|ghu|ghr)_[A-Za-z0-9]{20,}/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,}/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bxox[abprs]-[A-Za-z0-9\-]{10,}/',
        '/\bBearer\s+[A-Za-z0-9._\-]{16,}/i',
    ];

    /** Paire clé=valeur sensible : on garde la clé, on masque la valeur. */
    private const ASSIGNMENT = '/\b((?:[A-Za-z0-9_\-]*(?:password|passwd|secret|token|api[_\-]?key|credential)[A-Za-z0-9_\-]*)\s*[=:]\s*)(?:"[^"\n]*"|\'[^\'\n]*\'|[^\s,;]+)/i';

    public static function redact(string $text): string
    {
        foreach (self::TOKEN_PATTERNS as $pattern) {
            $text = (string) preg_replace($pattern, self::MASK, $text);
        }

        return (string) preg_replace(self::ASSIGNMENT, '$1' . self::MASK, $text);
    }

    public static function containsSecret(string $text): bool
    {
        return self::redact($text) !== $text;
    }
}
