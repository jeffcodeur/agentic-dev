# Conception du Core

| Composant | Responsabilité | Fichier |
|---|---|---|
| AgentRegistry | Agents canoniques (Markdown + front matter), surcharge projet, refus des doublons | `Core/Agents/AgentRegistry.php` |
| WorkflowEngine | Charge les workflows JSON, valide (dépendances, cycles), calcule les phases applicables | `Core/Workflow/` |
| TaskManager | Statuts `pending/in_progress/done/failed/blocked/skipped`, cycles de correction | `Core/Tasks/TaskManager.php` |
| Orchestrator | Crée une mission, choisit les tâches prêtes, enregistre les rapports, produit le texte de reprise | `Core/Orchestration/Orchestrator.php` |
| ProjectAnalyzer | Détecte langage, framework, présence backend/frontend, outils | `Detection/ProjectAnalyzer.php` |
| StateManager | Persiste `state.json`, `tasks.json`, `brief.md`, `decisions.md`, `PROJECT_STATE.md` | `Core/State/StateManager.php` |
| BudgetManager | Niveaux de modèles, justification du premium, journal d'activité local | `Core/Budget/` |
| QualityManager | Exécute **uniquement** les contrôles déclarés par les adaptateurs | `Core/Quality/` |
| ApprovalManager | Règles de commande et de chemin, registre d'approbations | `Core/Approval/` |

## Agent canonique

Front matter minimal : `id`, `name`, `description`, `tier` (`economy|standard|premium`), `tools` abstraits (`read|search|edit|execute`), `max_turns`, `responsibilities`, `skills`, `deliverables`, `developer`. Le corps est le prompt, court, avec la règle « 30 lignes maximum ».

## Workflow

JSON : `id`, `phases[]` avec `id`, `agent`, `title`, `depends_on`, `when` (optionnel : `has_backend`, `has_frontend`, `security_sensitive`), `deliverables`, `gate`. Une phase non applicable est marquée `skipped` avec sa raison ; `skipped` compte comme satisfait.

Le mode **light** (feature seulement) saute analyse et architecture ; il exige une justification d'au moins 10 caractères, consignée dans `decisions.md`.

## Règles de l'orchestrateur

- L'identifiant d'une tâche est celui de sa phase.
- Au plus `max_parallel_developers` (défaut 2) développeurs `in_progress`.
- Un échec incrémente `attempts` ; à 3, la tâche passe `blocked` et la mission demande une **décision humaine**.
- `refresh()` recalcule statut (`active|blocked|completed`), phase, bloqueurs et prochaine action après chaque rapport.

## Budget

Les noms de modèles ne sont jamais codés en dur : `budget.models.<fournisseur>.<niveau>` dans la configuration. Un modèle dont le nom correspond à `premium_patterns` exige une justification d'au moins 15 caractères. Le journal `.agentic/logs/usage.jsonl` est purgé au-delà de 30 jours. C'est un **rapport d'activité local**, pas un relevé de jetons ni de coût.

## Approbations

Politique `resources/core/policies/approval.json` + chemins sensibles des adaptateurs. Décisions `deny` (bloqué) ou `ask` (approbation humaine). `approve grant|deny` exige l'identité de l'approbateur (`--by`) ; la commande `approve` est elle-même soumise à approbation dans le hook.
