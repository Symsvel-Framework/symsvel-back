# Premier Setup en production

## 1. Installer le backend

Connectez-vous en SSH à l'hébergement PHP. Dans le dossier backend vide, clonez le dépôt de votre application :

~~~bash
git clone git@github.com:VOTRE-ORGANISATION/backend.git .
composer install
~~~

**Compte PHP / PHP account :** sur un clone Linux neuf et dans un terminal interactif, Composer propose le compte PHP réel avant le premier `cache:clear`. Confirmez le compte de déploiement s'il exécute aussi PHP, sélectionnez un compte PHP-FPM détecté ou saisissez un autre compte ; le vhost ne peut pas être déduit des processus visibles. Aucun choix n'est appliqué par défaut. / On a fresh Linux clone in an interactive terminal, Composer offers PHP account selection before the first `cache:clear`. Confirm the deployment account if it also runs PHP, choose a detected PHP-FPM account, or enter another account; visible workers do not identify a virtual host. No default is applied.

Adaptez le dépôt et configurez auparavant un accès SSH GitHub. Ne lancez pas composer install --no-dev lors de ce premier Setup : les commandes Tooling sont nécessaires.

Configurez la racine web sur public. Le compte PHP doit pouvoir écrire les fichiers de configuration privés et lancer PHP CLI 8.4. Si nécessaire, définissez SYMSVEL_PHP_CLI avec son chemin absolu.

**Stockage documentaire / Document storage :** le Setup crée `storage` à côté de `backend`. Préparez le vhost HTTPS dédié ou l'alias `/media/` du Back vers `storage/public` exclusivement, sans créer le stockage manuellement. Ne jamais exposer sa racine ni les dossiers `private` et `system`. / Setup creates `storage` alongside `backend`. Prepare the dedicated HTTPS virtual host or Back `/media/` alias to point exclusively to `storage/public`, without manually creating storage. Never expose its root or the `private` and `system` directories. Voir / See [Médias publics / Public media](#medias-publics-public-media-documents).

## 2. Configurer le projet

![Setup production : origines, SGBD et dépôts GitHub](images/prod-config.png)

Ouvrez https://api.example.com/prod_settings en remplaçant le domaine. Restreignez l'accès à cette route pendant la première installation (pare-feu, restriction IP ou dispositif équivalent côté hébergeur).

Renseignez le nom du projet, ses origines HTTPS, le SGBD et ses identifiants. Renseignez également les dépôts des interfaces. Le BO est obligatoire.

Laissez la case « Les interfaces Svelte sont hébergées sur un espace différent du backend » décochée si les interfaces sont publiées dans les dossiers `bo`, `app` et `front` à côté du backend. Les chemins proposés sont affichés. Sinon, cochez-la et renseignez le chemin absolu de publication dédié de chaque dépôt sélectionné. Ne pointez jamais vers un checkout Git, le backend, le stockage, ni un répertoire partagé : `rsync --delete` retire les fichiers obsolètes. Les dossiers distants et leurs droits doivent être préparés par l'hébergeur ; le Setup ne les crée pas et ne modifie aucun vhost.

EN: leave the separate-hosting checkbox unchecked for sibling `bo`, `app` and `front` publication directories. Otherwise enter a dedicated absolute path for each selected interface. Confirm that SSH points to the intended host and that the directories contain static files only. Setup does not provision remote paths or virtual hosts.

## 3. Initialiser la base

![Setup production : migrations ou import SQL, compte administrateur et déclenchement CD](images/prod-admin.png)

Choisissez l'une des possibilités proposées :

- **Migrations Doctrine** : installez une base neuve et créez le premier administrateur.
- **Importer un dump** : fournissez un fichier SQL texte compatible avec le SGBD et contenant un administrateur existant. Ne confondez pas une base de production avec une base de développement contenant des données de test. Sauvegardez les données avant tout import.

## 4. Déclencher la livraison

