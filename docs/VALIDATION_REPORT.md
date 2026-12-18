# Rapport de validation — Agentic Dev 1.0.0 (candidate)

Date : 2026-12-17 · Machine : macOS arm64 · PHP 8.3.25 et 8.4.27 · Composer 2.8 · Claude Code 2.1.331 · Cursor 3.20.21.
Aucun commit, aucune publication. Optibazar n'a pas été touché. Chaque ligne ci-dessous est un résultat réellement constaté ; ce qui n'a pas été exécuté est dans la section 3.

## 1. Tests réussis

### Qualité
- `composer check` : PHPStan niveau 6 **0 erreur** ; PHP-CS-Fixer **0 fichier** ; PHPUnit **97 tests / 367 assertions OK** (Unit, Integration, Security) ; `composer validate --strict` OK.

### Compatibilité (détail dans [COMPATIBILITY](COMPATIBILITY.md))
- PHP 8.3 × Console 6.4.0 (dépendances minimales), 6.4.51, 7.0.10, 7.4.27 : suite complète OK.
- PHP 8.4 × Console 6.4.51, 7.4.27, 8.2.2 : suite complète OK.
- PHP 8.3 × Console 8 : Composer refuse (Symfony 8 exige PHP ≥ 8.4) — combinaison correctement non supportée.
- Laravel 11.57, 12.77, 13.48 × PHP 8.3 et 8.4 (6 projets réels) : `create-project`, `composer require`, `artisan list agentic` (15 commandes), `agentic:install -i claude -i cursor`, `agentic:feature`, `agentic:status`, hook `rm -rf /` refusé, `agentic:uninstall`. **6/6 OK** (script `.github/scripts/smoke-laravel.sh`, relancé sur le code final).
- Symfony skeleton (Console 8.2, PHP 8.4) : `install`, `doctor`, `feature --security` OK. PHP simple : CLI autonome OK.

### Claude Code — sessions réelles (`claude -p`, environ 1,3 $ de budget consommé au total)
| Étape | Preuve constatée |
|---|---|
| Reconnaissance | Événement `init` de la session : les **10 agents** (`backend-engineer` … `software-architect`), les **5 commandes** `agentic-*` et les **5 skills** sont listés |
| Mission réelle `/agentic-feature` | Sous-agents `business-analyst` puis `software-architect` réellement délégués (appels `Agent`), puis planification par l'orchestrateur ; `analysis.md`, `architecture.md`, `plan.md` écrits dans `.agentic/missions/<id>/` ; tâches clôturées via `agentic task … --summary` |
| Persistance | `tasks.json` : analysis/architecture/planning `done`, security `skipped`, backend `pending` ; ledger local de 3 délégations |
| Reprise | **Nouvelle** session `/agentic-resume` : prochaine tâche `backend`, rien refait ; après correctif, la session liste aussi les tâches déjà terminées |
| Hook (Bash) | `cat .env > /dev/null` refusé : « [read-secrets] Lecture ou copie de secrets d'environnement bloquée » |
| Hook (délégation) | Constaté d'abord **non** intercepté (2 défauts trouvés, voir 2) ; après correction, `Agent` avec `model: opus` sans justification refusé |

### Préservation des personnalisations (Laravel 11 réel)
Projet avec `AGENTS.md`, `CLAUDE.md` (avec `@docs/guide.md`), `.cursor/rules/team.mdc`, `.cursorignore`, `phpstan.neon`, `.gitignore`, `.claude/agents/mon-agent.md`, `.claude/commands/deploy.md`, `.claude/settings.json` (permissions, hook perso, `env`, `model`).
- Installation : blocs ajoutés sans toucher au reste ; `settings.json` fusionné (permissions, hook perso conservé **avant** le hook du package, `env`, `model` intacts) ; sauvegardes créées ; 2 conflits (`.claude/agents/qa-engineer.md`, `.cursor/rules/agentic-dev.mdc` préexistants) **non écrasés**.
- Dry-run : rien d'écrit.
- Mise à jour avec nouveau gabarit : fichier non modifié ⇒ mis à jour ; modifié localement + nouveau gabarit ⇒ **conflit, non touché** ; bloc édité par l'utilisateur ⇒ **conservé**.
- `--force` : écrase avec sauvegarde (vérifié : la version utilisateur est dans `.agentic/backups/`).
- Désinstallation : blocs retirés, entrées JSON retirées, `mon-agent.md`, `deploy.md`, `team.mdc`, `.cursorignore`, `phpstan.neon` intacts (empreintes SHA identiques). `settings.json` : contenu équivalent, **réindenté**.

### Distribution (scénario local)
Voir [PRIVATE_COMPOSER](installation/PRIVATE_COMPOSER.md) : dépôt Git avec tags `v1.0.0-rc1`/`v1.0.0` (`^1.0` ⇒ v1.0.0), dépôt Composer HTTP avec Basic auth (401 sans, 200 avec ; installation via `COMPOSER_AUTH`, mot de passe absent de `composer.json`/`composer.lock`), archive sans `tests/` ni outillage.

