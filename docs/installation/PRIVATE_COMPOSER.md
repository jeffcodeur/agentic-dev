# Distribuer le package en privé avec Composer

Le dépôt privé est `https://github.com/jeffcodeur/agentic-dev`. Les commandes ci-dessous sont à copier telles quelles.

## 1. Choisir le nom du package

Le nom est déjà défini dans `composer.json` : `"name": "jeffcodeur/agentic-dev"` (minuscules, forme `propriétaire/nom` exigée par Composer). Le namespace PHP `AgenticDev\` n'a pas besoin de changer.

## 2. Publier une nouvelle version (mainteneur)

```bash
git push origin main
```

Aucun tag stable n'est encore publié : le tag `v1.0.0` sera posé après la validation manuelle de Cursor.

## 3. Déclarer le dépôt dans le projet consommateur

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/jeffcodeur/agentic-dev.git" }
  ]
}
```

```bash
composer require --dev jeffcodeur/agentic-dev:dev-main
```

## 4. Authentification

- **SSH** : une clé SSH autorisée sur le dépôt suffit en local.
- **HTTPS + jeton** : créez un jeton GitHub à portée minimale (lecture du dépôt), puis :
  ```bash
  composer config --global github-oauth.github.com <TOKEN>
  ```
  Le jeton est stocké dans `~/.composer/auth.json`. **Ne le placez jamais** dans `composer.json` du projet ni dans Git.
- **CI** : variable secrète `COMPOSER_AUTH` = `{"github-oauth": {"github.com": "<TOKEN>"}}`.

## 5. Alternatives

- **Satis** ou **Private Packagist** : miroir privé, utile pour plusieurs équipes.
- **Dépôt « path »** (développement local) : `{"type":"path","url":"../agentic-dev","options":{"symlink":false}}`. C'est ce qui a été utilisé pour tester l'installation réelle ; après modification du package, lancez `composer reinstall jeffcodeur/agentic-dev`, car la copie n'est pas rafraîchie automatiquement.

## Ce qui a été vérifié (scénario local, 2026-12-17)

Sous le nom d'essai `acme-test/agentic-dev`, dans un dépôt Git copié hors du projet :

| Vérification | Résultat |
|---|---|
| Dépôt VCS distant (dépôt Git nu en `file://`) avec tags `v1.0.0-rc1` et `v1.0.0` | `composer require --dev acme-test/agentic-dev:^1.0` installe `v1.0.0` ; `1.0.0-rc1` n'est installable que demandé explicitement |
| Fonctionnement après installation | `vendor/bin/agentic doctor` OK |
| Archive `git archive` (ce que Composer télécharge depuis GitHub) | `tests/`, `.github/`, `phpunit.xml`, `phpstan.neon` exclus (`.gitattributes`) ; 146 fichiers |
| Dépôt Composer HTTP avec authentification Basic (`curl` sans identifiants : **401**, avec : 200) | Installation réussie avec `COMPOSER_AUTH` ; le mot de passe n'apparaît ni dans `composer.json` ni dans `composer.lock` |
| Même dépôt, sans identifiants | `composer require` échoue (le message exact n'a pas été capturé) |

## Non vérifié

- **Dépôt GitHub privé** : installation `dev-main` en HTTPS vérifiée depuis le compte propriétaire (2026-12-18). Non vérifiés : le parcours d'un invité avec jeton en lecture seule, et SSH.
- Le nom du package est `jeffcodeur/agentic-dev` (défini) ; le dépôt privé GitHub existe.
- Satis / Private Packagist.

## Avant la première version stable

1. Remplacer `LICENSE` par la licence voulue.
2. Poser le tag `v1.0.0` **après** la validation manuelle Cursor (voir `docs/VALIDATION_REPORT.md`).
