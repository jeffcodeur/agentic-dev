# Agentic Dev

**Développer sans la pression.** Agentic Dev installe dans votre projet PHP, Laravel ou Symfony une équipe d'agents IA (analyste, architecte, développeurs, QA, sécurité, relecteur) et un processus clair pour travailler avec **Claude Code** ou **Cursor**. Chaque travail devient une **mission** : elle garde son état sur le disque, donc vous pouvez l'interrompre et la reprendre sans rien refaire.

> **À savoir dès le départ** : les commandes d'Agentic Dev **ne lancent aucun modèle d'IA**. Elles installent les fichiers, créent les missions et vous disent quoi faire ensuite. C'est Claude Code (ou Cursor) qui fait le travail, guidé par ces fichiers.

---

## Le guide en 5 étapes

### Étape 0 : ce qu'il vous faut

| Outil | Pourquoi | Vérifier |
|---|---|---|
| PHP 8.2 ou plus (extensions `json` et `mbstring`) | faire tourner Agentic Dev | `php -v` |
| Composer 2 | installer le package | `composer -V` |
| Git | recommandé (sauvegardes, suivi des changements) | `git --version` |
| Claude Code **ou** Cursor | l'outil qui exécutera les agents | `claude --version` |
| Un accès au dépôt GitHub privé | le package n'est pas public | l'invitation reçue par e-mail |

### Étape 1 : accéder au dépôt privé

Le package est privé. Acceptez d'abord l'invitation GitHub qu'on vous a envoyée. Ensuite, donnez à Composer le droit de lire le dépôt avec un **jeton GitHub** :

1. Sur GitHub : *Settings → Developer settings → Personal access tokens → Fine-grained tokens → Generate new token*. Choisissez uniquement le dépôt `agentic-dev`, avec la permission **Contents : Read-only**.
2. Enregistrez-le une seule fois sur votre machine :

```bash
composer config --global github-oauth.github.com <VOTRE_JETON>
```

Le jeton reste dans votre dossier personnel Composer. **Ne le mettez jamais** dans un projet ni dans Git. (Vous avez une clé SSH GitHub ? Elle marche aussi, avec l'adresse `git@github.com:jeffcodeur/agentic-dev.git` à l'étape suivante. Détails : [PRIVATE_COMPOSER](docs/installation/PRIVATE_COMPOSER.md).)

### Étape 2 : installer le package dans votre projet

Placez-vous dans **votre** projet (celui où vous voulez travailler avec les agents), puis :

```bash
# Déclare le dépôt privé
composer config repositories.agentic vcs https://github.com/jeffcodeur/agentic-dev.git

# Installe le package en dépendance de développement
# (« dev-main » : version en cours de test, pas encore de version stable publiée)
composer require --dev jeffcodeur/agentic-dev:dev-main
```

> **`vendor/bin/agentic` se tape tel quel** : `vendor/` est le dossier où Composer installe les packages, pas un nom à remplacer. Pour taper moins, créez un raccourci dans votre terminal, puis lancez `agentic doctor`, `agentic status`, etc. depuis la racine du projet :
>
> ```bash
> alias agentic="vendor/bin/agentic"
> ```
>
> (Ajoutez cette ligne à `~/.zshrc` ou `~/.bashrc` pour la garder.)

### Étape 3 : installer les agents et les vérifier

Toujours en simulation d'abord : rien n'est écrit.

```bash
vendor/bin/agentic install --integration=claude --dry-run
```

Si la liste vous convient, lancez pour de vrai (`--integration=claude`, `cursor` ou `all`) :

```bash
vendor/bin/agentic install --integration=claude
vendor/bin/agentic doctor
```

`doctor` doit finir par **« Aucun problème bloquant »**. Les lignes `[WARN]` (PHPUnit, PHPStan absents…) ne bloquent rien : ce sont des contrôles qualité que votre projet n'a pas encore.

> Sous **Laravel**, les mêmes commandes existent en `php artisan agentic:install`, `agentic:doctor`, etc.

