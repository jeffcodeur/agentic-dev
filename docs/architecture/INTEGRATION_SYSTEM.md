# Système d'intégrations

Une intégration transforme les agents canoniques et les workflows en fichiers pour un outil. Trois existent : `shared`, `claude`, `cursor`. `shared` est **toujours** inclus ; `claude` et `cursor` fonctionnent chacun seuls.

## Modes de fichiers (`GeneratedFile`)

| Mode | Usage | Mise à jour | Désinstallation |
|---|---|---|---|
| `managed` | Fichier entièrement géré (agents, commandes, règles) — hash sha256 au manifeste | Écrase seulement si le fichier n'a pas été modifié | Supprime seulement s'il n'a pas été modifié |
| `block` | Bloc balisé dans un fichier partagé (`CLAUDE.md`, `AGENTS.md`, `.gitignore`) | Remplace le bloc, le reste est intact | Retire le bloc ; supprime le fichier s'il a été créé par le package et qu'il est vide |
| `json` | Fusion dans `.claude/settings.json` | Listes unies, scalaires utilisateur jamais écrasés | Retire uniquement les entrées du package |
| `seed` | `.agentic/config.json` | Créé s'il manque, jamais réécrit | Jamais supprimé |

Marqueurs : `<!-- agentic-dev:begin/end -->` (Markdown) ou `# agentic-dev:begin/end` (`.gitignore`).

## Claude Code

`CLAUDE.md` (bloc avec `@AGENTS.md`), `.claude/agents/*.md`, `.claude/skills/<nom>/SKILL.md`, `.claude/commands/*.md`, `.claude/settings.json` (règles `deny` pour `.env`, `rm -rf`, force push ; hook `PreToolUse` → `vendor/bin/agentic hook:pretool`).

Traduction des agents : outils `Read, Grep, Glob, Edit, Write, Bash` ; alias de modèle issu de `budget.models.claude.<niveau>`. `maxTurns` est **volontairement omis** : champ non vérifié.

## Cursor

`.cursor/rules/agentic-dev.mdc` (`alwaysApply`), une règle `.mdc` par adaptateur avec `globs`, `.cursor/agents/*.md`, `.cursor/commands/*.md`.

> **Statut de vérification (2026-12-17).**
> - **Claude Code 2.1.331 : vérifié en session réelle** (`claude -p`, événement d'initialisation) : les 10 agents, les 5 commandes slash et les 5 skills sont reconnus ; une mission réelle a déroulé Business Analyst → Architecte → Planification avec persistance, puis reprise dans une nouvelle session ; le hook a bloqué `cat .env` et une délégation premium sans justification. Voir `docs/VALIDATION_REPORT.md`.
> - **Cursor 3.20.21 : vérifié par analyse statique uniquement.** Le code de l'application installée lit bien `.cursor/agents` (champs `name`, `description`, `model: inherit`, `readonly`, `is_background`), `.cursor/commands/*.md`, `.cursor/rules/*.mdc` (`description`, `globs` en chaîne, `alwaysApply: true|false`), et charge aussi `.claude/commands` et `.claude/skills`. **Aucun test fonctionnel dans l'interface de Cursor n'a été exécuté** (pas de mode agent en ligne de commande ; interface non pilotable ici). À valider à la main avant de s'y fier.
> - Conséquence à connaître : si les deux intégrations sont installées, Cursor voit les commandes `agentic-*` deux fois (`.cursor/commands` et `.claude/commands`).

## Ajouter une intégration

Implémenter `Integrations/Contracts/Integration` (`id()`, `label()`, `files(IntegrationContext)`) et l'ajouter à `IntegrationRegistry::defaults()`. Ne jamais écrire sur le disque depuis l'intégration.
