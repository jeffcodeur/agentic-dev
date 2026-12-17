# Workflow « feature »

```bash
vendor/bin/agentic feature "Ajouter un panier d'achat"
```

Crée `.agentic/missions/<id>/` (`brief.md`, `state.json`, `tasks.json`, `decisions.md`, `reports/`, `artifacts/`) et affiche la prochaine action.

## Phases

| Phase | Agent | Condition |
|---|---|---|
| analysis | business-analyst | — |
| architecture | software-architect | — |
| planning | orchestrator | — |
| backend | backend-engineer | projet avec backend |
| frontend | frontend-engineer | projet avec frontend |
| qa | qa-engineer | — |
| security | security-engineer | si sensible (`--security`) |
| review | code-reviewer | — |
| final | orchestrator | — |

Une phase non applicable est marquée `skipped` avec sa raison.

## Déroulé avec Claude Code

1. `/agentic-feature Ajouter un panier d'achat` (ou la commande ci-dessus puis ouvrir Claude Code).
2. L'orchestrateur lit `vendor/bin/agentic resume`, délègue la prochaine tâche à l'agent concerné, puis rapporte : `vendor/bin/agentic task <mission> <tâche> --status=done --summary="…"`.
3. Interrompu ? `/agentic-resume` ou `vendor/bin/agentic resume` reprend aux tâches restantes.

## Déroulé avec Cursor

Même principe : ouvrez le projet, choisissez l'agent depuis `.cursor/agents/` ou la commande `/agentic-feature`. Voir la réserve de format dans [INTEGRATION_SYSTEM](../architecture/INTEGRATION_SYSTEM.md).

## Preuves exigées pour clôturer

Chaque phase peut déclarer `requires` dans son workflow JSON :

| Valeur | Condition pour `task … --status=done` |
|---|---|
| `checks` | Un `vendor/bin/agentic verify <mission> <tâche>` récent, **sans échec**, avec **au moins un contrôle réellement exécuté** (tout « skipped » ne compte pas), et portant sur le **code actuel** (empreinte Git ; hors Git : postérieur au démarrage de la tâche) |
| `deliverables` | Chaque livrable `.md` déclaré (ex. `reports/qa.md`) existe, non vide, dans le dossier de la mission |

Phases concernées : feature (`backend`, `frontend`, `qa`, `final` : checks ; `qa`, `security`, `review`, `final` : livrables), bugfix (`fix`, `regression` : checks ; `diagnose`, `review` : livrables), audit et release (rapports).
Une phase à preuves ne peut pas non plus être `skipped` à la main. Sans preuves, la clôture est refusée avec la marche à suivre ; `--waive "raison"` (≥ 10 caractères) lève l'exigence et la trace dans `decisions.md`.
Les phases d'analyse/architecture/planification ne sont pas contrôlées en 1.x (les noms de livrables réels varient) ; les missions créées avant cette fonction ne sont pas bloquées.

La mission mémorise aussi la **référence Git de départ** (`base_ref`) et si l'arbre était propre : elle figure dans `brief.md` pour que la revue compare au bon point (`git diff <réf>`).

## Garde-fous

- Au plus 2 développeurs en parallèle (`budget.max_parallel_developers`).
- 3 échecs sur une tâche ⇒ `blocked`, **décision humaine** requise (`status` l'indique). `task … --status=unblock` après décision.
- Mode `--light` : réservé aux changements triviaux, justification écrite, tracée dans `decisions.md`.
- Pas de déploiement de production, migration destructive, changement de secrets, paiement réel ni fusion sur `main` sans approbation humaine.
