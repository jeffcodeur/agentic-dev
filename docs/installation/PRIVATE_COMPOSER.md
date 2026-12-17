# Distribuer le package en privé avec Composer

Aucun compte ni organisation GitHub n'est supposé : remplacez `<owner>` et `<repo>` par les vôtres.

## 1. Choisir le nom du package

Dans `composer.json` du package, remplacez `"name": "vendor/agentic-dev"` par `"<votre-vendor>/agentic-dev"` (minuscules). Le namespace PHP `AgenticDev\` n'a pas besoin de changer.

## 2. Publier dans un dépôt GitHub privé

```bash
git init && git add -A && git commit -m "Agentic Dev 1.0.0"
gh repo create <owner>/<repo> --private --source=. --push
git tag v1.0.0 && git push origin v1.0.0
```

(Ces commandes publient du code : à exécuter vous-même, en connaissance de cause.)

## 3. Déclarer le dépôt dans le projet consommateur

```json
{
  "repositories": [
    { "type": "vcs", "url": "git@github.com:<owner>/<repo>.git" }
  ]
}
```

```bash
composer require --dev <votre-vendor>/agentic-dev:^1.0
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
- **Dépôt « path »** (développement local) : `{"type":"path","url":"../agentic-dev","options":{"symlink":false}}`. C'est ce qui a été utilisé pour tester l'installation réelle ; après modification du package, lancez `composer reinstall <vendor>/agentic-dev`, car la copie n'est pas rafraîchie automatiquement.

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

- **Un vrai dépôt GitHub privé** : aucun n'existe ; ni SSH, ni jeton OAuth GitHub, ni `gh` (absent de la machine) n'ont été testés.
- Le **nom définitif** du package : `vendor/agentic-dev` est un placeholder ; c'est à vous de choisir `<votre-vendor>/agentic-dev`.
- Satis / Private Packagist.

## Avant de publier

1. Choisir le nom définitif, le mettre dans `composer.json`.
2. Remplacer `LICENSE` par la licence voulue.
3. Créer le dépôt privé et pousser (actions externes, à faire par vous ou sur votre autorisation explicite).
4. Poser le tag `v1.0.0` **après** la validation manuelle Cursor (voir `docs/VALIDATION_REPORT.md`).
