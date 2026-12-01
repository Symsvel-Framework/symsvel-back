# Livrer les interfaces et maintenir la production

## Livraison automatisée (recommandée)

Dans chaque dépôt Svelte, préparez un workflow GitHub Actions deploy.yml sur main, déclenchable manuellement (workflow_dispatch). Le workflow doit :

1. Récupérer les sources du projet.
2. Installer Node.js et les dépendances verrouillées avec npm ci.
3. Compiler avec PUBLIC_API_URL pointant vers le backend de production.
4. Publier le dossier build vers la racine web de cette interface (SSH/rsync ou mécanisme de votre hébergeur).

Stockez les clés SSH dans les secrets GitHub, épinglez la clé d'hôte dans known_hosts et utilisez un compte de déploiement limité aux répertoires concernés. N'injectez jamais de secret privé dans une variable PUBLIC_.

## Livraison manuelle des fichiers statiques

Le même build peut être livré manuellement :

~~~bash
npm ci
PUBLIC_API_URL=https://api.example.com npm run build
~~~

Transférez le contenu de build avec votre outil de publication sécurisé (par exemple rsync via SSH) vers le document root prévu. Vérifiez l'adresse de destination avant le transfert.

Cette méthode peut servir pour les publications ultérieures. Le premier wizard de production actuel attend des workflows CD pour les interfaces déclarées ; le déploiement manuel intégral sans CD n'est pas présenté comme un parcours automatisé pris en charge.

## Actualiser la production

Validez les mises à jour SymSvel en local, sauvegardez la production, puis publiez vos changements Git. Déployez le backend, ses dépendances verrouillées et les migrations nécessaires, puis les interfaces compatibles. Vérifiez les permissions, les logs et les parcours métier après chaque livraison. Ne lancez pas une mise à jour générale des dépendances directement sur le serveur de production.

### CD initiale du backend / Initial backend CD

FR : activer le stub dans le dépôt backend du projet après adaptation du chemin `DEPLOY_PATH`. Les secrets GitHub sont `SSH_HOST`, `SSH_USER`, `SSH_PORT`, `SSH_PRIVATE_KEY` et `SSH_KNOWN_HOSTS` (clé hôte du VPS vérifiée). L'accès GitHub depuis le VPS utilise ses propres identifiants de lecture et son `known_hosts` ; aucun transfert de PAT ni de clé de lecture depuis le runner. Le workflow est exclusivement manuel/API sur `main`, sans lancement au push. Il refuse un backend non vide, un chemin symbolique ou un état Setup existant. Ce modèle ne déploie pas les mises à jour d'une production active : utiliser le parcours de maintenance ci-dessus avec sauvegarde, migrations et vérification. Il n'exécute ni migrations ni Setup ni redémarrage de services. CT sur hébergement réel obligatoire.

EN: activate the backend stub after setting `DEPLOY_PATH` and the five SSH secrets above. The VPS uses its own GitHub read credentials and verified host key; the runner does not forward repository credentials. Manual/API dispatch on main only, never on push. The script refuses nonempty or noncanonical targets and existing setup state. It is not an update workflow for an initialized production installation; use the documented maintenance procedure with backups and migrations. No automatic migrations, Setup or service restart. Real hosting CT remains required.

## Livraison incrémentale / Incremental delivery (2026-12-01)

FR : le même stub couvre désormais le clone initial et la livraison d'un projet déjà configuré. Le mode mise à jour exige une fenêtre de maintenance réelle (arrêt des écritures, accès de contrôle santé conservé), l'entrée workflow `maintenance_confirmed=true`, le chemin canonique du backend, `HEALTH_URL` vers l'API du projet et le compte `RUNTIME_USER` si différent du compte SSH. Préautoriser uniquement les commandes PHP nécessaires sous ce compte non root (sudo non interactif si nécessaire) et préparer les permissions de groupe du workspace, sans élargir les permissions de .env.local. Git/Composer restent sous le compte de livraison ; le cache et les opérations SQL utilisent le compte runtime. Tooling doit être mis à jour en local et verrouillé dans le projet avant push. La CD conserve le Setup terminé, vérifie le commit main, refuse les réécritures Git, modifications locales non prévues, suppressions de modules et de migrations ou réécriture de migrations existantes. Elle installe uniquement le lockfile sans scripts Composer (évite tout assemblage), rafraîchit les métadonnées Composer locales au serveur sans réécrire les routes et le catalogue des traductions versionnés, retire le cache obsolète, puis appelle `symsvel:production:migrate` en prod. Cette commande effectue un checkpoint BDD privé avant écritures SQL, exécute les migrations versionnées et confirme le registre natif, synchronise Settings/Languages. Elle conserve le checkpoint dans `backend/.symsvel/transactions/` (exclu de Git), sans restauration automatique. Cache, assets et contrôle HTTP suivent ; les CD des scopes Svelte concernés restent séparées et doivent suivre la réussite du Back. Une panne laisse la maintenance active. Consulter le journal privé du workspace, ne pas forcer de nouvelle version ni rejouer le Setup. Si SQL partiel ou incertain, inspection manuelle et reprise de la commande Tooling avec `--verified-db` avant de relancer la même CD. Aucun redémarrage de service ou changement de vhost automatique ; vérifier l'opcache/rechargement PHP-FPM selon hébergement. Le code est déployé sur place, pas de garantie zéro downtime ni rollback global automatique. CT réel et politique de conservation des sauvegardes nécessaires.

EN: the same inactive template supports initial cloning and delivery of an initialized project. Updates require actual maintenance (stop application writes, keep health probe accessible), explicit dispatch confirmation, the canonical backend directory, project health URL and optionally a separate non-root runtime user. Prepare narrowly scoped noninteractive PHP privileges and filesystem permissions without exposing .env.local. Git/locked Composer installation runs as the deployment user; runtime cache and SQL commands use the configured PHP account. Update and lock Tooling locally before pushing. Fast-forward only, refuse unexpected local edits, module removal and changed/deleted existing migrations. Install without Composer scripts, refresh server-specific Composer metadata without regenerating versioned routes/translations or Svelte sources, discard stale cache, and invoke the production migration command with a private database checkpoint. Doctrine execution precedes verified receipts, Settings and Languages sync. Retain backups outside Git; never automatically restore. Assets, cache and HTTP health check precede independently dispatched Svelte scopes. Failure leaves operator-owned maintenance enabled. Resume the same release; inspect uncertain partial SQL manually before using --verified-db. No automatic server restart, hosting maintenance configuration, zero-downtime guarantee or full rollback. Real CT required.
