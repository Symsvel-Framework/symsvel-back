# Préparer le déploiement

SymSvel utilise un backend PHP et des interfaces SvelteKit statiques. Vous pouvez les héberger sur un même serveur ou les répartir sur plusieurs hébergements.

| Composant | Racine HTTP | Besoins |
| --- | --- | --- |
| Back | backend/public | PHP 8.4+, extensions, base de données, HTTPS |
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

Le wizard de production actuel déclenche les workflows deploy.yml des dépôts d'interface renseignés sur main. Préparez ces workflows avant de lancer le Setup. Ils doivent accepter workflow_dispatch, compiler avec PUBLIC_API_URL et publier les fichiers sur leur hébergement.

[Continuer : installer le backend](02-setup-production.md).

## 4. Préparer la CD initiale du backend / Prepare initial backend CD

FR : le squelette livre `.github/workflows/deploy.yml.stub` et `.github/scripts/deploy-backend.sh`. Pour une installation SSH sur un backend vierge, adaptez `DEPLOY_PATH`, configurez les cinq secrets SSH (voir le guide de livraison), renommez le stub en `deploy.yml` et poussez sur `main`. Déclenchez ce workflow manuellement **avant** le Setup. Le serveur doit disposer de Git, PHP, Composer, d'une clé de lecture du dépôt GitHub et d'un `known_hosts` vérifié pour GitHub. Le Setup continue à déclencher uniquement les interfaces.

EN: the skeleton ships an inactive backend deployment stub and SSH installation script. Configure the target path and the five SSH secrets, activate the stub as `deploy.yml` on `main`, and dispatch it manually before Setup. The server requires Git, PHP, Composer, read access to the project repository and a verified GitHub host key. Setup continues to dispatch only the interfaces.

## Livraison incrémentale / Incremental delivery (2026-12-01)

FR : le même stub couvre désormais le clone initial et la livraison d'un projet déjà configuré. Le mode mise à jour exige une fenêtre de maintenance réelle (arrêt des écritures, accès de contrôle santé conservé), l'entrée workflow `maintenance_confirmed=true`, le chemin canonique du backend, `HEALTH_URL` vers l'API du projet et le compte `RUNTIME_USER` si différent du compte SSH. Préautoriser uniquement les commandes PHP nécessaires sous ce compte non root (sudo non interactif si nécessaire) et préparer les permissions de groupe du workspace, sans élargir les permissions de .env.local. Git/Composer restent sous le compte de livraison ; le cache et les opérations SQL utilisent le compte runtime. Tooling doit être mis à jour en local et verrouillé dans le projet avant push. La CD conserve le Setup terminé, vérifie le commit main, refuse les réécritures Git, modifications locales non prévues, suppressions de modules et de migrations ou réécriture de migrations existantes. Elle installe uniquement le lockfile sans scripts Composer (évite tout assemblage), rafraîchit les métadonnées Composer locales au serveur sans réécrire les routes et le catalogue des traductions versionnés, retire le cache obsolète, puis appelle `symsvel:production:migrate` en prod. Cette commande effectue un checkpoint BDD privé avant écritures SQL, exécute les migrations versionnées et confirme le registre natif, synchronise Settings/Languages. Elle conserve le checkpoint dans `backend/.symsvel/transactions/` (exclu de Git), sans restauration automatique. Cache, assets et contrôle HTTP suivent ; les CD des scopes Svelte concernés restent séparées et doivent suivre la réussite du Back. Une panne laisse la maintenance active. Consulter le journal privé du workspace, ne pas forcer de nouvelle version ni rejouer le Setup. Si SQL partiel ou incertain, inspection manuelle et reprise de la commande Tooling avec `--verified-db` avant de relancer la même CD. Aucun redémarrage de service ou changement de vhost automatique ; vérifier l'opcache/rechargement PHP-FPM selon hébergement. Le code est déployé sur place, pas de garantie zéro downtime ni rollback global automatique. CT réel et politique de conservation des sauvegardes nécessaires.

EN: the same inactive template supports initial cloning and delivery of an initialized project. Updates require actual maintenance (stop application writes, keep health probe accessible), explicit dispatch confirmation, the canonical backend directory, project health URL and optionally a separate non-root runtime user. Prepare narrowly scoped noninteractive PHP privileges and filesystem permissions without exposing .env.local. Git/locked Composer installation runs as the deployment user; runtime cache and SQL commands use the configured PHP account. Update and lock Tooling locally before pushing. Fast-forward only, refuse unexpected local edits, module removal and changed/deleted existing migrations. Install without Composer scripts, refresh server-specific Composer metadata without regenerating versioned routes/translations or Svelte sources, discard stale cache, and invoke the production migration command with a private database checkpoint. Doctrine execution precedes verified receipts, Settings and Languages sync. Retain backups outside Git; never automatically restore. Assets, cache and HTTP health check precede independently dispatched Svelte scopes. Failure leaves operator-owned maintenance enabled. Resume the same release; inspect uncertain partial SQL manually before using --verified-db. No automatic server restart, hosting maintenance configuration, zero-downtime guarantee or full rollback. Real CT required.
