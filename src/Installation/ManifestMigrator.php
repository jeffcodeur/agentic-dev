<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

use AgenticDev\Version;

/** Met à niveau d'anciens manifestes. Le schéma 1 est le premier : seul un manifeste plus récent est refusé. */
final class ManifestMigrator
{
    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function migrate(array $data): array
    {
        $schema = (int) ($data['schema'] ?? 1);
        if ($schema > Version::MANIFEST_SCHEMA) {
            throw new \RuntimeException(sprintf(
                'Le manifeste est au schéma %d, plus récent que celui géré par ce package (%d). Mettez le package à jour.',
                $schema,
                Version::MANIFEST_SCHEMA,
            ));
        }

        // Futures migrations : $schema 1 → 2, etc., chaînées ici.
        return $data;
    }
}
