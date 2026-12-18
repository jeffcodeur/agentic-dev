# Project Mode

À partir d'un cahier des charges, Agentic Dev produit l'analyse, l'architecture et un **découpage en modules** validé par le code, puis crée une mission `feature` par module. Project Mode **s'arrête au plan** : le développement se fait module par module, avec le workflow `feature` existant. Aucune commande ne lance de modèle : vous lancez les agents dans Claude Code ou Cursor.

## Parcours

```text
project → (agents) → validate → relecture → project:expand → (agents) → project:status → project:expand → …
```

1. **Créer le projet.** `vendor/bin/agentic project cahier.md` (ou `--text="…"`). Markdown ou texte brut, 500 Ko au plus, 50 mots au moins ; les secrets probables sont masqués dans la copie stockée (`.agentic/missions/<id>/spec/`). Notez l'identifiant de la mission.
2. **Analyse, architecture, modules.** Dans Claude Code ou Cursor : `/agentic-resume <mission>`. Les agents produisent, dans `artifacts/` : `PRD.md` (exigences `REQ-001…`), `BUSINESS_RULES.md`, `OPEN_QUESTIONS.md`, `ARCHITECTURE.md`, `MODULES.md` et `MODULES.json`. Seule l'analyse lit le cahier des charges en entier.
3. **Valider.** `vendor/bin/agentic project:status <mission>` (lecture seule) affiche l'état du découpage et, s'il est invalide, la liste des erreurs de `MODULES.json` à corriger (voir le contrat ci-dessous). La clôture de la phase (`vendor/bin/agentic task <mission> modules --status done --summary "…"`) est refusée tant que le découpage est invalide.
4. **Relire.** Un humain relit `MODULES.md`, `OPEN_QUESTIONS.md` et les modules sensibles pour la sécurité (🔒 dans `project:status`), puis clôture la phase.
5. **Créer les missions.** `vendor/bin/agentic project:expand <mission>`. Seuls les modules dont les dépendances sont **terminées** reçoivent leur mission (au premier lancement : ceux sans dépendance).
6. **Développer un module.** `/agentic-resume <mission-du-module>` : workflow `feature` en mode `light` (analyse et architecture déjà faites), avec ses contrôles, preuves, boucles de correction et validation Security habituels.
7. **Suivre.** `vendor/bin/agentic project:status <mission>` (`--json` disponible) : avancement global, modules prêts ou en attente et pourquoi, avertissements.
8. **Débloquer la suite.** Quand des missions de modules sont terminées, relancez `project:expand <mission>` pour créer la vague suivante. Répétez 6 → 8.

## Contrat `MODULES.json` (schéma 1)

```json
{ "schema": 1, "modules": [ {
  "id": "catalog",
  "title": "Catalogue produits",
  "goal": "Gérer les produits et leurs prix",
  "depends_on": [],
  "files_scope": ["src/Catalog/**"],
  "acceptance_criteria": ["Un produit sans prix est refusé avec une erreur 422"],
  "requirements": ["REQ-001"],
  "security_sensitive": false
} ] }
```

- `id` : `^[a-z][a-z0-9-]{1,40}$`, unique. `title` 3–120, `goal` 10–500 caractères.
- `files_scope` : 1 à 20 zones relatives (pas de `..`, de chemin absolu ni de joker en premier segment). Deux modules indépendants ne peuvent pas partager de fichiers : déclarez une dépendance ou redécoupez.
- `acceptance_criteria` : 1 à 20, vérifiables, 15 à 300 caractères, sans doublon.
- `requirements` : REQ du PRD ; **tous** les REQ du PRD doivent être couverts, aucun REQ inconnu.
- `security_sensitive` : obligatoire. Le code peut le durcir (authentification, paiement, secrets…), jamais l'assouplir.
- `depends_on` et `workflow` (workflows de type `feature`) : facultatifs. 50 modules au plus ; clés inconnues refusées ; dépendances inconnues ou circulaires refusées.

## Garanties

- **Pas de doublon** : relancer `project:expand` ne recrée rien (registre `expansion.json` + repère `[project:<mission>/<module>]` dans la description ; reprise après interruption).
- **Ordre strict** : une mission n'existe que lorsque ses dépendances sont terminées.
- **Pas de contournement** : `project:expand` revalide `MODULES.json` à chaque exécution, même si la phase a été close avec `--waive` ou si le fichier a été modifié depuis.
- **Économie de contexte** : chaque mission de module reçoit son objectif, ses REQ, ses critères, sa zone de fichiers, ses dépendances et des renvois vers `ARCHITECTURE.md` et `PRD.md` ; elle ne relit pas le cahier des charges.

## Limites connues

- Une mission de module bloquée ou échouée bloque ses dépendants ; il n'y a pas de contournement.
- Un module modifié après la création de sa mission n'est pas mis à jour (avertissement) ; un module retiré garde sa mission.
- La zone de fichiers est indicative dans la mission du module.
- Le verrou d'expansion protège contre les exécutions simultanées sur une même machine, pas sur un disque réseau partagé.
