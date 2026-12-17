<?php

declare(strict_types=1);

namespace AgenticDev\Core\Correction;

use AgenticDev\Core\Approval\ApprovalManager;
use AgenticDev\Core\Security\SecurityRisk;

/**
 * Décide si des fichiers modifiés pendant une correction obligent à refaire la phase Security.
 * Délègue à SecurityRisk, vocabulaire unique du risque (règles de chemins du projet et des adaptateurs,
 * infrastructure, catégories de risque). Dans le doute : sensible.
 */
final class SecurityImpact
{
    private readonly SecurityRisk $risk;

    public function __construct(?ApprovalManager $approvals = null)
    {
        $this->risk = new SecurityRisk($approvals);
    }

    /** Motif pour lequel ce chemin est sensible, ou null s'il ne l'est pas. */
    public function reason(string $path): ?string
    {
        return $this->risk->pathReason($path);
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> motifs, un par chemin sensible (vide = rien de sensible)
     */
    public function sensitive(array $paths): array
    {
        return $this->risk->sensitivePaths($paths);
    }
}
