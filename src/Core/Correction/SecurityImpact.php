<?php

declare(strict_types=1);

namespace AgenticDev\Core\Correction;

use AgenticDev\Core\Approval\ApprovalManager;

/**
 * Décide, de façon déterministe, si des fichiers modifiés pendant une correction obligent à refaire la phase Security.
 * Un chemin est sensible s'il tombe sous une règle de chemins sensibles du projet (politique d'approbation + adaptateurs),
 * sous une catégorie de risque (authentification, autorisation, secrets, paiement, envoi de fichiers…) ou s'il touche
 * la configuration, les routes, les migrations, les dépendances ou l'infrastructure. Dans le doute : sensible.
 */
final class SecurityImpact
{
    private const RISK = '#(auth|login|passw|permission|polic(y|ies)|role|token|payment|paiement|wallet|upload|secret|webhook|oauth|sso|session|middleware|guard|voter|securit|crypt|admin|acl|2fa|otp|kyc|credential|csrf|cors|sanitiz|firewall)#i';
    private const INFRA = '#^(routes/|config/|migrations?/|database/|\.github/|docker|composer\.(json|lock)$|package(-lock)?\.json$|\.env|\.htaccess|nginx|makefile|bootstrap/)#i';

    public function __construct(private readonly ?ApprovalManager $approvals = null)
    {
    }

    /** Motif pour lequel ce chemin est sensible, ou null s'il ne l'est pas. */
    public function reason(string $path): ?string
    {
        $path = (string) preg_replace('#^(\./)+#', '', ltrim(str_replace('\\', '/', $path), '/'));
        if ($path === '' || str_contains($path, '..')) {
            return 'chemin non interprétable';
        }
        $decision = $this->approvals?->classifyPath($path);
        if ($decision !== null) {
            return $decision->reason;
        }
        if (preg_match(self::INFRA, $path) === 1) {
            return "{$path} : configuration, routes, migrations, dépendances ou infrastructure";
        }
        if (preg_match(self::RISK, $path) === 1) {
            return "{$path} : catégorie de risque (authentification, autorisation, secrets, paiement, fichiers…)";
        }

        return null;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> motifs, un par chemin sensible (vide = rien de sensible)
     */
    public function sensitive(array $paths): array
    {
        $reasons = [];
        foreach ($paths as $path) {
            $reason = $this->reason($path);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }
}
