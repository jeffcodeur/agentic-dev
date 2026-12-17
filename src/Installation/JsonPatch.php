<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

/**
 * Fusion réversible d'un fragment dans un JSON partagé (ex. .claude/settings.json).
 * - objets : fusion récursive ; valeurs scalaires existantes jamais écrasées ;
 * - listes : ajout des éléments absents (comparaison structurelle) ; retrait à la désinstallation.
 */
final class JsonPatch
{
    /** Décode en conservant la distinction `{}` / `[]` (objets vides gardés en stdClass). */
    public static function decode(string $json): mixed
    {
        return self::fromObjects(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
    }

    public static function encode(mixed $doc): string
    {
        return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<string|int, mixed> $doc
     * @param array<string|int, mixed> $patch
     *
     * @return array<string|int, mixed>
     */
    public static function merge(array $doc, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (is_int($key)) {
                if (!self::contains($doc, $value)) {
                    $doc[] = $value;
                }
                continue;
            }
            $existing = $doc[$key] ?? null;
            if ($existing instanceof \stdClass) {
                $existing = [];
            }
            if (is_array($value)) {
                $doc[$key] = self::merge(is_array($existing) ? $existing : [], $value);
            } elseif (!array_key_exists($key, $doc)) {
                $doc[$key] = $value;
            }
        }

        return $doc;
    }

    /**
     * Retire ce que `merge` a ajouté ; supprime les conteneurs devenus vides.
     *
     * @param array<string|int, mixed> $doc
     * @param array<string|int, mixed> $patch
     *
     * @return array<string|int, mixed>
     */
    public static function unmerge(array $doc, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (is_int($key)) {
                foreach ($doc as $i => $item) {
                    if (self::same($item, $value)) {
                        unset($doc[$i]);
                    }
                }
                $doc = array_values($doc);
                continue;
            }
            if (!isset($doc[$key]) || !is_array($doc[$key]) || !is_array($value)) {
                continue;
            }
            $doc[$key] = self::unmerge($doc[$key], $value);
            if ($doc[$key] === []) {
                unset($doc[$key]);
            }
        }

        return $doc;
    }

    /** @param array<string|int, mixed> $list */
    private static function contains(array $list, mixed $needle): bool
    {
        foreach ($list as $item) {
            if (self::same($item, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return json_encode($a) === json_encode($b);
    }

    private static function fromObjects(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);

            return $vars === [] ? $value : array_map(self::fromObjects(...), $vars);
        }
        if (is_array($value)) {
            return array_map(self::fromObjects(...), $value);
        }

        return $value;
    }
}
