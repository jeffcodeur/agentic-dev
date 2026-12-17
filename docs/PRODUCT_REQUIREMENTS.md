# Agentic Dev — Exigences produit

## Problème

Les équipes PHP qui développent avec des assistants IA (Claude Code, Cursor) recopient et adaptent à la main des fichiers de configuration d'agents d'un projet à l'autre : pas de version, pas de mise à jour, pas de reprise d'une tâche interrompue, risque d'écraser les personnalisations, garde-fous incohérents.

## Objectif

Un package Composer **privé**, PHP d'abord, qui installe dans un projet existant des agents, workflows et garde-fous cohérents pour Claude Code et Cursor, et qui garde l'état des missions de façon persistante et reprenable.

## Utilisateurs

Développeur ou équipe PHP, Laravel ou Symfony, utilisant Claude Code, Cursor ou les deux.

## Exigences fonctionnelles

| # | Exigence | Statut v1.0.0 |
|---|---|---|
| F1 | Détection automatique PHP / Laravel / Symfony | Livré, testé (fixtures + projets réels Laravel 13 et Symfony) |
| F2 | Installation des fichiers Claude Code et/ou Cursor, chacune seule | Livré, testé |
| F3 | Agents canoniques partagés, traduits par outil | Livré |
| F4 | Workflows feature, bugfix, audit, init, release en fichiers versionnés | Livré |
| F5 | Missions persistantes (`.agentic/missions/<id>/`) avec reprise | Livré, testé |
| F6 | Installation sûre : manifeste, conflits, sauvegardes, dry-run, force | Livré, testé |
| F7 | Mise à jour préservant les fichiers personnalisés | Livré, testé |
| F8 | Désinstallation préservant fichiers utilisateur et missions | Livré, testé |
| F9 | Commandes `vendor/bin/agentic *` et `php artisan agentic:*` | Livré, testé |
| F10 | Budget : niveaux de modèles configurables, justification du premium, 2 développeurs parallèles max, 3 cycles de correction max | Livré, testé |
| F11 | Approbations humaines pour les actions sensibles | Livré, testé |
| F12 | Hook PreToolUse Claude Code (défense supplémentaire) | Livré, testé hors session Claude réelle |

## Exigences non fonctionnelles

- PHP ≥ 8.2, Composer 2, PSR-4, `declare(strict_types=1)`.
- Dépendances minimales : `symfony/console`, `symfony/process`, `ext-json`, `ext-mbstring`.
- Le Core ne dépend ni de Laravel, ni de Symfony (hors Console), ni d'un outil d'IA.
- Aucun secret ni jeton d'IA dans les fichiers générés ou dans Git.
- Aucune modification d'un fichier de l'utilisateur sans sauvegarde préalable.

## Hors périmètre (volontaire)

- **Piloter l'interface de Claude Code ou de Cursor depuis PHP** : impossible et non revendiqué. Les commandes créent la mission, le brief et les instructions de lancement.
- **Contrôler les quotas ou le coût des fournisseurs** : le package ne fait qu'un rapport d'activité local.
- **Bac à sable de sécurité** : les hooks ne sont qu'une défense supplémentaire.
- Lancement automatique d'un modèle : non fourni en v1.

## Limites connues

Voir `docs/PROJECT_STATE.md` (section « Non vérifié »).
