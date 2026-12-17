# Matrice de compatibilité

Dernière exécution locale : 2026-12-17 (macOS arm64). « Exécuté » signifie : lancé pour de vrai sur cette machine, résultat constaté. « CI seulement » signifie : déclaré dans `.github/workflows/ci.yml` mais **jamais exécuté** (la CI n'a pas encore tourné sur GitHub).

## PHP × Symfony Console (suite PHPUnit complète)

| PHP | Console 6.4 | Console 7.x | Console 8.x |
|---|---|---|---|
| 8.2 | CI seulement | CI seulement | non supporté (Console 8 exige PHP ≥ 8.4) |
| 8.3 | Exécuté : OK (6.4.0 → 6.4.51) | Exécuté : OK (7.0.10, 7.4.27) | non supporté (idem) |
| 8.4 | Exécuté : OK (6.4.51) | Exécuté : OK (7.4.27) | Exécuté : OK (8.2.2) |

PHP 8.2 n'est pas installé sur la machine de validation et l'installation d'un binaire a été refusée : **PHP 8.2 n'a pas été exécuté**. Le package déclare `php: ^8.2`.

## Laravel (installation réelle, `artisan agentic:*`)

Scénario : `create-project` → `composer require` (dépôt « path ») → `agentic:install -i claude -i cursor` → `agentic:feature` → `agentic:status` → hook → `agentic:uninstall`.

| Laravel | PHP 8.2 | PHP 8.3 | PHP 8.4 |
|---|---|---|---|
| 11.57 | CI seulement | Exécuté : OK | Exécuté : OK |
| 12.77 | CI seulement | Exécuté : OK | Exécuté : OK |
| 13.48 | non supporté (Laravel 13 exige PHP ≥ 8.3) | Exécuté : OK | Exécuté : OK |

## Autres piles

| Pile | Statut |
|---|---|
| Symfony (skeleton récent, Console 8.2, PHP 8.4) | Exécuté : `install`, `doctor`, `feature --security` OK |
| PHP simple (sans framework) | Exécuté : `vendor/bin/agentic` OK |
| Symfony 6.4 / 7.x réel | Non exécuté (seule la bibliothèque `symfony/console` l'a été) |

## Combinaisons non supportées

- **PHP < 8.2** : exclu par `composer.json`.
- **Symfony Console 8 avec PHP 8.2 / 8.3** : Composer refuse (contrainte de Symfony, pas du package).
- **Laravel 13 avec PHP 8.2** : Composer refuse (contrainte de Laravel).
- **Laravel ≤ 10** et Symfony Console ≤ 6.3 : non testés, non supportés.
- **Windows** : non testé.

## Reproduire

```bash
composer check                                     # PHPStan + format + PHPUnit
.github/scripts/smoke-laravel.sh '^12.0' .         # smoke Laravel complet
```
