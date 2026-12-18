# Agentic Dev

Package Composer **privé**, PHP d'abord, qui installe dans un projet PHP, Laravel ou Symfony des agents, workflows et garde-fous pour **Claude Code** et **Cursor**, et qui conserve l'état des missions pour pouvoir les reprendre.

> Les commandes **ne pilotent pas** Claude Code ni Cursor et ne lancent aucun modèle : elles créent la mission, le brief et affichent quoi lancer. Voir [limites](#limites).

## Démarrage rapide

```bash
composer require --dev <vendor>/agentic-dev      # voir docs/installation/PRIVATE_COMPOSER.md
vendor/bin/agentic install --integration=claude --dry-run   # simulation, rien n'est écrit
vendor/bin/agentic install --integration=claude             # ou cursor, ou all
vendor/bin/agentic doctor
vendor/bin/agentic feature "Ajouter un panier d'achat"
```

Sous Laravel (auto-découverte) : `php artisan agentic:install`, `agentic:feature "…"`, etc.

Puis, dans Claude Code : `/agentic-feature …` ; reprise : `/agentic-resume`.

**Projet complet depuis un cahier des charges** : `vendor/bin/agentic project cahier.md` → agents (analyse, architecture, découpage) → `verify` → relecture → `project:expand` → `project:status`. Guide : [PROJECT_MODE](docs/usage/PROJECT_MODE.md).

## Ce que ça installe

- 10 agents canoniques (orchestrator, business-analyst, software-architect, backend/frontend-engineer, qa-engineer, security-engineer, code-reviewer, devops-engineer, project-auditor).
- 6 workflows : feature, bugfix, audit, init, release et **project** (cahier des charges → modules, voir [Project Mode](docs/usage/PROJECT_MODE.md)).
- Claude Code : `CLAUDE.md` (bloc), `.claude/{agents,skills,commands,settings.json}` + hook de garde.
- Cursor : `.cursor/{rules,agents,commands}`.
- `AGENTS.md` (bloc) partagé, `.agentic/` (configuration, manifeste, missions).

## Sécurité des fichiers

Jamais d'écrasement silencieux : manifeste avec empreintes, détection de conflits, sauvegarde préalable dans `.agentic/backups/`, `--dry-run`, `--force` explicite. Vos modifications sont conservées à la mise à jour ; la désinstallation ne retire que ce que le package a créé et laisse vos fichiers et vos missions.

## Documentation

| | |
|---|---|
| Exigences et état | [PRODUCT_REQUIREMENTS](docs/PRODUCT_REQUIREMENTS.md) · [État du projet](docs/PROJECT_STATE.md) · [Compatibilité](docs/COMPATIBILITY.md) · [Rapport de validation](docs/VALIDATION_REPORT.md) · [Sécurité](docs/SECURITY.md) |
| Architecture | [ARCHITECTURE](docs/architecture/ARCHITECTURE.md) · [CORE_DESIGN](docs/architecture/CORE_DESIGN.md) · [ADAPTER_SYSTEM](docs/architecture/ADAPTER_SYSTEM.md) · [INTEGRATION_SYSTEM](docs/architecture/INTEGRATION_SYSTEM.md) |
| Installation | [INSTALLATION](docs/installation/INSTALLATION.md) · [PRIVATE_COMPOSER](docs/installation/PRIVATE_COMPOSER.md) |
| Usage | [COMMANDS](docs/usage/COMMANDS.md) · [FEATURE_WORKFLOW](docs/usage/FEATURE_WORKFLOW.md) · [PROJECT_MODE](docs/usage/PROJECT_MODE.md) · [CUSTOMIZATION](docs/usage/CUSTOMIZATION.md) |
| Développement | [CONTRIBUTING](docs/development/CONTRIBUTING.md) · [RELEASING](docs/development/RELEASING.md) · [CHANGELOG](CHANGELOG.md) |
| Audit de l'existant | [EXISTING_FRAMEWORK_AUDIT](docs/analysis/EXISTING_FRAMEWORK_AUDIT.md) |

## Limites

- **Pas de pilotage d'interface** et pas de lancement automatique de modèle.
- **Pas de contrôle des quotas fournisseurs** : le budget est un rapport d'activité local, pas un relevé de jetons ni de coût.
- **Les hooks ne sont pas un bac à sable** : défense supplémentaire, qui échoue « ouvert » en cas d'erreur. La protection de fond reste les permissions de l'outil et la revue humaine.
- **Claude Code : vérifié en session réelle. Cursor : vérifié par analyse statique seulement**, sans test dans l'interface (voir [rapport de validation](docs/VALIDATION_REPORT.md)).
- PHP 8.2 et la CI GitHub : **non exécutés** ; installation depuis un dépôt GitHub privé réel : **non testée** (voir PRIVATE_COMPOSER).

## Développement

`composer check` (PHPStan niveau 6, PHP-CS-Fixer, PHPUnit). Licence : propriétaire (voir `LICENSE`).
