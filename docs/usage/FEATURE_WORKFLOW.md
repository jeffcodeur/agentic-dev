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

## Garde-fous

- Au plus 2 développeurs en parallèle (`budget.max_parallel_developers`).
- 3 échecs sur une tâche ⇒ `blocked`, **décision humaine** requise (`status` l'indique). `task … --status=unblock` après décision.
- Mode `--light` : réservé aux changements triviaux, justification écrite, tracée dans `decisions.md`.
- Pas de déploiement de production, migration destructive, changement de secrets, paiement réel ni fusion sur `main` sans approbation humaine.