Ce que ça a ajouté dans votre projet (aucun fichier existant n'est écrasé sans vous le dire) :
- `.claude/agents/` : les 10 agents ; `.claude/commands/` : les commandes `/agentic-…` ; `.claude/skills/` : les workflows ;
- `CLAUDE.md` et `AGENTS.md` : les consignes pour les agents ;
- `.agentic/` : la configuration et, plus tard, vos missions.

### Étape 4 : lancer votre première mission

```bash
vendor/bin/agentic feature "Ajouter un panier d'achat"
```

Vous obtenez un identifiant de mission, un brief et la prochaine action :

```
 [OK] Mission créée : 20261218-005329-ajouter-un-panier-d-achat-7a43
Brief : .agentic/missions/20261218-005329-ajouter-un-panier-d-achat-7a43/brief.md
Prochaine action : business-analyst : Analyse métier : besoin, règles, critères d'acceptation (analysis)
```

Cette commande n'a **encore rien développé**. Passez maintenant la main à l'IA : ouvrez Claude Code dans le projet (`claude`) et tapez :

```
/agentic-feature Ajouter un panier d'achat
```

L'orchestrateur confie chaque phase au bon agent, dans l'ordre : analyse → architecture → planification → code → QA → (sécurité) → revue → clôture.

### Étape 5 : suivre et reprendre

```bash
vendor/bin/agentic status     # où en sont les missions, et la prochaine action
vendor/bin/agentic resume     # ce qu'il reste à faire (ne refait pas le travail terminé)
```

Session coupée, ordinateur éteint : relancez `claude` puis `/agentic-resume`. La mission repart où elle s'était arrêtée.

---

## Aide-mémoire des commandes

Toutes se lancent avec `vendor/bin/agentic <commande>` (ou `php artisan agentic:<commande>` sous Laravel).

| Je veux… | Commande |
|---|---|
| Vérifier que tout est bien installé | `doctor` |
| Créer une fonctionnalité | `feature "description"` |
| Corriger un bug | `bugfix "description"` |
| Auditer le projet (lecture seule) | `audit` |
| Cartographier un projet existant | `init` |
| Préparer une release | `release` |
| Voir l'avancement | `status` |
| Reprendre une mission | `resume` (ou `resume <id>`) |
| Lancer les tests / analyse / format | `check` |
| Lancer les contrôles **et** garder la preuve | `verify <mission>` |
| Voir le risque de sécurité d'une mission | `risk <mission>` |
| Mettre à jour (vos modifications sont gardées) | `update --dry-run` puis `update` |
| Tout retirer proprement | `uninstall --dry-run` puis `uninstall` |

Liste complète et options : [COMMANDS](docs/usage/COMMANDS.md).

### Partir d'un cahier des charges (Project Mode)

Vous avez un document décrivant tout un projet ? 

```bash
vendor/bin/agentic project cahier.md        # crée la mission de projet (notez son identifiant)
```
Puis, dans Claude Code : `/agentic-resume <mission>`. Les agents produisent l'analyse, l'architecture et le découpage en modules. Ensuite :

```bash
vendor/bin/agentic project:status <mission> # vérifie le découpage (et liste les erreurs à corriger)
# → relisez MODULES.md et OPEN_QUESTIONS.md, puis clôturez la phase
vendor/bin/agentic project:expand <mission> # crée une mission feature par module prêt
```

Chaque module se développe ensuite avec `/agentic-resume <mission-du-module>` ; relancez `project:expand` après chaque module terminé pour débloquer le suivant. Le Project Mode s'arrête au plan : il ne développe rien tout seul.

Guide détaillé : [PROJECT_MODE](docs/usage/PROJECT_MODE.md).

---

## Ça ne marche pas ?

| Symptôme | Que faire |
|---|---|
| `doctor` affiche `[FAIL] Installation — absente` | Vous n'avez pas encore lancé `install` : lancez-le. |
| `install` dit qu'il ne détecte aucune intégration | Précisez-la : `--integration=claude`, `cursor` ou `all`. |
| `install` signale un **conflit** sur un fichier | Un fichier du même nom existe déjà et n'a pas été créé par Agentic Dev. Il n'est jamais écrasé en silence : comparez-le à la main, ou ajoutez `--force` (une sauvegarde est faite dans `.agentic/backups/`). |
| `composer require` demande un mot de passe ou refuse l'accès | Votre accès au dépôt privé n'est pas en place : voir l'étape 1 et [PRIVATE_COMPOSER](docs/installation/PRIVATE_COMPOSER.md). |
| `command not found: vendor/bin/agentic` | Lancez la commande depuis la racine de votre projet, après `composer require`. |
| Une mission semble bloquée | `vendor/bin/agentic status` indique la raison. Après 3 échecs sur une tâche, une **décision humaine** est demandée. |

Une simulation (`--dry-run`) est disponible sur `install`, `update` et `uninstall` : utilisez-la dès que vous hésitez.

---

## Ce que c'est, et ce que ce n'est pas

- ✅ Des agents, des workflows (feature, bugfix, audit, init, release, project) et des garde-fous prêts à l'emploi.
- ✅ Jamais d'écrasement silencieux : sauvegardes, détection de conflits, vos modifications conservées à la mise à jour.
- ✅ Les actions sensibles (déploiement, migration destructive, secrets, paiement, fusion sur `main`) exigent votre approbation.
- ❌ Il ne pilote pas l'interface de Claude Code ou Cursor et ne lance aucun modèle lui-même.
- ❌ Il ne mesure ni les jetons ni les coûts : consultez le tableau de bord de votre fournisseur.
- ❌ Les hooks de sécurité sont une défense supplémentaire, pas un bac à sable. La vraie protection reste les permissions de l'outil et votre relecture.

**État des tests** : Claude Code est vérifié en session réelle. Cursor n'est vérifié que par analyse des fichiers, sans test dans l'interface. PHP 8.2 et la CI GitHub n'ont pas été exécutés, et l'installation depuis un vrai dépôt GitHub privé n'a pas encore été testée : **vos retours de test sont précieux**, notamment sur ces points.

---

## Aller plus loin

| | |
|---|---|
| Démarrer | [INSTALLATION](docs/installation/INSTALLATION.md) · [PRIVATE_COMPOSER](docs/installation/PRIVATE_COMPOSER.md) |
| Utiliser | [COMMANDS](docs/usage/COMMANDS.md) · [FEATURE_WORKFLOW](docs/usage/FEATURE_WORKFLOW.md) · [PROJECT_MODE](docs/usage/PROJECT_MODE.md) · [CUSTOMIZATION](docs/usage/CUSTOMIZATION.md) |
| Comprendre | [ARCHITECTURE](docs/architecture/ARCHITECTURE.md) · [CORE_DESIGN](docs/architecture/CORE_DESIGN.md) · [ADAPTER_SYSTEM](docs/architecture/ADAPTER_SYSTEM.md) · [INTEGRATION_SYSTEM](docs/architecture/INTEGRATION_SYSTEM.md) |
| État du projet | [PRODUCT_REQUIREMENTS](docs/PRODUCT_REQUIREMENTS.md) · [PROJECT_STATE](docs/PROJECT_STATE.md) · [COMPATIBILITY](docs/COMPATIBILITY.md) · [VALIDATION_REPORT](docs/VALIDATION_REPORT.md) · [SECURITY](docs/SECURITY.md) |
| Contribuer | [CONTRIBUTING](docs/development/CONTRIBUTING.md) · [RELEASING](docs/development/RELEASING.md) · [CHANGELOG](CHANGELOG.md) · [Audit de l'existant](docs/analysis/EXISTING_FRAMEWORK_AUDIT.md) |

Développement du package lui-même : `composer check` (PHPStan niveau 6, PHP-CS-Fixer, PHPUnit). Licence : propriétaire (voir [LICENSE](LICENSE)).
