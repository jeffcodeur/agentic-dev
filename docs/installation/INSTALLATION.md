# Installation

Prérequis : PHP ≥ 8.2 (avec `json` et `mbstring`), Composer 2. Git recommandé (les sauvegardes locales fonctionnent sans).

## Installer le package

Le package est privé : suivez d'abord [PRIVATE_COMPOSER.md](PRIVATE_COMPOSER.md) pour déclarer le dépôt, puis :

```bash
composer config repositories.agentic vcs https://github.com/jeffcodeur/agentic-dev.git
composer require --dev jeffcodeur/agentic-dev:dev-main
```

Le nom du package est `jeffcodeur/agentic-dev` : `jeffcodeur` est le propriétaire (la partie `auteur/` exigée par Composer), `agentic-dev` le nom du projet.

## Dans un projet Laravel

L'auto-découverte enregistre le service provider. Rien à configurer :

```bash
php artisan agentic:install --integration=claude --integration=cursor
php artisan agentic:doctor
```

## Dans un projet Symfony ou PHP sans Laravel

```bash
vendor/bin/agentic install --integration=claude --integration=cursor
vendor/bin/agentic doctor
```

Les deux formes sont équivalentes : `vendor/bin/agentic <cmd>` ⇔ `php artisan agentic:<cmd>`. `vendor/bin/agentic agentic:<cmd>` fonctionne aussi.

## Choix de l'intégration

- `--integration=claude` : Claude Code seul. `--integration=cursor` : Cursor seul. `--integration=all` : les deux.
- Sans option : détectée d'après la présence de `.claude/` ou `.cursor/`. Si rien n'est détecté en mode non interactif, la commande s'arrête et demande de préciser.

## Ce qui est écrit

Voir [INTEGRATION_SYSTEM](../architecture/INTEGRATION_SYSTEM.md). Avant toute modification d'un fichier existant, une copie est faite dans `.agentic/backups/<date>/`.

Commencez **toujours** par `--dry-run` sur un projet existant :

```bash
vendor/bin/agentic install --integration=claude --dry-run
```

Aucun fichier, sauvegarde ni manifeste n'est alors écrit.

## Conflits

Un fichier existant que le package n'a pas créé, ou modifié à la fois par vous et par une nouvelle version du gabarit, est un **conflit** : il n'est pas écrasé et la commande échoue. Résolvez à la main, ou `--force` (avec sauvegarde).

## Mettre à jour

```bash
composer update jeffcodeur/agentic-dev
vendor/bin/agentic update --dry-run
vendor/bin/agentic update
```

Les fichiers que vous avez modifiés sont conservés (« conservé »). Les fichiers inchangés sont mis à jour.

## Désinstaller

```bash
vendor/bin/agentic uninstall --dry-run
vendor/bin/agentic uninstall
```

Retire les fichiers non modifiés, les blocs balisés et les entrées JSON du package. Conserve vos fichiers, vos fichiers modifiés, `.agentic/config.json` et les missions. `--purge-state --yes` supprime en plus tout `.agentic/` (**destructif**).

## Compatibilité

Voir la matrice détaillée : [COMPATIBILITY](../COMPATIBILITY.md). En résumé : PHP 8.2 à 8.4 (8.2 non exécuté localement), Symfony Console 6.4 à 8.x, Laravel 11, 12, 13 (installations réelles), Symfony et PHP simples.

## Comportements à connaître

- `.claude/settings.json` est fusionné, jamais remplacé ; il peut être ré-indenté (JSON équivalent).
- `--force` écrase aussi un fichier que vous aviez créé au même chemin (sauvegarde dans `.agentic/backups/`). Après cela, le fichier devient « géré » : la désinstallation le supprimera s'il n'est plus modifié. Récupérez votre version dans la sauvegarde si besoin.
- Si vous installez Claude et Cursor ensemble, Cursor affiche les commandes `agentic-*` en double (il lit aussi `.claude/commands`).
