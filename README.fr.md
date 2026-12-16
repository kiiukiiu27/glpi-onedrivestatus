# OneDrive Status — plugin GLPI

Voir, pour chaque poste du parc, l'état du client OneDrive de chaque utilisateur :
compte connecté, client lancé, état de synchronisation, et dernière activité OneDrive côté Microsoft 365.

Compatible **GLPI 10.0.11+** et **GLPI 11.0.x**. Testé sur GLPI 10.0.28 et 11.0.14.

## Fonctionnalités

* Onglet **OneDrive** sur les ordinateurs (une ligne par session Windows et par compte OneDrive) et sur les utilisateurs.
* Liste **Outils > OneDrive** avec un résumé par état, filtrable et exportable comme toute liste GLPI.
* Badge **Obsolète** quand un poste n'a pas remonté depuis un nombre d'heures paramétrable.
* Import **Microsoft Graph** facultatif : dernière activité OneDrive, nombre de fichiers et stockage par utilisateur.
* Liste des **rapports reçus** pour diagnostiquer les postes non rapprochés.
* Droits dédiés : le compte de service ne peut qu'envoyer des rapports.

| État | Signification |
|---|---|
| À jour | Le client indique que tout est synchronisé |
| Synchronisation en cours | Fichiers en attente d'envoi ou de téléchargement |
| En pause | Synchronisation mise en pause |
| En erreur | Erreur de synchronisation, ou dossier local introuvable |
| Déconnecté | Compte présent mais plus connecté |
| OneDrive arrêté | Compte configuré mais OneDrive.exe ne tourne pas |
| Non configuré | Aucun compte OneDrive pour cette session |
| Inconnu | Pas de source d'état exploitable (voir « Valeur brute ») |

> Microsoft ne fournit pas d'API officielle pour lire l'état de synchronisation. Le script utilise
> [OneDriveLib](https://github.com/rodneyviana/ODSyncService) si la DLL est présente (mode utilisateur),
> sinon les compteurs de `SyncDiagnostics.log`. La valeur brute est toujours enregistrée dans GLPI :
> la table de correspondance (`$SyncProgressStateMap`, en haut du script) peut être ajustée à votre parc.

## Installation du plugin

1. Décompresser l'archive dans `glpi/plugins/` (le dossier doit s'appeler `onedrivestatus`).
2. **Configuration > Plugins** : installer, puis activer « OneDrive Status ».
3. Les profils qui peuvent modifier la configuration reçoivent tous les droits du plugin. Pour les autres :
   **Administration > Profils > (profil) > OneDrive**.

## Réception des rapports (API REST)

1. **Configuration > Générale > API** : activer l'API REST et la « connexion avec un jeton externe ».
2. Ajouter un **client API** limité à la plage IP de vos postes ; noter son **App-Token** si vous en définissez un.
3. Créer un profil « API OneDrive » dont le seul droit est **Rapports OneDrive (compte API) : Créer**.
4. Créer un utilisateur de service (ex. `svc-onedrive`) avec ce profil sur l'entité racine (récursif),
   puis générer son **jeton d'API**.

Le poste est rapproché d'un ordinateur GLPI par **UUID**, puis **numéro de série**, puis **nom** (s'il est unique).
L'utilisateur GLPI est retrouvé par **login = UPN**, puis **e-mail = UPN**, puis **login Windows**.

## Déploiement du collecteur

`scripts/Install-OneDriveStatusTask.ps1`, lancé en SYSTEM ou administrateur, copie le collecteur dans
`C:\ProgramData\OneDriveStatus`, y enregistre les jetons avec une ACL réservée à SYSTEM et aux administrateurs,
et crée une tâche planifiée SYSTEM (ouverture de session + toutes les 2 h).

```powershell
powershell.exe -ExecutionPolicy Bypass -File Install-OneDriveStatusTask.ps1 `
    -GlpiUrl https://glpi.mondomaine.fr -AppToken XXX -UserToken YYY -Source glpi-agent -RunNow
```

* **GLPI Agent** (module Déploiement de GLPI Inventory) : paquet avec les deux fichiers `.ps1` et la commande ci-dessus.
* **GPO** : script de démarrage de l'ordinateur.
* **Intune** : script de plateforme, « Exécuter ce script avec les informations d'identification de l'utilisateur connecté » = **Non**
  (renseigner les valeurs par défaut des paramètres en haut du script : Intune ne transmet pas d'arguments).

Test sur un poste : `.\Send-OneDriveStatus.ps1 -DryRun` affiche le JSON collecté sans l'envoyer.

## Microsoft Graph (facultatif)

1. Inscrire une application dans Microsoft Entra ID.
2. Autorisations d'API : Microsoft Graph, autorisation **d'application** `Reports.Read.All`, puis consentement administrateur.
3. Créer un secret client.
4. **Configuration > Plugins > OneDrive Status** : ID du tenant, ID client, secret, activer, puis « Tester la connexion ».
5. Vérifier que l'action automatique **syncGraph** est active (quotidienne). Le cron GLPI doit tourner en mode CLI.

Si les noms d'utilisateurs apparaissent sous forme de codes, désactivez le masquage dans le
centre d'administration Microsoft 365 (Paramètres > Paramètres de l'organisation > Rapports).

## Désinstallation

La désinstallation du plugin supprime ses tables, droits, actions automatiques et préférences d'affichage.
Sur les postes : `Install-OneDriveStatusTask.ps1 -Uninstall`.

## Licence

GPLv3 ou ultérieure, voir [LICENSE](LICENSE).
