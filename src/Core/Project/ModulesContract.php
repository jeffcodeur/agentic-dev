<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

/**
 * Contrat de MODULES.json tel qu'il est donné aux agents (dans le brief d'une mission de projet, donc lu par les seules missions de projet).
 * L'exemple est un tableau PHP réellement soumis au validateur dans les tests : il ne peut pas diverger du code.
 */
final class ModulesContract
{
    /** @return array<string, mixed> */
    public static function example(): array
    {
        return ['schema' => ModulesValidator::SCHEMA, 'modules' => [
            [
                'id' => 'catalog',
                'title' => 'Catalogue produits',
                'goal' => 'Gérer les produits, leurs prix et leur disponibilité.',
                'depends_on' => [],
                'files_scope' => ['src/Catalog/**', 'templates/catalog/**'],
                'acceptance_criteria' => ['Un produit sans prix est refusé avec une erreur de validation.'],
                'requirements' => ['REQ-001'],
                'security_sensitive' => false,
            ],
            [
                'id' => 'accounts',
                'title' => 'Comptes clients',
                'goal' => 'Inscription, connexion et gestion du profil des clients.',
                'depends_on' => ['catalog'],
                'files_scope' => ['src/Account/**'],
                'acceptance_criteria' => ['Un mot de passe est stocké haché et jamais journalisé.'],
                'requirements' => ['REQ-002'],
                'security_sensitive' => true,
            ],
        ]];
    }

    public static function briefSection(): string
    {
        $json = json_encode(self::example(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n", [
            '## Contrat de MODULES.json (phase `modules`)',
            '',
            'Livrer dans `artifacts/` : `MODULES.md` (relecture humaine, chaque id de module y figure) et `MODULES.json` (validé par le code, schéma ' . ModulesValidator::SCHEMA . ') :',
            '',
            '```json',
            (string) $json,
            '```',
            '',
            '- `id` : `^[a-z][a-z0-9-]{1,40}$`, unique. `title` 3–120 caractères, `goal` 10–500.',
            '- `depends_on` (facultatif) : ids de modules ; ni auto-dépendance ni cycle. Un module n\'est développé qu\'après ses dépendances.',
            '- `files_scope` : 1 à 20 zones relatives ancrées dans un dossier (ni `..`, ni chemin absolu, ni joker en premier segment). Deux modules sans lien de dépendance ne partagent aucun fichier : déclarer une dépendance ou redécouper.',
            '- `acceptance_criteria` : 1 à 20, vérifiables, ' . ModulesValidator::MIN_CRITERION . ' à 300 caractères, sans doublon.',
            '- `requirements` : au moins un REQ du PRD. **Tous** les REQ du PRD sont couverts ; aucun REQ inconnu.',
            '- `security_sensitive` : obligatoire et explicite. `true` pour authentification, droits, paiement, données personnelles, secrets. Le code peut le durcir, jamais l\'assouplir : dans le doute, `true`.',
            '- `workflow` (facultatif, défaut `feature`). Au plus ' . ModulesValidator::MAX_MODULES . ' modules ; toute clé inconnue est refusée. Un module = un lot livrable seul, assez petit pour une mission `feature`.',
            '',
            'Valider avec `vendor/bin/agentic project:status <mission>` (lecture seule : il liste les erreurs). La clôture de la phase `modules` est refusée tant que le découpage est invalide ; ne pas utiliser `--waive` : `project:expand` revalide de toute façon. Ce workflow n\'a pas de contrôles qualité : `verify` n\'est pas utile ici. Un humain relit `MODULES.md` avant `project:expand`.',
        ]) . "\n";
    }
}