Utilisez un PAT GitHub fine-grained avec `Variables:write` sur le Back et les interfaces sélectionnées et `Actions:write` sur ces interfaces. Il est utilisé ponctuellement pour créer les variables manquantes (`PUBLIC_API_URL` et `DEPLOY_PATH` pour chaque interface), puis lancer les CD. Une valeur existante différente bloque la finalisation sans écrasement ; aucun CD interface n’est déclenché avant la publication des configurations. Les stubs d’interface activés doivent lire `vars.PUBLIC_API_URL` et `vars.DEPLOY_PATH`. Il ne remplace pas les clés SSH nécessaires aux workflows.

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

## Livraison incrémentale / Incremental delivery

FR : le stub CD prend aussi en charge la livraison d'un backend déjà initialisé, sans réinstaller les modules ni relancer le Setup. Voir [le contrat de livraison et de reprise](03-livraison.md).

EN: the stub also supports incremental delivery of an initialized backend, without module installation or Setup replay. See the [deployment and recovery contract](03-livraison.md).

## Médias publics / Public media (Documents)

FR : lorsque Documents est installé, renseignez facultativement une URL HTTPS publique dans le Setup. Si elle reste vide, exposez uniquement le dossier public du stockage persistant via /media/ sur l'origine Back. Sur Nginx, adaptez [cet exemple de configuration](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/examples/nginx-documents.conf.example) à votre serveur ; le Setup ne modifie pas vos vhosts. Vérifiez le service statique, l'absence de listing et d'exécution de scripts, le MIME, les permissions et l'impossibilité d'atteindre les fichiers privés avant de publier le site. Une URL dédiée demande les mêmes garanties. Voir [le contrat Setup](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/projets/setup.md) pour les limites de qualification.

EN: when Documents is installed, optionally enter a public HTTPS URL in Setup. When blank, expose only the persistent storage's public directory via /media/ on the Back origin. On Nginx, adapt [this configuration example](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/examples/nginx-documents.conf.example) to your server; Setup does not modify virtual hosts. Verify static serving, no listing or script execution, MIME, permissions and denial of private-file access before publishing the site. A dedicated URL requires equivalent guarantees. See [the Setup contract](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/projets/setup.md) for qualification limits.


### Suggestions d'origines / Origin suggestions

FR : modifier le domaine principal actualise les URL proposées des quatre composants (HTTP en local, HTTPS en production). Une URL personnalisée, y compris une URL facultative volontairement vide, reste inchangée. Après une erreur de validation, les URL correspondant aux suggestions du domaine soumis restent automatiques ; les valeurs personnalisées sont conservées. Pour réactiver une suggestion, saisir l'URL proposée pour le domaine courant. Les deux parcours sont qualifiés dans un navigateur réel.

EN: changing the main domain updates the four suggested component URLs (HTTP locally, HTTPS in production). A customized URL, including an intentionally empty optional URL, remains unchanged. After a validation error, URLs matching the submitted domain's suggestions remain automatic; customized values are preserved. To restore automatic behavior, enter the suggested URL for the current domain. Both flows are exercised in a real browser.


**Configuration production / Production configuration :** le `.env` du dépôt est un bootstrap sans secret. Le Setup conserve le runtime dans `backend/.env.local` et sa copie privée `secrets/.env`. Ne versionnez pas ces fichiers et ne changez pas `APP_SECRET` sans qualifier les données chiffrées. / The repository `.env` is a bootstrap without secrets. Setup maintains runtime configuration in `backend/.env.local` and its private `secrets/.env` copy. Never commit these files or change `APP_SECRET` without qualifying encrypted data.

## Racines runtime et identité PHP / Runtime roots and PHP identity

