# Publier une version

1. `composer check` doit être vert.
2. Mettre à jour `src/Version.php` (`CURRENT`) et, **si le contenu des fichiers générés change**, `TEMPLATES`. Si le format du manifeste change : `MANIFEST_SCHEMA` + une migration dans `ManifestMigrator`.
3. Compléter `CHANGELOG.md` (nouvelle section datée).
4. Vérifier l'installation réelle (voir CONTRIBUTING) sur un Laravel et un Symfony jetables.
5. Étiqueter : `git tag vX.Y.Z && git push origin vX.Y.Z`. Composer lit la version depuis le tag Git ; ne mettez pas de champ `version` dans `composer.json`.
6. Les consommateurs mettent à jour avec `composer update` puis `agentic update`.

## SemVer appliqué

- **Majeur** : changement de format du manifeste ou de `.agentic/`, retrait d'une commande, comportement par défaut plus restrictif.
- **Mineur** : nouvel agent/adaptateur/commande/option.
- **Correctif** : correction sans changement de format.

`.gitattributes` exclut tests et outillage des archives `composer`.
