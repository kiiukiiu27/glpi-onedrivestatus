# Publier OneDrive Status sur le Marketplace GLPI

Ce guide part du dossier `onedrivestatus` fourni (sources complètes) et de l'archive
`glpi-onedrivestatus-1.0.0.tar.bz2` (archive de release, déjà testée sur GLPI 10.0.28 et 11.0.14).

Compter : 1 h pour les étapes 1 à 5, puis l'attente des validations par Teclib (non garantie).

## 1. Créer le dépôt GitHub

1. Connectez-vous à GitHub et créez un dépôt **public** nommé `glpi-onedrivestatus`, sans README ni licence
   (ils sont déjà dans les sources).
2. Les fichiers pointent vers `https://github.com/kiiukiiu27/glpi-onedrivestatus`. Si votre compte GitHub
   ne s'appelle pas `kiiukiiu27`, remplacez-le partout (dans le dossier des sources) :

   ```bash
   grep -rl "kiiukiiu27/glpi-onedrivestatus" . | xargs sed -i "s#kiiukiiu27/glpi-onedrivestatus#VOTRE-COMPTE/glpi-onedrivestatus#g"
   ```

   Pensez aussi au champ `author` de `setup.php` et à la balise `<author>` de `onedrivestatus.xml`
   si vous voulez un autre nom d'auteur.

## 2. Envoyer les sources

Depuis le dossier `onedrivestatus` :

```bash
git init -b main
git add .
git commit -m "OneDrive Status 1.0.0"
git remote add origin https://github.com/VOTRE-COMPTE/glpi-onedrivestatus.git
git push -u origin main
```

(Sans Git en ligne de commande : sur la page du dépôt, « uploading an existing file », puis glisser
tout le contenu du dossier, y compris `locales`, `templates`, `screenshots`, etc.)

## 3. Créer la release 1.0.0

1. Sur GitHub : **Releases > Draft a new release**.
2. Tag : `1.0.0` (exactement, sans « v »), titre : `1.0.0`.
3. Description : copier la section 1.0.0 de `CHANGELOG.md`.
4. Joindre le fichier **`glpi-onedrivestatus-1.0.0.tar.bz2`** (ou le reconstruire avec `tools/build_release.sh`
   si vous avez modifié les sources à l'étape 1).
5. Publier.

Vérifiez que ces adresses s'ouvrent dans un navigateur non connecté :

- `https://raw.githubusercontent.com/VOTRE-COMPTE/glpi-onedrivestatus/main/onedrivestatus.xml`
- `https://raw.githubusercontent.com/VOTRE-COMPTE/glpi-onedrivestatus/main/onedrivestatus.png`
- `https://github.com/VOTRE-COMPTE/glpi-onedrivestatus/releases/download/1.0.0/glpi-onedrivestatus-1.0.0.tar.bz2`

## 4. Soumettre au catalogue

1. Créez un compte sur **https://plugins.glpi-project.org** (lien d'inscription en haut de page).
2. Sur la page de soumission d'un plugin, collez l'URL **raw** du fichier XML (la première adresse
   ci-dessus, pas la page GitHub du fichier).
3. L'équipe GLPI reçoit la demande, vérifie le plugin et le XML, puis le publie dans le catalogue.

## 5. Demander l'ajout au Marketplace

Être dans le catalogue ne suffit pas. Une fois le plugin visible sur plugins.glpi-project.org,
écrivez à **glpi@teclib.com** :

> Objet : Demande d'ajout au Marketplace – plugin OneDrive Status (onedrivestatus)
>
> Bonjour,
>
> Le plugin OneDrive Status (clé `onedrivestatus`) est publié dans le catalogue :
> (lien de la fiche du plugin dans le catalogue)
> Dépôt : https://github.com/VOTRE-COMPTE/glpi-onedrivestatus
>
> Il permet de visualiser l'état de connexion et de synchronisation du client OneDrive des postes,
> à partir de rapports envoyés par l'API REST de GLPI, avec un import Microsoft Graph facultatif.
>
> Compatibilité : GLPI 10.0.11+ et 11.0 (testé sur 10.0.28 et 11.0.14).
> Points techniques : requêtes via l'itérateur de base de données GLPI, gabarits Twig, droits vérifiés
> dans tous les fichiers `front/`, jeton CSRF sur tous les formulaires, secret Microsoft Graph chiffré
> avec GLPIKey, aucune dépendance externe.
>
> Pourriez-vous l'étudier pour le Marketplace (sur site, et Cloud si possible) ?
>
> Cordialement,

Une fois au Marketplace, le plugin s'installe depuis **Configuration > Plugins > Marketplace**,
sans accès aux fichiers du serveur, à condition que votre GLPI ait accès au Marketplace
(sur une installation sur site, cela demande une clé d'enregistrement GLPI Network).

## Avant de soumettre : ce qui a été vérifié, et ce qui reste à faire

Vérifié sur GLPI 10.0.28 et 11.0.14 (PHP 8.3, MariaDB), à partir de l'archive de release :

- installation, activation, désinstallation complète (tables, droits, actions automatiques, préférences) ;
- réception des rapports par l'API REST avec un compte limité au droit « Créer » (lecture et suppression refusées) ;
- rapprochement par UUID, numéro de série (les numéros génériques type « To be filled by O.E.M. » sont ignorés) et nom ;
- mise à jour des états et suppression des comptes disparus, caractères spéciaux (`DOMAINE\o'brien`, accents, `<`, `&`) ;
- onglets Ordinateur, Utilisateur et Profil, listes, fiches, configuration, suppression, sans erreur PHP ni JavaScript ;
- chiffrement du secret client, import d'un rapport Microsoft Graph d'exemple, actions automatiques.

**Restent à faire de votre côté :**

1. **Tester les scripts PowerShell sur un vrai poste Windows** : je n'ai pas pu les exécuter
   (pas de Windows ici). Lancez `Send-OneDriveStatus.ps1 -DryRun` sur deux ou trois postes,
   puis un envoi réel.
2. **Tester la connexion Microsoft Graph** avec votre tenant (bouton « Tester la connexion » dans la configuration).
3. **Contrôle de style officiel (phpcs)** : je n'ai pas pu le lancer ici. Si vous avez PHP et Composer :
   `composer global require squizlabs/php_codesniffer` puis `phpcs --standard=PSR12 inc front setup.php hook.php`.
   Les relecteurs de Teclib peuvent aussi demander des corrections de style : c'est courant et sans gravité.
4. **Le nom « OneDrive »** est une marque de Microsoft. Il est utilisé ici pour décrire la compatibilité
   (comme d'autres plugins du catalogue), et le logo fourni est un pictogramme générique, pas le logo OneDrive.
   Si Teclib le demande, renommez l'affichage (par ex. « Cloud Sync Status ») sans changer la clé `onedrivestatus`.

## Versions suivantes

1. Modifier `PLUGIN_ONEDRIVESTATUS_VERSION` dans `setup.php` et compléter `CHANGELOG.md`.
2. Si le schéma de base change, ajouter la migration dans `plugin_onedrivestatus_install()` (`hook.php`).
3. `tools/build_release.sh`, nouvelle release GitHub avec le tag de version et l'archive.
4. Ajouter un bloc `<version>` dans `onedrivestatus.xml` et pousser : le catalogue relit le XML automatiquement.
