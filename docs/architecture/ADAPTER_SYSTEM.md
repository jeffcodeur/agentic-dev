# Système d'adaptateurs

Un adaptateur décrit une pile : comment la **détecter** (`detect`), quels **contrôles qualité** y lancer (`tools`), quelles **règles** et **chemins sensibles** ajouter à la politique d'approbation (`rules`, `sensitivePaths`), quels **globs** cibler dans les règles Cursor (`globs`) et quels **contrôles préalables** faire (`preflight`, ex. config Laravel en cache). Il n'écrit aucun fichier.

## Détection

| Adaptateur | Signal |
|---|---|
| `php` | `composer.json` |
| `laravel` | `laravel/framework` dans `composer.json`, ou `artisan` + `bootstrap/app.php` |
| `symfony` | `symfony/framework-bundle` dans `composer.json`, ou `bin/console` + `symfony.lock` |

Plusieurs adaptateurs peuvent être actifs : un projet Laravel active `php` et `laravel`. Aucun adaptateur « factice » : ce qui n'est pas détecté n'est pas proposé.

## Contrôles qualité

Chaque adaptateur déclare des `ToolCommand` (id, commande, condition de présence). `QualityManager` n'exécute que ces commandes déclarées ; un identifiant inconnu est refusé. Un outil non installé produit un **avertissement**, pas un faux succès.

Exemples : `composer-validate`, `composer-audit`, `tests` (Pest/PHPUnit, ou `php artisan test` sous Laravel), `static-analysis` (PHPStan), `format` (Pint sous Laravel, sinon PHP-CS-Fixer / PHP_CodeSniffer), `lint-container`, `lint-yaml`, `lint-twig`, `doctrine-validate` (Symfony ; mapping seulement, sans base).

## Ajouter un adaptateur

1. Implémenter `Adapters/Contracts/Adapter`.
2. L'enregistrer dans `AdapterRegistry::defaults()`.
3. Ajouter une fixture et un test de détection dans `tests/Unit/DetectionAndOrchestrationTest.php`.
