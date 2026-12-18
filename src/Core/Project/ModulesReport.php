<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

/**
 * Résultat de la validation de MODULES.json.
 *
 * `modules` ne contient que des modules normalisés (valeurs par défaut appliquées, drapeau de sécurité effectif calculé) ;
 * il est exploitable seulement si `ok()`. `order` est un ordre d'exécution compatible avec les dépendances.
 */
final class ModulesReport
{
    /**
     * @param list<string> $errors   bloquantes : le découpage n'est pas valide
     * @param list<string> $warnings informatives : le découpage est valide mais appelle une relecture
     * @param list<array{id: string, title: string, goal: string, depends_on: list<string>, files_scope: list<string>, acceptance_criteria: list<string>, requirements: list<string>, workflow: string, security: array{declared: bool, effective: bool, verdict: string, reasons: list<string>}}> $modules
     * @param list<string> $order
     */
    public function __construct(
        public readonly array $errors,
        public readonly array $warnings = [],
        public readonly array $modules = [],
        public readonly array $order = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }
}
