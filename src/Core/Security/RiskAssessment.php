<?php

declare(strict_types=1);

namespace AgenticDev\Core\Security;

/**
 * Verdict de SecurityRisk, avec ses raisons : une décision de sécurité doit pouvoir être relue et contestée.
 *
 * - required      : au moins un risque ferme est identifié ;
 * - unknown       : informations insuffisantes ou ambiguës (fichiers indéterminables, mention « éventuelle »…) ;
 * - none_detected : informations suffisantes et aucun risque.
 *
 * `unknown` se traite comme `required` : l'absence d'information n'est jamais une absence de risque.
 */
final class RiskAssessment
{
    public const REQUIRED = 'required';
    public const UNKNOWN = 'unknown';
    public const NONE = 'none_detected';

    /**
     * @param list<string> $reasons raisons du verdict (risques fermes, ou doutes pour `unknown`, ou constat pour `none_detected`)
     * @param list<string> $ignored mentions écartées (exclusion explicite : « hors périmètre », « pas de paiement »…)
     */
    public function __construct(
        public readonly string $level,
        public readonly array $reasons,
        public readonly array $ignored = [],
    ) {
    }

    public function isRequired(): bool
    {
        return $this->level === self::REQUIRED;
    }

    /** Security est à exécuter : risque identifié ou doute. */
    public function demandsSecurity(): bool
    {
        return $this->level !== self::NONE;
    }

    /** @return array{level: string, reasons: list<string>, ignored: list<string>} */
    public function toArray(): array
    {
        return ['level' => $this->level, 'reasons' => $this->reasons, 'ignored' => $this->ignored];
    }
}
