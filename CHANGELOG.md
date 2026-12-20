# Changelog

Format : [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) · Versionnement : [SemVer](https://semver.org/lang/fr/).

## [Non publié]

### Modifié
- **Passation entre agents** : notes `handoff/<tâche>.md` annoncées par `resume`, taille limitée à la clôture (note, conception, plan) ; `/agentic-feature` choisit `--light` pour les petits changements. Lancez `update`.
- **Développeur full stack par défaut** : nouvel agent `fullstack-engineer` et phase `fullstack` ; `bugfix` l'utilise aussi. Backend et frontend séparés avec `feature --split` ou `budget.split_developers`. Après mise à jour du package, lancez `update`.

### Ajouté
- **Complétion fondée sur preuves (P0-1)** : champ `requires` (`checks`, `deliverables`) dans les phases ; `task … --status=done` est refusé sans contrôles qualité verts, exécutés et frais (empreinte Git), ni livrables `.md` présents. Phase à preuves non ignorable à la main. `--waive "raison"` pour déroger, tracé dans `decisions.md`.
- Commande `verify <mission> [tâche]` : exécute les contrôles et enregistre la preuve (`evidence.jsonl`, identifiants et statuts uniquement).
- Référence Git de départ et état de l'arbre mémorisés dans la mission (`base_ref`, `base_dirty`) et dans `brief.md`.
- Le reviewer compare depuis la référence de départ.

- **Boucles de correction (P0-3)** : commande `reject <mission> <phase> --target … --reason …`. Un échec QA/revue rouvre la tâche de développement responsable, invalide les tâches aval, archive les rapports (`reports/history/cycle-N/`) et journalise le rejet (`corrections.json`). Clôturer la correction exige un code modifié et un `verify` frais. Limite : 2 cycles par mission (`budget.max_rejection_cycles`) ; responsabilité ambiguë ou limite atteinte → escalade humaine (`reports/escalation.md`), `--allow-extra` pour un cycle de plus.

- `failed` refusé sur les phases de validation (contournement de `reject`) ; développeur le plus proche déduit sans ambiguïté (bugfix) ; validation Security conservée si la correction ne touche aucun chemin sensible (`SecurityImpact`, instantané Git `snapshot`/`changedSince` pris à la clôture de Security, remplacé à chaque nouvelle validation ; absent ou inexploitable → Security relancée) ; mission jamais `completed` avec une correction ouverte.

- **Project Mode (P0-5)** : `project <fichier>` (ingestion du cahier des charges, workflow `project` : analyse → architecture → modules), contrat `MODULES.json` validé par le code (REQ couverts, dépendances sans cycle, zones de fichiers disjointes, sécurité jamais assouplie), `project:expand` (une mission `feature` par module, par vagues selon les dépendances, idempotente, revalidation à chaque exécution) et `project:status` (lecture seule, `--json`). Instructions des agents `business-analyst`, `software-architect` et `orchestrator` complétées.

### Compatibilité
- Les missions existantes (sans `requires`) ne sont pas bloquées.

## [1.0.0] — 2026-12-17

### Ajouté
- Core indépendant de Laravel, de Symfony et de tout outil d'IA : AgentRegistry, WorkflowEngine, TaskManager, Orchestrator, ProjectAnalyzer, StateManager, BudgetManager, QualityManager, ApprovalManager.
- Adaptateurs PHP, Laravel et Symfony, détectés automatiquement.
- Intégrations Claude Code (`CLAUDE.md`, `AGENTS.md`, `.claude/agents|skills|commands`, `settings.json`, hook PreToolUse) et Cursor (`.cursor/rules|agents|commands`, `AGENTS.md`), chacune utilisable seule.
- 10 agents canoniques et 5 workflows versionnés (feature, bugfix, audit, init, release).
- Installateur : manifeste, détection de conflits, sauvegardes, `--dry-run`, `--force`, mise à jour préservant les personnalisations, désinstallation sûre.
- CLI `vendor/bin/agentic` et commandes `php artisan agentic:*` (auto-découverte Laravel).
- Missions persistantes dans `.agentic/missions/` avec reprise.
- Tests PHPUnit (unitaires, intégration, sécurité), PHPStan niveau 6, PHP-CS-Fixer, CI GitHub Actions.

### Corrigé pendant la validation finale
- **Garde de délégation** : tout prompt de plus de 15 caractères valait « justification » du modèle premium ; seule la ligne `MODEL-JUSTIFICATION:` compte désormais (constaté dans une session Claude Code réelle).
- **Hook Claude Code** : l'outil de délégation s'appelle `Agent` (et non seulement `Task`) dans Claude Code 2.1.x ; le matcher couvre les deux.
- **Hook** : `sudo rm -rf`, `/bin/rm -rf`, `bash -c "rm -rf …"`, lecture de `.env` via `php -r`/`python`/`node` désormais bloqués ; `curl | sh` et `chmod 777` demandent une approbation.
- **Secrets** : jetons et `password=…` masqués dans résumés de tâche, décisions et descriptions de mission ; `config set` refuse les valeurs ressemblant à un secret.
- `resume` liste les tâches déjà terminées.
- Contrainte `symfony/console` : Laravel 13 impose la v8 ; `Application::add()` supprimé en Symfony 8.
- Clés de configuration par défaut inutilisées retirées.

### Compatibilité
- PHP ≥ 8.2 ; `symfony/console` et `symfony/process` 6.4 à 8.x (Laravel 13 impose Symfony 8). Matrice : `docs/COMPATIBILITY.md`.
- CI : matrice PHP 8.2/8.3/8.4 × Console 6.4/7/8, dépendances minimales, smoke Laravel 11/12/13 (écrite, non encore exécutée sur GitHub).
