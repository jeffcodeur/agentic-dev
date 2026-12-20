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
| fullstack | fullstack-engineer | **par défaut** |
| backend | backend-engineer | `--split`, projet avec backend |
| frontend | frontend-engineer | `--split`, projet avec frontend |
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

Phases concernées : feature (`fullstack`, `backend`, `frontend`, `qa`, `final` : checks ; `qa`, `security`, `review`, `final` : livrables), bugfix (`fix`, `regression` : checks ; `diagnose`, `review` : livrables), audit et release (rapports).
Une phase à preuves ne peut pas non plus être `skipped` à la main. Sans preuves, la clôture est refusée avec la marche à suivre ; `--waive "raison"` (≥ 10 caractères) lève l'exigence et la trace dans `decisions.md`.
Les phases d'analyse/architecture/planification ne sont pas contrôlées en 1.x (les noms de livrables réels varient) ; les missions créées avant cette fonction ne sont pas bloquées.

La mission mémorise aussi la **référence Git de départ** (`base_ref`) et si l'arbre était propre : elle figure dans `brief.md` pour que la revue compare au bon point (`git diff <réf>`).

## Garde-fous

- Au plus 2 développeurs en parallèle (`budget.max_parallel_developers`).
- 3 échecs sur une tâche ⇒ `blocked`, **décision humaine** requise (`status` l'indique). `task … --status=unblock` après décision.
- Mode `--light` : réservé aux changements triviaux, justification écrite, tracée dans `decisions.md`.
- Pas de déploiement de production, migration destructive, changement de secrets, paiement réel ni fusion sur `main` sans approbation humaine.

## Retours QA / Revue vers le développeur

Quand `qa` ou `review` trouve des défauts, l'orchestrateur exécute `vendor/bin/agentic reject <mission> <phase> --target <fullstack|backend|frontend> --reason "…"` :

- la tâche de développement visée repasse à `pending` ; **toutes les tâches qui en dépendent sont invalidées** (à refaire), les autres ne sont pas touchées ;
- les rapports devenus obsolètes sont **déplacés** dans `reports/history/cycle-N/` (conservés, mais ils ne valent plus preuve) ;
- le motif, la phase, la cible, le numéro de cycle et le statut (`open` → `fixed` → `validated`) sont dans `corrections.json` ; le développeur voit le motif dans `resume` ;
- `--status failed` est **refusé sur une phase de validation** (non développeur avec un développeur en amont : qa, security, review, final, regression…) : seul `reject` ouvre une correction, `blocked` reste possible pour demander une décision humaine ;
- sans `--target`, le développeur le plus proche en amont est déduit (bugfix : `fix`, pas `diagnose`) ; backend et frontend indépendants restent ambigus → escalade ;
- une validation **Security** déjà obtenue est conservée à condition que la correction ne touche aucun chemin sensible (règles de chemins du projet et des adaptateurs, catégories de risque, config/routes/migrations/dépendances/infra) ; fichiers indéterminables ou hors Git → Security est refaite ;
- une mission ne peut pas être `completed` tant qu'une correction est ouverte, et un rejet après la validation finale la rouvre (`final` à refaire) ;
- clôturer la correction exige que **le code ait changé depuis le rejet** et un `verify` frais ;
- **2 cycles au plus par mission** (`budget.max_rejection_cycles`). Un rejet de plus, ou un rejet sans cible quand plusieurs développeurs sont possibles, **escalade** : la phase est bloquée, `reports/escalation.md` résume l'historique et la décision à prendre. Une escalade ne consomme pas de cycle ; `--allow-extra "raison"` autorise un cycle supplémentaire.

## Passation entre agents

- Chaque phase suivie d'une autre écrit `handoff/<tâche>.md` : décisions, `fichier:ligne` utiles, pièges. La suivante la lit avant d'explorer le code (`resume` l'indique).
- Limites à la clôture : note 3000 octets (`budget.max_handoff_bytes`), `DESIGN.md` et `IMPLEMENTATION_PLAN.md` 8000 octets (`budget.max_design_bytes`). `0` désactive ; `--waive "raison"` accorde une dérogation tracée.
- Petit changement : `/agentic-feature` ajoute de lui-même `--light` et le signale ; jamais pour un schéma de base, l'authentification, les droits, le paiement ou des données personnelles.
