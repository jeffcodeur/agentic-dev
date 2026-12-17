<?php

declare(strict_types=1);

namespace AgenticDev;

final class Version
{
    public const PACKAGE = 'agentic-dev';

    /** Version du package (suit CHANGELOG.md). */
    public const CURRENT = '1.0.0';

    /** Version du format des templates publiés ; à incrémenter si les fichiers générés changent de structure. */
    public const TEMPLATES = '1';

    /** Version du schéma de .agentic/manifest.json. */
    public const MANIFEST_SCHEMA = 1;
}
