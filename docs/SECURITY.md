# Sécurité

Ce document décrit ce que le package protège, comment, et ce qu'il **ne** protège **pas**.

## Modèle

Agentic Dev écrit des fichiers dans un projet et fournit un hook de garde. Il ne lance aucun modèle, n'ouvre aucune connexion réseau et ne lit jamais les fichiers `.env`.

## Protections et preuves

| Risque | Protection | Vérifié par |
|---|---|---|
| Écriture hors du projet (`..`, chemin absolu, octet nul) | `Fs::safePath` | `tests/Security` |
| Évasion par lien symbolique (`.claude/`, `.agentic/`, sous-dossier) | `Fs::safePath` refuse, rien n'est écrit dehors | `tests/Security` + essai manuel |
| Écrasement d'un fichier utilisateur | Manifeste + empreintes ; conflit ⇒ non touché ; `--force` explicite | `tests/Integration`, test réel `pres` |
| Perte à l'écrasement | Sauvegarde préalable dans `.agentic/backups/<date>/` (ignoré par Git) | idem |
| Désinstallation destructive | Ne retire que blocs, entrées JSON et fichiers non modifiés ; `.agentic/` conservé sauf `--purge-state --yes` | idem |
| Secrets dans les rapports | `Redactor` masque jetons (`sk-…`, `ghp_…`, `AKIA…`, `Bearer …`), clés privées, `password=…` dans résumés de tâche, décisions, descriptions ; `config set` refuse clés et valeurs secrètes | `tests/Security` |
| Lecture des secrets par l'agent | Règles `deny` `Read(./.env*)` dans `settings.json` + hook sur Bash/Read/Write | session Claude Code réelle (`cat .env` refusé) |
| Commandes destructives | Hook : `rm -rf` (y compris `sudo`, chemin absolu, `bash -c`), force push, `migrate:fresh`, `db:wipe`, `terraform destroy`, production → **deny** ; `composer/npm install`, migrations, `curl \| sh`, `chmod 777`, `git push` → **ask** | `tests/Security`, session réelle |
| Modèle premium sans justification | Hook sur l'outil `Task` **et** `Agent` : seule une ligne `MODEL-JUSTIFICATION: <≥ 15 car.>` vaut justification | session Claude Code réelle |

## Ce qui n'est PAS protégé

- **Le hook n'est pas un bac à sable.** Il filtre des motifs de commandes. Un agent peut contourner une regex (interpréteur, encodage, script écrit puis exécuté, variable). Exemples non couverts : `eval "$(echo cm0gLXJm | base64 -d)"`, un script `.sh` créé puis lancé.
- Le hook **échoue ouvert** : entrée illisible ou erreur ⇒ l'action passe (pour ne pas bloquer le travail). Ne vous reposez pas sur lui seul.
- **Les sauvegardes peuvent contenir des secrets** (ex. un `settings.json` avec `env`). Elles sont ignorées par Git, mais lisibles par votre utilisateur système.
- **Le masquage est heuristique** : un secret sans forme reconnaissable (mot de passe libre sans `password=`) n'est pas détecté.
- **`.agentic/` peut contenir du code métier** (briefs, analyses) : décidez de le versionner ou non ; ne l'exposez pas publiquement.
- **Aucun contrôle de quota ni de coût** fournisseur.
- Un fichier `.claude/settings.json` ré-écrit par le package est ré-indenté (JSON équivalent, mise en forme différente).

## Recommandations

1. `install --dry-run` avant toute installation sur un projet existant.
2. Gardez les permissions de l'outil (Claude Code, Cursor) restrictives ; le hook vient **en plus**.
3. N'ajoutez jamais de jeton dans `.agentic/config.json` ni dans `composer.json` ; utilisez `COMPOSER_AUTH` ou `~/.composer/auth.json`.
4. Relisez `.agentic/backups/` avant de les supprimer ou de les partager.
