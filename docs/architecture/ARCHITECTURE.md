# Architecture

```
┌──────────────────────── CLI ─────────────────────────┐
│  vendor/bin/agentic *      php artisan agentic:*      │   une seule implémentation (AgenticCommand)
└───────────────┬───────────────────────────────────────┘
                │
         ┌──────▼──────┐        ┌────────────────┐
         │   Agentic   │───────▶│  Installation  │  manifeste, conflits, sauvegardes
         │ (assemblage)│        └───────▲────────┘
         └──┬───────┬──┘                │ GeneratedFile[]
            │       │            ┌──────┴────────┐
            │       └───────────▶│ Intégrations  │  shared · claude · cursor
            │                    └──────▲────────┘
     ┌──────▼──────────────────────────┴───────┐
     │ Core : Agents · Workflow · Tasks ·       │  aucune dépendance framework / IA
     │ Orchestrator · State · Budget · Quality  │
     │ · Approval                               │
     └──────▲───────────────────────────────────┘
            │
     ┌──────┴──────┐
     │  Adaptateurs│  php · laravel · symfony (détection + commandes qualité)
     └─────────────┘
```

## Principes

1. **Le Core ignore les outils.** Il manipule des agents canoniques, des workflows, des tâches et des états. Rien n'y mentionne Claude, Cursor, Laravel ou Symfony.
2. **Les intégrations traduisent.** Une intégration reçoit le Core et produit une liste de `GeneratedFile`. Elle ne touche pas au disque.
3. **L'installateur est le seul à écrire** dans les fichiers du projet (hors `.agentic/` géré par `StateManager`).
4. **Pas de lancement de modèle.** L'orchestrateur décide *quoi faire ensuite* ; c'est l'humain, via Claude Code ou Cursor, qui exécute.
5. **Tout état est un fichier** lisible (`.agentic/`), ce qui rend la reprise triviale.

## Répertoires

| Chemin | Rôle |
|---|---|
| `src/Core/` | Les neuf composants du Core |
| `src/Detection/` | `ProjectAnalyzer` et résultat d'analyse |
| `src/Adapters/` | PHP, Laravel, Symfony |
| `src/Integrations/` | Shared, ClaudeCode, Cursor |
| `src/Installation/` | Manifeste, `Installer`, `JsonPatch`, `BlockEditor` |
| `src/Console/` | Commandes Symfony Console, `ApplicationFactory` |
| `src/Providers/` | Service provider Laravel (auto-découverte) |
| `src/Hooks/` | `PreToolGuard` |
| `resources/core/` | Agents, workflows et politiques livrés |
| `.agentic/` (projet cible) | Configuration, manifeste, missions, journaux |

## Compatibilité Symfony

`symfony/console` 6.4 → 8.x. `Application::add()` a été supprimé en 8.0 : `ApplicationFactory` utilise `addCommand()` quand il existe. Découvert en installant le package dans un vrai Laravel 13.