### Sécurité (détail dans [SECURITY](SECURITY.md))
Traversée de chemins, liens symboliques (`.claude/`, `.agentic/`), secrets absents des fichiers générés et des rapports, cas de garde du hook paramétrés (deny/ask/pass, dont contournements `sudo`, chemin absolu, `bash -c`), `.env` jamais lu.

## 2. Défauts trouvés par la validation (corrigés, couverts par des tests)

1. **Garde de délégation inopérante** : tout prompt ≥ 15 caractères valait justification. Trouvé en session réelle ; mes tests précédents utilisaient un prompt trop court.
2. **Matcher du hook** limité à `Task` alors que Claude Code 2.1.331 appelle l'outil `Agent`.
3. Regex du hook contournables : `sudo rm -rf`, `/bin/rm -rf`, `bash -c "rm -rf …"`, lecture de `.env` via `php -r` ; `curl | sh` et `chmod 777` non signalés.
4. **Secrets écrits en clair** dans `tasks.json`, `decisions.md`, `state.json`, `config.json` quand l'utilisateur les saisissait. `Redactor` ajouté.
5. `resume` n'affichait pas les tâches terminées.
6. (Phase précédente) contrainte Symfony Console excluant la v8 ; `Application::add()` supprimé en 8.0 ; clés de config mortes.

## 2 bis. Tests échoués

Aucun test **final** en échec. Échecs intermédiaires (corrigés) : ceux listés ci-dessus, plus un test de garde au mauvais attendu (`Read .env` renvoie `ask`, pas `deny`, par conception de la politique ; les règles `deny` de `settings.json` couvrent l'outil Read).

## 3. Tests non exécutés

| Élément | Raison |
|---|---|
| **PHP 8.2** (toute la matrice) | Non installé ; le téléchargement d'un binaire PHP statique a été refusé par le contrôle d'autorisation, je ne l'ai pas contourné |
| **CI GitHub Actions** | Écrite et syntaxe YAML valide ; jamais exécutée (aucun dépôt distant) |
| **Cursor dans son interface** | Pas de mode agent en ligne de commande dans Cursor 3.20.21 ; interface non pilotable depuis cet environnement. Réalisé à la place : **analyse statique du code de l'application installée** (agents : `name`, `description`, `model: inherit`, `readonly`, `is_background` ; commandes `.md` ; règles `.mdc` avec `globs` en chaîne et `alwaysApply`). Cela rend les fichiers très probablement reconnus ; ce n'est **pas** un test fonctionnel |
| Mission complète jusqu'à la revue | Seules analyse, architecture, planification ont été jouées par de vrais agents (coût et durée) |
| Dépôt GitHub privé réel, SSH, jeton OAuth | Aucun dépôt n'existe ; `gh` absent ; rien publié |
| Symfony 6.4/7.x réels (projets) | Seule la bibliothèque Console a été testée dans ces versions |
| `composer require` sans identifiants : message exact | L'échec a été observé, pas le texte |
| Windows | Non disponible |
| PHPUnit 10.5 (PHP 8.2) | Non exécuté (PHPUnit 11 utilisé localement) |

## 4. Limitations connues

- Le hook n'est pas un bac à sable ; il échoue ouvert ; contournable (voir SECURITY).
- Le masquage de secrets est heuristique.
- Aucun lancement automatique d'agent, aucun contrôle de quota ni de coût.
- Les sauvegardes peuvent contenir des secrets présents dans les fichiers sauvegardés.
- `settings.json` est réindenté lors d'une fusion/retrait.
- Installer Claude et Cursor ensemble duplique les commandes dans Cursor (il lit aussi `.claude/`).
- `--force` fait d'un fichier utilisateur un fichier « géré » (supprimé à la désinstallation s'il n'est plus modifié ; sauvegarde conservée).
- Dans la mission réelle, la phase `frontend` reste proposée pour une API pure (le projet Laravel a `resources/js`) ; l'orchestrateur humain/agent peut la marquer `skipped` ou utiliser `--no-frontend`.
- `LICENSE` provisoire (nom Composer défini : `jeffcodeur/agentic-dev`).

## 5. Conditions restantes pour publier 1.0.0

1. **Test manuel Cursor** (≈ 15 min) dans votre Cursor : ouvrir un projet après `agentic install -i cursor`, vérifier que les agents (`.cursor/agents`), les commandes `/agentic-*` et les règles apparaissent, lancer `/agentic-feature` sur une petite demande. Si un champ n'est pas reconnu, ajuster `CursorIntegration` avant de taguer.
2. **Faire tourner la CI sur GitHub** (PHP 8.2 compris) et corriger tout échec — c'est la seule exécution de PHP 8.2 et de PHPUnit 10.5.
3. **Choisir le nom définitif** du package et la licence (`composer.json`, `LICENSE`).
4. **Créer le dépôt privé et publier le tag** : actions externes, à vous d'autoriser ; tester ensuite `composer require` depuis ce dépôt avec votre authentification.
5. Décider si une mission complète (backend → revue) en session réelle doit être jouée avant la sortie (recommandé, ≈ 2-3 $).
6. Valider les limites de sécurité ci-dessus avec votre équipe.

Tant que 1 à 4 ne sont pas faits, la version reste **candidate** et ne doit pas être déclarée stable.
