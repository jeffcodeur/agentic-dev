# Commandes

Forme standalone : `vendor/bin/agentic <cmd>`. Forme Laravel : `php artisan agentic:<cmd>`. Toutes acceptent `--project=<dossier>` (ou la variable `AGENTIC_PROJECT`). Sans option, le projet est trouvé en remontant jusqu'à `.agentic/`, sinon `composer.json`.

**Aucune commande ne pilote Claude Code ni Cursor et aucune ne lance de modèle.** Elles créent des fichiers et affichent quoi lancer.

| Commande | Rôle | Options |
|---|---|---|
| `install` | Installe les fichiers | `-i claude|cursor|all`, `--dry-run`, `--force` |
| `update` | Met à jour en préservant vos fichiers | `--dry-run`, `--force` |
| `uninstall` | Retire ce que le package a installé | `--dry-run`, `--force`, `--purge-state`, `-y` |
| `doctor` | Diagnostic : PHP, pile, manifeste, fichiers, outils (`claude`, `cursor` facultatifs) | — |
| `feature "<desc>"` | Mission de fonctionnalité | `--light --justification="…"`, `--split`, `--no-backend`, `--no-frontend`, `--security` |
| `bugfix "<desc>"` | Mission de correction | idem |
| `audit` | Mission d'audit en lecture seule | — |
| `init` | Cartographie d'un projet | — |
| `release` | Préparation de release | — |
| `status` | Missions, avancement, prochaine action | `--json` |
| `resume [id]` | Tâches restantes (défaut : dernière mission active) | — |
| `task <mission> <tâche>` | Rapporte l'état d'une tâche (utilisé par les agents) | `--status=in_progress|done|failed|blocked|skipped|unblock`, `--summary` (obligatoire sauf `in_progress`), `--waive="raison"` (dérogation aux preuves, ≥ 10 caractères, tracée dans `decisions.md`) |
| `check` | Lance les contrôles qualité déclarés (sans rien enregistrer) | `--only=<id>`, `--list` |
| `reject <mission> <phase>` | Une phase de validation (QA, revue) renvoie le travail au développeur : rouvre la tâche ciblée, invalide les tâches aval, archive les rapports (`reports/history/cycle-N/`). Sans cible claire ou au-delà de la limite : escalade humaine (`reports/escalation.md`), code de sortie ≠ 0 | `--reason` (obligatoire), `--target=<tâche>`, `--allow-extra="raison"` |
| `risk <mission>` | Consulte le risque de sécurité, en lecture seule et sans IA : dernier verdict (`required`, `unknown`, `none_detected`) et ses raisons, fichiers modifiés, mentions écartées, sources incomplètes, dérogations (actives ou invalidées), réévaluations et décisions liées. Lit `risk.json` et `decisions.md` ; ne réévalue rien | `--history` (toutes les réévaluations), `--json` |
| `verify <mission> [tâche]` | Lance les contrôles qualité **et enregistre la preuve** dans `evidence.jsonl` ; avec une tâche, dit si ses preuves sont réunies. Code de sortie ≠ 0 si un contrôle échoue ou si aucun n'a pu s'exécuter | `--only=<id>` |
| `approve` | `list`, `request`, `grant <id> --by=<nom>`, `deny <id> --by=<nom>` | `--mission` |
| `config [get|set] [clé] [valeur-json]` | Lit/modifie `.agentic/config.json` ; refuse les clés contenant token, secret, password, api_key, credential | — |
| `project <fichier>` | Project Mode : crée une mission de projet depuis un cahier des charges (`.md`, `.markdown`, `.txt`, 500 Ko au plus, UTF-8 ; secrets masqués dans la copie). Phases : analyse → architecture → modules. S'arrête au plan, aucun développement. Voir [PROJECT_MODE](PROJECT_MODE.md) | `--text="…"` (au lieu du fichier), `--title` |
| `project:expand <mission>` | Crée une mission `feature` par module du `MODULES.json` validé, **dans l'ordre des dépendances** : seules les missions dont les dépendances sont terminées sont créées ; relancez-la après chaque module terminé. Revalide `MODULES.json` à chaque exécution (même si la phase a été close avec `--waive`). Idempotente : aucun doublon, reprise après interruption. Mode `light` (analyse et architecture déjà faites) | — |
| `project:status <mission>` | Avancement du projet, en lecture seule et sans IA : phases, modules, exigences, dépendances, missions filles et leur avancement, modules prêts ou en attente (et pourquoi), avertissements de validation et de sécurité | `--json` |
| `hook:pretool` | Interne : hook Claude Code (lit du JSON sur stdin) | — |

Codes de sortie : `0` succès ; `1` erreur ou conflit.
