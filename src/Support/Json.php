<?php

declare(strict_types=1);

namespace AgenticDev\Support;

final class Json
{
    /** @return array<string, mixed> */
    public static function decode(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /** @param array<mixed> $data */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, mixed> */
    public static function readFile(string $path): array
    {
        $raw = Fs::read($path);
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return self::decode($raw);
    }
}