FR : avec le Back et Tooling compatibles, un clone neuf prépare `var/cache` et `var/log` pendant le précache Composer, avant `cache:clear`. Si le compte de déploiement et PHP HTTP sont distincts sous Linux, confirmer explicitement le compte PHP réel dans le dialogue, ou le renseigner depuis le terminal pour éviter le dialogue : `SYMSVEL_PRODUCTION_HTTP_USER=COMPTE composer install` (compte non root, `setfacl` disponible). La CD initiale transmet son `RUNTIME_USER` existant. Aucun compte n'est deviné en production ; sans sélection interactive ni variable, aucun droit additionnel n'est accordé. Le dialogue est limité à Linux, au premier Composer interactif sur terminal réel, avec au moins une racine runtime absente et sans état Setup. Les racines déjà présentes (notamment celles préparées par la CLI locale ou par l'hébergeur) ne déclenchent pas de dialogue. Un choix absent/invalide arrête l'installation avant compilation ; relancer Composer après correction. Les ACL automatiques distinctes sont limitées aux racines vides. En cas de reprise sur racines non vides, conserver les journaux et faire qualifier/provisionner les ACL par l'hébergement plutôt que relancer un transfert de droits. Le Setup vérifie les écritures sous l'identité HTTP réelle avant l'initialisation et avant les soumissions valides, sans changer les ACL. Les livraisons incrémentales ne reprovisionnent pas les droits. Les anciennes versions de Tooling sans ce contrat conservent le comportement précédent ; le nouveau mécanisme n'est alors pas actif. Les droits de traversée, les autres écritures nécessaires au Setup, les identités et permissions des descendants générés restent à qualifier sur l'hébergement réel. Aucun changement de vhost, de stockage documentaire ou de secrets.

EN: with compatible Back and Tooling, a fresh clone prepares `var/cache` and `var/log` during Composer precache before `cache:clear`. For distinct Linux deployment and HTTP PHP accounts, explicitly confirm the actual PHP user in the dialog, or specify it from the terminal to bypass the dialog: `SYMSVEL_PRODUCTION_HTTP_USER=ACCOUNT composer install` (non-root account, native `setfacl` available). Initial CD forwards its existing `RUNTIME_USER`. Production accounts are never guessed; without an interactive selection or the variable no extra access is granted. The prompt is limited to Linux, the first interactive Composer run in a real terminal, with at least one runtime root absent and no Setup state. Existing roots (including those prepared by the local CLI or host) do not trigger a prompt. An absent/invalid selection stops installation before compilation; rerun Composer after correction. Automatic split-account ACLs are limited to empty roots. When resuming with nonempty roots, preserve logs and have the hosting environment qualify/provision existing ACLs instead of repeating permission grants. Setup probes writes under the actual HTTP identity before initialization and valid submissions, without changing ACLs. Incremental delivery does not reprovision permissions. Older Tooling without this contract retains its previous behavior; the new mechanism is inactive there. Parent traversal, other required Setup writes, identities and effective permissions on generated descendants remain subject to real hosting qualification. No virtual host, document storage or secret changes.

### Qualification physique des ACL / Physical ACL qualification

FR : la fixture Linux de CI utilise un checkout temporaire et les dépendances exactes déjà résolues par le job d'intégration dev. Elle exécute les hooks Composer réels, le précache et `cache:clear` Symfony sous deux comptes non root (déploiement et www-data), avec compilations Twig à froid et écritures croisées de journaux. Elle compare les identifiants des racines cache/log et leurs ACL à chaque cycle, vérifie les données `var` privées et n'effectue aucune réparation intermédiaire. `sudo` est utilisé uniquement pour changer d'identité et nettoyer la fixture CI isolée, pas dans le produit. Ce test n'est pas un test Nginx/PHP-FPM réel : les CT macOS/Apache, VPS Linux/Nginx et Windows/IIS restent distincts.

EN: the Linux CI fixture uses a temporary checkout and the exact dependencies already resolved by the dev integration job. It runs actual Composer hooks, precache and Symfony `cache:clear` under two non-root accounts (deployment and www-data), with cold Twig compilation and cross-account log writes. It compares cache/log root identities and ACLs after each cycle, checks private `var` data and performs no intermediate repair. `sudo` is used only to switch identities and clean the isolated CI fixture, not in the product. This is not a real Nginx/PHP-FPM test: macOS/Apache, Linux VPS/Nginx and Windows/IIS crash tests remain separate.

FR : la fixture conserve aussi le dépôt Composer path relatif `.symtooling-ci` dans le checkout temporaire, via une archive du commit qualifié, sans métadonnées Git ni identifiants. `composer run-script` peut ainsi initialiser ses repositories sans nouvelle résolution des dépendances.

EN: the fixture also preserves the relative Composer path repository `.symtooling-ci` in the temporary checkout using an archive of the qualified commit, without Git metadata or credentials. `composer run-script` can therefore initialize its repositories without resolving dependencies again.

FR : le profil macOS de la même fixture utilise la classe native `RuntimePermissions` de la CLI dev avec le compte distinct `_www`, prépare les racines avant les hooks Composer et capture les ACL Darwin et les identifiants avant la première compilation. Il exerce le cache Symfony `dev`, la compilation Twig et les écritures croisées, sans utiliser le provisionneur production Linux ni réappliquer les ACL. Les dépendances proviennent de la résolution dev dédiée au job, sans modifier les manifests ou le lock distribués. Ce test sous deux identités PHP CLI ne qualifie ni Apache ni le SAPI PHP du Mac de développement ; le CT réel reste obligatoire. Windows conserve sa qualification NTFS et son test d'installation natifs séparés.

EN: the macOS profile of the same fixture uses the dev CLI's native `RuntimePermissions` class with a distinct `_www` account, prepares the roots before Composer hooks and captures Darwin ACLs and identities before the first compilation. It exercises Symfony's `dev` cache, Twig compilation and cross-account writes without using the Linux production provisioner or reapplying ACLs. Dependencies come from the job-specific dev resolution, without modifying distributed manifests or lock files. This two-account PHP CLI test does not qualify Apache or the development Mac's PHP SAPI; real hosting qualification remains mandatory. Windows retains its separate native NTFS and installation qualification.

## Configuration automatique du CD Back / Automatic Back CD configuration

FR : à la finalisation, le PAT temporaire doit également disposer de `Variables:write` sur le dépôt Back et les interfaces sélectionnées (et `Actions:write` sur ces interfaces). Le Setup déduit `DEPLOY_PATH` du checkout canonique, `HEALTH_URL` de l’origine Back HTTPS et `RUNTIME_USER` du compte PHP HTTP réel non root. Il crée les variables GitHub Actions manquantes sur le dépôt identifié par le remote Git `origin` ; une valeur existante identique est conservée, une valeur différente bloque la finalisation pour éviter de rediriger un déploiement existant. Les identifiants BDD, les secrets SSH et le PAT ne sont jamais publiés. Le Setup ne déclenche pas le CD Back et n’active pas le déploiement au push. En cas d’échec, reprendre la finalisation sans réinitialiser la BDD. Sans PAT et sans interface configurée, la configuration CD Back reste manuelle. Le premier clone par CD nécessite toujours DEPLOY_PATH et, pour des comptes distincts, RUNTIME_USER avant le Setup ; le clone manuel ne nécessite aucune variable GitHub avant le Setup.

EN: at finalization the temporary PAT also requires `Variables:write` on the Back and selected interface repositories (`Actions:write` on selected interfaces). Setup derives the canonical checkout DEPLOY_PATH, HTTPS Back HEALTH_URL and actual non-root PHP HTTP RUNTIME_USER. It creates missing repository Actions variables on the Git origin; matching existing values are preserved and divergent values prevent completion to avoid redirecting an existing deployment. No database credentials, SSH secrets or PAT are published. Setup neither dispatches Back nor enables automatic push deployment. On failure resume finalization without resetting the database. Without a PAT and configured interfaces, configure Back CD manually. Initial CD cloning still requires DEPLOY_PATH and, for separate accounts, RUNTIME_USER before Setup; manual cloning does not require repository variables first.
