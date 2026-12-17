# Audit du framework agentique existant (Optibazar)

Audit en lecture seule. Rien n'a été modifié dans Optibazar. Les fichiers `.env` n'ont jamais été lus.

## Périmètre et méthode

- Projet audité : Optibazar (dépôt Git, branche `chore/agentic-workflow-bootstrap`), Laravel 13, PHP 8.4, Inertia 3 + React 19.
- Un overlay générique antérieur existe dans un dossier voisin `agentic-dev-framework-v3` ; il a été consulté comme référence, pas comme source de vérité.
- Méthode : lecture des fichiers, puis une seule vérification exécutée : `python3 -m unittest scripts/agentic/test_workflow.py` sur une **copie** de `.claude/` et `scripts/` hors du projet.
  - Résultat : 18 tests, 17 passent, 1 erreur (`FileNotFoundError` sur `database/migrations`). Cette erreur vient de ma copie partielle (le dossier n'était pas copié), pas d'un défaut avéré.
- **Non vérifié** : `quality-gate.sh` n'a pas été exécuté ; je ne peux donc pas affirmer qu'il fonctionne. Les hooks n'ont pas été exécutés dans une session Claude Code réelle.

## Inventaire et classification

Légende : **RTQ** réutilisable tel quel · **NOR** à normaliser · **AMÉ** à améliorer · **REC** à reconstruire · **OPT** spécifique Optibazar · **LAR** spécifique Laravel · **CLA** spécifique Claude Code · **CUR** spécifique Cursor.

| Composant | Constat | Classe | Traitement dans Agentic Dev |
|---|---|---|---|
| `CLAUDE.md`, `AGENTS.md` | Règles MVCA, TDD, `openapi.yaml`, Wayfinder : propres à Optibazar | OPT | Non repris. Le package injecte un **bloc** générique dans les fichiers existants |
| `.claude/settings.json` | Modèle sonnet, règles `deny`, hooks PreToolUse et SubagentStart ; le hook Stop volontairement absent | CLA, NOR | Fusion JSON non destructive (listes unies, scalaires jamais écrasés) |
| 9 agents `.claude/agents` | Frontmatter name/description/tools/model/maxTurns ; chacun finit par « réponds en 30 lignes max » | NOR, AMÉ | Définition **canonique** unique (Markdown) traduite pour Claude et Cursor ; consigne de brièveté conservée ; `maxTurns` omis (format non vérifié) |
| Commandes `audit`, `feature` | Dépendent de scripts Python et d'Optibazar | NOR | Commandes `agentic-*` génériques qui appellent `agentic resume` / `agentic task` |
| 3 skills | existing-project-audit, feature-workflow, release-readiness | NOR | Skills regénérés (feature, audit, release, bugfix, init) |
| `hooks/pretool_guard.py` | Regex deny/ask, chemins sensibles, `OPUS-JUSTIFICATION:` | REC (Python→PHP), CLA | Porté en PHP (`PreToolGuard`), politique en JSON, justification renommée `MODEL-JUSTIFICATION:` |
| `hooks/log_subagent_start.py` | Journal d'usage | REC | `BudgetManager` (JSONL local) |
| `scripts/agentic/budget_manager.py` | Limite douce 6 délégations | AMÉ | `BudgetPolicy` configurable ; rapport d'activité local uniquement |
| `scripts/agentic/baseline.py` | Baseline avec expiration 30 jours | AMÉ | Concept de rétention repris pour les journaux (30 jours) ; pas de baseline qualité en v1 |
| `scripts/agentic/quality-gate.sh` | pint, `artisan test`, `composer audit` | LAR, REC | `QualityManager` + commandes déclarées par chaque adaptateur |
| `scripts/agentic/stop_gate.py` | 3 cycles de correction | AMÉ | `TaskManager` : 3 échecs ⇒ tâche bloquée, décision humaine |
| `scripts/agentic/project_preflight.py` | Contrôles préalables | LAR | Contrôle de pré-vol de l'adaptateur Laravel |
| `.cursor/rules/*.mdc` (5) | Dont une règle React/Inertia | CUR, OPT | Règle générique `agentic-dev.mdc` + règle par adaptateur avec `globs` |
| `docs/workflow/*`, `docs/audit/*` | Documentation propre à Optibazar. `QUALITY_GAPS` : 16 erreurs PHPStan, 62 alertes `composer audit`, CI en PHP 8.3 incompatible avec le lock | OPT | Non repris ; constats laissés à l'équipe Optibazar |
| `.agentic/` (`active-task`, `agent-usage.jsonl`) | État minimal, sans missions | AMÉ | Arborescence `.agentic/` complète (missions, manifeste, config) |

## Constats transverses

1. **Non versionné.** Le `.gitignore` d'Optibazar exclut le framework : il n'a ni historique ni mise à jour possible.
2. **Python obligatoire.** Les scripts imposent Python 3 à un projet PHP.
3. **Aucun manifeste d'installation.** Impossible de distinguer fichiers du framework et fichiers de l'utilisateur : pas de mise à jour ni de désinstallation sûres.
4. **Aucune reprise de mission.** Pas d'état persistant par mission.
5. **Couplage fort** à Optibazar (MVCA, OpenAPI, Wayfinder) dans les agents.

## Ce qui a été conservé comme principes

Prompts courts et réponses bornées ; modèle de niveau intermédiaire par défaut et justification pour le premium ; au plus 3 cycles de correction ; protection des secrets et des actions destructives par hook **et** par permissions ; hooks présentés comme défense supplémentaire, jamais comme bac à sable.

## Ce qui a été volontairement écarté

Tout ce qui est propre à Optibazar (MVCA, OpenAPI, Wayfinder, règle React) : cela relève d'une personnalisation du projet (`.agentic/agents/*.md`, `.agentic/workflows/*.json`), pas du package.
