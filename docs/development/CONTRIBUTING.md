# Contribuer

```bash
composer install
composer check      # PHPStan (niveau 6) + PHP-CS-Fixer (--dry-run) + PHPUnit
composer test       # PHPUnit seul (suites : Unit, Integration, Security)
composer stan
composer format     # vérifie ; `vendor/bin/php-cs-fixer fix` corrige
```

## Règles

- PHP ≥ 8.2, `declare(strict_types=1)`, PSR-12, PSR-4.
- **Le Core ne dépend ni d'un framework, ni d'un outil d'IA.** Tout ce qui est propre à Claude/Cursor va dans `src/Integrations/`, tout ce qui est propre à une pile dans `src/Adapters/`.
- Une dépendance de plus se justifie par écrit dans la PR.
- Jamais de nom de modèle figé hors de `resources/core/policies/budget.json`.
- Les prompts d'agents restent courts. Pas de doublon entre agents.
- Aucune fonctionnalité n'est « livrée » sans test **ou** sans la mention explicite « non vérifié » dans la doc.

## Tests

| Suite | Contenu |
|---|---|
| `tests/Unit` | Core, détection, orchestration, JsonPatch/BlockEditor/manifeste |
| `tests/Integration` | Installateur (création, idempotence, dry-run, conflits, force, update, uninstall), CLI de bout en bout |
| `tests/Security` | Traversée de chemins, liens symboliques, secrets, règles du hook |

Les tests créent des projets temporaires (`TestCase::project()`), jamais dans le dépôt.

Test réel d'installation (avant une release) : dans un projet Laravel jetable, `composer config repositories.agentic path <chemin>` puis `composer require --dev jeffcodeur/agentic-dev:@dev`, `php artisan agentic:install -i claude`, `agentic:feature`, `agentic:uninstall`.

## Ajouter un agent livré

Créer `resources/core/agents/<id>.md`, l'ajouter à un workflow si besoin, mettre à jour le test « bundled agents », `CHANGELOG.md`, et incrémenter `Version::TEMPLATES` si le rendu change.
