# Personnalisation

## Configuration — `.agentic/config.json`

Créé à l'installation, jamais réécrit ni supprimé par `update`/`uninstall`. Modifiable à la main ou via `config set`.

```bash
vendor/bin/agentic config set budget.max_parallel_developers 1
vendor/bin/agentic config set budget.models.claude.standard '"sonnet"'
```

Les valeurs sont du JSON. Les clés évoquant des secrets sont refusées : **ne mettez jamais de jeton ici**.

Clés utiles : `budget.split_developers` (`true` : backend et frontend séparés au lieu du développeur full stack, `false` par défaut), `budget.default_tier`, `budget.models.<fournisseur>.<niveau>`, `budget.max_parallel_developers`, `budget.max_correction_cycles`, `budget.max_rejection_cycles` (retours QA/revue vers le développeur, 2 par défaut), `budget.log_retention_days`, `quality.skip` (identifiants de contrôles à ignorer). Les valeurs absentes viennent de `resources/core/policies/budget.json`. Les noms de modèles sont à vous : ils évoluent, le package ne les fige pas.

## Agents

Déposez `.agentic/agents/<id>.md` (même format que `resources/core/agents/`) : il **remplace** l'agent du même id ou en ajoute un. Relancez `install` (ou `update`) pour régénérer `.claude/agents` et `.cursor/agents`.

Gardez les prompts courts (≈ 30 lignes de sortie max) : ne dupliquez pas ce que `AGENTS.md` contient déjà.

## Workflows

`.agentic/workflows/<id>.json` remplace ou ajoute un workflow. Le moteur valide les dépendances et refuse les cycles.

## Fichiers générés

Modifiez-les librement : `update` détecte la modification et conserve votre version (rapport « conservé »). Pour récupérer la version du package : supprimez le fichier puis `update`, ou `update --force` (sauvegarde préalable).

## Journaux

`.agentic/logs/` et `.agentic/backups/` sont ignorés par Git (bloc ajouté à `.gitignore`). Les journaux sont purgés au-delà de `budget.log_retention_days` (30 par défaut).
