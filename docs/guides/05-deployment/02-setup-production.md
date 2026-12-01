# Premier Setup en production

## 1. Installer le backend

Connectez-vous en SSH à l'hébergement PHP. Dans le dossier backend vide, clonez le dépôt de votre application :

~~~bash
git clone git@github.com:VOTRE-ORGANISATION/backend.git .
composer install
~~~

Adaptez le dépôt et configurez auparavant un accès SSH GitHub. Ne lancez pas composer install --no-dev lors de ce premier Setup : les commandes Tooling sont nécessaires.

Configurez la racine web sur public. Le compte PHP doit pouvoir écrire les fichiers de configuration privés et lancer PHP CLI 8.4. Si nécessaire, définissez SYMSVEL_PHP_CLI avec son chemin absolu.

## 2. Configurer le projet

![Setup production : origines, SGBD et dépôts GitHub](images/prod-config.png)

Ouvrez https://api.example.com/prod_settings en remplaçant le domaine. Restreignez l'accès à cette route pendant la première installation (pare-feu, restriction IP ou dispositif équivalent côté hébergeur).

Renseignez le nom du projet, ses origines HTTPS, le SGBD et ses identifiants. Renseignez également les dépôts des interfaces. Le BO est obligatoire.

## 3. Initialiser la base

![Setup production : migrations ou import SQL, compte administrateur et déclenchement CD](images/prod-admin.png)

Choisissez l'une des possibilités proposées :

- **Migrations Doctrine** : installez une base neuve et créez le premier administrateur.
- **Importer un dump** : fournissez un fichier SQL texte compatible avec le SGBD et contenant un administrateur existant. Ne confondez pas une base de production avec une base de développement contenant des données de test. Sauvegardez les données avant tout import.

## 4. Déclencher la livraison

Utilisez un PAT GitHub fine-grained avec Actions:write limité aux dépôts d'interface concernés. Il est utilisé ponctuellement par le wizard pour lancer les CD. Il ne remplace pas les clés SSH nécessaires aux workflows.

Vérifiez les résultats GitHub Actions : une demande acceptée ne garantit pas que les fichiers sont effectivement publiés.

Une fois le Setup terminé, vérifiez /api/health, le BO, la connexion, le mail et les interfaces. La route d'installation est verrouillée après finalisation.

[Déploiement des interfaces et mises à jour](03-livraison.md).

Les diagnostics techniques de stockage et de publication de la configuration sont en anglais conformément à ADR 0012. Les validations des formulaires, les fichiers privés, leurs permissions et les mécanismes de reprise restent inchangés.

Les diagnostics techniques de connexion, de détection du serveur, d'import SQL et de stockage temporaire administrateur sont également en anglais. L'import reste non réversible transactionnellement ; les avertissements de reprise manuelle et la confidentialité des erreurs SQL sont conservés.

Les diagnostics de déclenchement CD sont en anglais. Le Setup ne se ferme que si tous les dépôts configurés ont reçu une réponse HTTP 204 de GitHub ; cette décision est indépendante du texte des messages. Un refus laisse la finalisation disponible pour une reprise sans réinitialisation de la base.

Si la suppression physique du bootstrap échoue après finalisation, le diagnostic technique en anglais rappelle que `setup.json` verrouille déjà l'accès. Vérifiez les permissions sans réinitialiser le Setup.

FR : si GitHub refuse une demande, la page de reprise affiche le résultat par interface et le statut HTTP disponible, sans PAT ni corps de réponse GitHub. Les données restent conservées ; reprendre la finalisation sans réinitialiser la base après correction. Une demande déjà acceptée peut être relancée lors d'une reprise.

EN: if GitHub rejects a dispatch, the retry page shows each interface result and the available HTTP status, without the PAT or GitHub response body. Existing data is preserved; retry finalization without database initialization after correction. An already accepted dispatch may be requested again on retry.

### Alternative : CD initiale / Initial CD alternative

