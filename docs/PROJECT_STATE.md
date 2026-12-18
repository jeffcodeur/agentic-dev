# État du projet — Agentic Dev

Dernière mise à jour : 2026-12-17 (validation finale avant 1.0.0).

## Version : 1.0.0 — **candidate, non publiée, aucun commit**

Détail complet des preuves : [VALIDATION_REPORT](VALIDATION_REPORT.md). Matrice : [COMPATIBILITY](COMPATIBILITY.md). Sécurité : [SECURITY](SECURITY.md).

## Vérifié

- `composer check` : PHPStan niveau 6 (0 erreur), PHP-CS-Fixer (0 fichier), PHPUnit **97 tests, 367 assertions** (Unit, Integration, Security).
- PHP 8.3 et 8.4 × Symfony Console 6.4 (dont 6.4.0), 7.x, 8.x : suite complète OK.
- Laravel 11, 12 et 13 en vrais projets (PHP 8.3 et 8.4) : install → feature → status → hook → uninstall OK ; Symfony skeleton et PHP simple OK.
- **Claude Code 2.1.331 en sessions réelles** : agents/commandes/skills reconnus, mission BA → Architecte → Planification persistée, reprise dans une nouvelle session, hook bloquant `cat .env` et une délégation premium non justifiée.
- Préservation des personnalisations (Laravel 11, AGENTS.md/CLAUDE.md/règles Cursor/settings.json personnalisés) : installation, conflits, mise à jour, `--force`, désinstallation.
- Distribution : dépôt Git avec tags en `file://`, dépôt Composer HTTP authentifié (Basic), archive `git archive`.

## Non vérifié / non exécuté

- **Cursor dans son interface** (version 3.20.21 installée) : analyse statique seulement.
- **PHP 8.2** (non installé ; téléchargement d'un binaire refusé).
- **CI GitHub Actions** : écrite, jamais exécutée.
- **Dépôt GitHub privé réel** (SSH, jeton) ; nom définitif du package.
- Phases backend → revue d'une mission complète (seules analyse, architecture, planification ont été jouées par de vrais agents).
- Windows.

## Décisions

- Core indépendant ; intégrations = traductions ; installateur seul à écrire ; aucun lancement automatique de modèle.
- Le hook reste une défense supplémentaire qui échoue ouvert.
- `maxTurns` non émis côté Claude (champ non vérifié).
- Nom Composer : `jeffcodeur/agentic-dev` (défini).

## Conditions avant de publier 1.0.0

Voir la section 5 du rapport de validation.
