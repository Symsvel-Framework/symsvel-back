# Préparer le déploiement

SymSvel utilise un backend PHP et des interfaces SvelteKit statiques. Vous pouvez les héberger sur un même serveur ou les répartir sur plusieurs hébergements.

| Composant | Racine HTTP | Besoins |
| --- | --- | --- |
| Back | backend/public | PHP 8.4+ HTTP et CLI, Composer 2, extensions, base de données, HTTPS |
| BO | dossier de build | Serveur de fichiers statiques, HTTPS |
| App | dossier de build | Idem, si installée |
| Front | dossier de build | Idem, si installé |

Node et npm servent à compiler les interfaces sur votre poste ou sur un runner CI/CD ; pas de serveur Node obligatoire en production. Configurez le serveur web pour servir les routes de l'application statique conformément à son adaptateur SvelteKit.

## 1. Préparer vos dépôts

Créez vos propres dépôts Git pour les composants du projet. Versionnez les sources et les verrous Composer/npm ; excluez vendor, node_modules, build, .env.local, secrets et les états privés .symsvel. Vérifiez git status avant le premier push.

## 2. Préparer vos origines

Créez les DNS, certificats TLS et hôtes virtuels correspondant à vos URL. Exemple :

- https://api.example.com : backend
- https://bo.example.com : BO
- https://app.example.com : App
- https://www.example.com : Front

Ces origines peuvent pointer vers des hébergeurs différents. Les liens et CORS seront configurés avec ces URL réelles au Setup.

## 3. Préparer la livraison des interfaces

Le wizard de production actuel déclenche les workflows deploy.yml des dépôts d'interface renseignés sur main. Préparez ces workflows avant de lancer le Setup. Ils doivent accepter workflow_dispatch, compiler avec `vars.PUBLIC_API_URL` et publier vers `vars.DEPLOY_PATH` sur leur hébergement. Le Setup renseigne ces variables avant le déclenchement ; préparez les répertoires dédiés et les secrets SSH à l'avance.

[Continuer : installer le backend](02-setup-production.md).

## 4. Préparer la CD initiale du backend / Prepare initial backend CD

FR : le squelette livre `.github/workflows/deploy.yml.stub` et `.github/scripts/deploy-backend.sh`. Pour une installation SSH sur un backend vierge, renseignez la variable GitHub Actions `DEPLOY_PATH` (et `RUNTIME_USER` si le compte PHP diffère du compte SSH), configurez les cinq secrets SSH (voir le guide de livraison), renommez le stub en `deploy.yml` et poussez sur `main`. Déclenchez ce workflow manuellement **avant** le Setup. Le serveur doit disposer de Git, PHP, Composer, d'une clé de lecture du dépôt GitHub et d'un `known_hosts` vérifié pour GitHub. Le Setup continue à déclencher uniquement les interfaces.

EN: the skeleton ships an inactive backend deployment stub and SSH installation script. Set the GitHub Actions variable DEPLOY_PATH (and RUNTIME_USER for a distinct PHP account) and the five SSH secrets, activate the stub as `deploy.yml` on `main`, and dispatch it manually before Setup. The server requires Git, PHP, Composer, read access to the project repository and a verified GitHub host key. Setup continues to dispatch only the interfaces.

## Livraison incrémentale / Incremental delivery

FR : le stub CD prend aussi en charge la livraison d'un backend déjà initialisé, sans réinstaller les modules ni relancer le Setup. Voir [le contrat de livraison et de reprise](03-livraison.md).

EN: the stub also supports incremental delivery of an initialized backend, without module installation or Setup replay. See the [deployment and recovery contract](03-livraison.md).

FR : après Setup, activer explicitement les livraisons au push seulement après qualification du verrou natif, des permissions, du SAPI, des workers et du parcours de reprise ; voir [le contrat de livraison](03-livraison.md). Aucun hook serveur obligatoire. Hébergement FTP seul non pris en charge ; PHP CLI et Composer accessibles requis. Le transfert statique peut utiliser FTP/FTPS. SSH est requis pour le transport CD fourni, pas pour la maintenance native.

EN: after Setup, explicitly enable push delivery only after qualifying native locking, permissions, SAPI, workers and recovery; see the [delivery contract](03-livraison.md). No mandatory server hook. FTP-only hosting is unsupported; accessible PHP CLI and Composer are required. Static files may be transferred over FTP/FTPS. SSH is required for the supplied CD transport, not for native maintenance.

## CI des projets applicatifs / Application project CI

FR : les jobs d’assemblage croisé des branches `dev` du framework, de résolution native et de qualification des installations complètes ne s’exécutent que dans le dépôt Back officiel. Les projets issus du squelette conservent la CI de leurs propres dépendances verrouillées : installation Composer, audit, vérification du conteneur, smoke Setup et `composer qa`, ainsi que les contrôles natifs de maintenance. La CI crée, quand Documents est installé, un stockage jetable dans `RUNNER_TEMP` et transmet ses variables uniquement aux étapes de test. Elle ne modifie ni `.env`, ni le stockage du projet, ni les contraintes Composer. Le test du lock accepte les contraintes stables relevées par le projet et déduit le canal de la contrainte Core si la métadonnée privée du projet n'est pas présente dans le clone CI.

EN: cross-repository development assembly, native dependency resolution and full installer qualification run only in the official Back repository. Generated projects still install and audit their own locked dependencies, verify their container, run Setup smoke and `composer qa`, and check the native maintenance contract. If Documents is installed, CI provisions disposable storage in `RUNNER_TEMP` and exports the test environment values without editing project dotenv files, storage or Composer constraints. The lock test accepts bumped stable project constraints and infers the channel from Core when private metadata is absent.