FR : le workflow backend `deploy.yml.stub` activé remplace uniquement le clone et `composer install` ci-dessus. Il exige un répertoire backend précréé, vide, canonique, appartenant au compte SSH non root, sans état Setup existant dans le workspace. Il installe le commit exact de `main` déclenché, avec les dépendances dev nécessaires au Setup. Il ne configure ni la base ni les secrets ni les permissions du serveur. En cas d'échec, il conserve les fichiers pour diagnostic ; aucune suppression ni restauration automatique. Reprendre manuellement après inspection, sans effacer les données. Le Setup reste une étape séparée.

EN: the activated backend stub replaces only the initial clone and locked Composer installation. It requires a pre-created empty canonical backend directory and a non-root SSH account, with no existing workspace setup state. It verifies the dispatched main commit and retains development dependencies for Setup. It does not configure the database, secrets or server permissions. A failure leaves files for diagnosis; inspect before manual recovery, never erase production data. Setup remains separate.

## Livraison incrémentale / Incremental delivery (2026-12-01)

FR : le même stub couvre désormais le clone initial et la livraison d'un projet déjà configuré. Le mode mise à jour exige une fenêtre de maintenance réelle (arrêt des écritures, accès de contrôle santé conservé), l'entrée workflow `maintenance_confirmed=true`, le chemin canonique du backend, `HEALTH_URL` vers l'API du projet et le compte `RUNTIME_USER` si différent du compte SSH. Préautoriser uniquement les commandes PHP nécessaires sous ce compte non root (sudo non interactif si nécessaire) et préparer les permissions de groupe du workspace, sans élargir les permissions de .env.local. Git/Composer restent sous le compte de livraison ; le cache et les opérations SQL utilisent le compte runtime. Tooling doit être mis à jour en local et verrouillé dans le projet avant push. La CD conserve le Setup terminé, vérifie le commit main, refuse les réécritures Git, modifications locales non prévues, suppressions de modules et de migrations ou réécriture de migrations existantes. Elle installe uniquement le lockfile sans scripts Composer (évite tout assemblage), rafraîchit les métadonnées Composer locales au serveur sans réécrire les routes et le catalogue des traductions versionnés, retire le cache obsolète, puis appelle `symsvel:production:migrate` en prod. Cette commande effectue un checkpoint BDD privé avant écritures SQL, exécute les migrations versionnées et confirme le registre natif, synchronise Settings/Languages. Elle conserve le checkpoint dans `backend/.symsvel/transactions/` (exclu de Git), sans restauration automatique. Cache, assets et contrôle HTTP suivent ; les CD des scopes Svelte concernés restent séparées et doivent suivre la réussite du Back. Une panne laisse la maintenance active. Consulter le journal privé du workspace, ne pas forcer de nouvelle version ni rejouer le Setup. Si SQL partiel ou incertain, inspection manuelle et reprise de la commande Tooling avec `--verified-db` avant de relancer la même CD. Aucun redémarrage de service ou changement de vhost automatique ; vérifier l'opcache/rechargement PHP-FPM selon hébergement. Le code est déployé sur place, pas de garantie zéro downtime ni rollback global automatique. CT réel et politique de conservation des sauvegardes nécessaires.

EN: the same inactive template supports initial cloning and delivery of an initialized project. Updates require actual maintenance (stop application writes, keep health probe accessible), explicit dispatch confirmation, the canonical backend directory, project health URL and optionally a separate non-root runtime user. Prepare narrowly scoped noninteractive PHP privileges and filesystem permissions without exposing .env.local. Git/locked Composer installation runs as the deployment user; runtime cache and SQL commands use the configured PHP account. Update and lock Tooling locally before pushing. Fast-forward only, refuse unexpected local edits, module removal and changed/deleted existing migrations. Install without Composer scripts, refresh server-specific Composer metadata without regenerating versioned routes/translations or Svelte sources, discard stale cache, and invoke the production migration command with a private database checkpoint. Doctrine execution precedes verified receipts, Settings and Languages sync. Retain backups outside Git; never automatically restore. Assets, cache and HTTP health check precede independently dispatched Svelte scopes. Failure leaves operator-owned maintenance enabled. Resume the same release; inspect uncertain partial SQL manually before using --verified-db. No automatic server restart, hosting maintenance configuration, zero-downtime guarantee or full rollback. Real CT required.
