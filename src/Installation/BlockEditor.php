<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

/** Édite un bloc balisé dans un fichier partagé sans toucher au reste du contenu. */
final class BlockEditor
{
    /** @return array{0: string, 1: string} */
    public static function markers(string $style): array
    {
        return $style === 'hash'
            ? ['# agentic-dev:begin', '# agentic-dev:end']
            : ['<!-- agentic-dev:begin -->', '<!-- agentic-dev:end -->'];
    }

    public static function extract(string $document, string $style): ?string
    {
        [$begin, $end] = self::markers($style);
        $start = strpos($document, $begin);
        if ($start === false) {
            return null;
        }
        $from = $start + strlen($begin);
        $stop = strpos($document, $end, $from);
        if ($stop === false) {
            return null;
        }

        return trim(substr($document, $from, $stop - $from));
    }

    public static function upsert(string $document, string $body, string $style): string
    {
        [$begin, $end] = self::markers($style);
        $block = $begin . "\n" . trim($body) . "\n" . $end;
        $start = strpos($document, $begin);
        $stop = $start === false ? false : strpos($document, $end, $start);
        if ($start !== false && $stop !== false) {
            return substr($document, 0, $start) . $block . substr($document, $stop + strlen($end));
        }
        $document = rtrim($document);

        return ($document === '' ? '' : $document . "\n\n") . $block . "\n";
    }

    public static function remove(string $document, string $style): string
    {
        [$begin, $end] = self::markers($style);
        $start = strpos($document, $begin);
        $stop = $start === false ? false : strpos($document, $end, $start);
        if ($start === false || $stop === false) {
            return $document;
        }
        $before = rtrim(substr($document, 0, $start));
        $after = ltrim(substr($document, $stop + strlen($end)), "\n");

        return $before === '' ? $after : $before . ($after === '' ? "\n" : "\n\n" . $after);
    }
}
