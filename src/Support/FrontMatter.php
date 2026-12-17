<?php

declare(strict_types=1);

namespace AgenticDev\Support;

/**
 * Minimal front matter parser: `key: value`, `key: [a, b]`, booleans and integers.
 * Deliberately tiny so the Core has no YAML dependency.
 */
final class FrontMatter
{
    /** @return array{0: array<string, mixed>, 1: string} */
    public static function parse(string $document): array
    {
        $document = str_replace("\r\n", "\n", $document);
        if (!str_starts_with($document, "---\n")) {
            return [[], $document];
        }
        $end = strpos($document, "\n---\n", 4);
        if ($end === false) {
            return [[], $document];
        }
        $meta = [];
        foreach (explode("\n", substr($document, 4, $end - 4)) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $meta[trim(substr($line, 0, $colon))] = self::value(trim(substr($line, $colon + 1)));
        }

        return [$meta, ltrim(substr($document, $end + 5), "\n")];
    }

    /** @param array<string, mixed> $meta */
    public static function render(array $meta, string $body): string
    {
        $lines = ['---'];
        foreach ($meta as $key => $value) {
            $lines[] = $key . ': ' . self::scalar($value);
        }
        $lines[] = '---';

        return implode("\n", $lines) . "\n" . ltrim($body, "\n");
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map(static fn ($v) => (string) $v, $value)) . ']';
        }

        return str_replace("\n", ' ', (string) $value);
    }

    private static function value(string $raw): mixed
    {
        if ($raw === 'true' || $raw === 'false') {
            return $raw === 'true';
        }
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }
        if (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
            $inner = trim(substr($raw, 1, -1));

            return $inner === '' ? [] : array_map('trim', explode(',', $inner));
        }

        return trim($raw, "\"'");
    }
}
