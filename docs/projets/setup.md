# Setup Wizard PHP natif

> Nouvelle implémentation du 22/11/2026, en PR draft.
> Voir [ADR 0011](../adr/0011-bootstrap-php-natif.md).

## Principe

Un seul wizard sert les deux environnements. Le front controller PHP
intercepte les quatre chemins **avant de démarrer le Kernel Symfony** :

| Mode | Première page | Deuxième page | Accès |
| --- | --- | --- | --- |
| Local | /setup | /setup/admin | Loopback uniquement |
| Production | /prod_settings | /prod_settings/admin | Première installation |

Le bootstrap PHP utilise Composer pour charger les validateurs existants,
pas le Runtime Symfony pour gérer les formulaires. Les opérations techniques
restent dans Tooling et les modules.

## Parcours local

La CLI lance automatiquement un serveur PHP sur 127.0.0.1 lors de
symsvel create-project. La commande symsvel setup reprend le wizard.

La phase 1 recueille le nom du projet, son domaine, les origines HTTP
réelles Back/BO/App/Front et les paramètres PostgreSQL, MySQL, MariaDB
ou SQLite. Les validateurs existants DatabaseConnectionConfig,
ProjectMetadata et ProjectUrlMapping sont réutilisés. L'installateur
génère backend/.env.local avec APP_ENV=dev, APP_SECRET aléatoire,
DATABASE_URL, les origines et les règles CORS exactes.

Il exécute ensuite symsvel:setup:database qui conserve la responsabilité
des migrations, de l'initialisation de Settings et des dictionnaires.
Après un échec, la commande est relançable depuis running sans effacer
les données ni ressaisir les identifiants.

La phase 2 initialise Languages, le premier administrateur, puis
déclenche symsvel:setup:complete (builds Svelte et marqueur completed).
L'authentification/2FA du BO reste contrôlée par les modules natifs.

## Parcours de production

Le développeur clone son Backend sur l'hébergement et exécute composer install.
Tooling reste installé pour les commandes du Setup. Le hook Composer de
synchronisation des interfaces ne s'exécute ni en APP_ENV=prod, ni sur un
clone Backend dépourvu de sources Svelte (aucun package.json dans les
composants voisins). La préparation des métadonnées Backend avant le cache
reste active. Les builds et publications Svelte relèvent exclusivement des CD.
Le domaine Backend doit pointer sur backend/public. Il ouvre ensuite
https://api.domaine.tld/prod_settings et remplit le même premier formulaire,
avec HTTPS obligatoire pour toutes les origines renseignées.

Le Setup enregistre backend/.env.local et secrets/.env avec APP_ENV=prod,
APP_DEBUG=0, un APP_SECRET aléatoire, DATABASE_URL et les origines.
Les URL des dépôts BO (obligatoire), App et Front sont stockées dans
.symsvel/production.json, avec les chemins de publication confirmés, sans le PAT GitHub.

En phase 2, le choix est migrations Doctrine et premier administrateur,
ou import d'un dump SQL texte contenant un administrateur existant.
Un PAT fine-grained Variables:write sur Back et les interfaces configure les variables CD, y compris PUBLIC_API_URL et DEPLOY_PATH pour les interfaces, puis
Actions:write sur les interfaces permet de déclencher leurs CD deploy.yml sur main. Les chemins sont proposés à côté du backend ou saisis explicitement selon la case d’hébergement distinct. Les chemins doivent être dédiés et ne pas se recouvrir. Une valeur GitHub existante différente bloque le déclenchement sans écrasement.

Si GitHub refuse une demande de CD, le Setup n'est pas clos et la
finalisation peut être reprise avec un nouveau PAT, sans réinitialiser
la BDD. Une demande acceptée (HTTP 204) ne prouve pas la publication
réussie des fichiers sur le VPS.

## Sécurité et cycle de vie

Le .env Git est minimal et ne contient aucun secret de production.
Avant une installation terminée, les autres routes HTTP du Backend
renvoient 503, sans démarrer Symfony. Le wizard applique une session
PHP native, un jeton CSRF, SameSite Strict, HttpOnly et Secure sur HTTPS.

Le cycle persistant de Tooling est :
pending → running → database_ready → completed.

Une fois completed, le Setup refuse toute réouverture. Sur le VPS
uniquement, son fichier StandaloneSetup.php est supprimé. Un futur
git pull peut le restaurer, mais le marqueur completed persiste :
la route reste verrouillée. Aucun fichier du poste de développement
ou dépôt GitHub n'est modifié par le nettoyage du VPS.

Le compte serveur exécutant PHP doit pouvoir écrire dans .symsvel,
backend/.env.local et secrets/.env. Le binaire CLI PHP 8.4 et les
extensions PDO nécessaires doivent être disponibles. La variable
SYMSVEL_PHP_CLI peut désigner explicitement le CLI du VPS (chemin absolu recommandé, ou nom résolu via PATH). Le Setup et les commandes Tooling partagent le résolveur `PhpCliExecutableResolver`, qui utilise le `PhpExecutableFinder` de Symfony en l'absence de réglage explicite. Le binaire sélectionné doit être absolu, exécutable et correspondre à PHP CLI >= 8.4. Un réglage invalide est refusé ; aucun chemin propre au VPS n'est imposé. La résolution fonctionne également sans PATH si le binaire natif est disponible dans PHP_BINDIR. Le Setup et Tooling doivent être installés sur des versions compatibles du même canal. En développement, la CI vérifie le contrat avec Tooling dev sans modifier le lock stable versionné.

En cas d'échec d'une commande du Setup, consulter `.symsvel/setup-error.log`
à la racine du projet (fichier privé 0600, dernier échec uniquement).
Les URL et lignes identifiées comme sensibles sont masquées ; la sortie des
commandes recevant des identifiants administrateur sur stdin est omise.
Le journal reste réservé aux administrateurs du serveur et est supprimé
à la finalisation réussie en production.

## Validation indispensable

La CI vérifie lint PHP, PHPUnit, et un smoke HTTP : le wizard s'ouvre
sans APP_SECRET, une route hors Setup reçoit 503 et un POST sans CSRF
est rejeté. Le chantier ne sera pas clos avant des installations
locales fraîches, les quatre SGBD ciblés, le CT VPS Choralys,
les CD BO/App/Front déclenchées depuis le Setup, les droits FPM
et la suppression effective du bootstrap après finalisation.

Les décisions et diagnostics historiques restent dans les ADR
et l'historique Git, sans être des instructions d'installation actives.

## Canal SymSvel sur un clone neuf

Le fichier privé backend/.symsvel/project.json ne se versionne pas.
Avant toute commande Tooling en production, le bootstrap lit la contrainte
symsvel-framework/core dans le composer.json du projet pour recréer
le canal dev (contrainte dev-*) ou stable (version de release).
APP_ENV=prod reste indépendant du canal des packages. Un canal déjà
persisté dans backend/.symsvel n'est jamais remplacé par le wizard.

## Permissions locales et branding public

Le Setup local publie `backend/.env.local` en **0644** (propriétaire seul en écriture, lecture par le serveur HTTP local), conformément à ADR 0006 et à la séparation des identités CLI/HTTP. Le temporaire reste 0600 pendant l'écriture et la publication est atomique. Aucun compte ou groupe système n'est imposé. Ce mode convient à une machine de développement individuelle, pas à un serveur partagé ; l'accès au workspace reste sous la responsabilité de son propriétaire. Le Setup production conserve **0600** pour `.env.local` et `secrets/.env`.

Les deux parcours projettent le nom public validé dans `SYMSVEL_PROJECT_NAME_B64`, sans ouvrir les métadonnées privées `.symsvel/project.json` à PHP-FPM. Base64 est un encodage (pas un secret), utilisé pour préserver Unicode et les caractères interprétés par Dotenv. `/apiopen/project` lit cette valeur, valide le nom et ne retourne que `data.name`. Les déploiements antérieurs sans projection conservent le fallback historique. Tests : modes de fichier, retry, lecture Dotenv, nom public sans métadonnées privées.

## Transports e-mail facultatifs

Le choix `mails.transport` reste persisté par Settings. Mailpit, MailHog et smtp4dev utilisent les transports SMTP locaux nommés de Symfony ; aucun service n'est installé ou sondé pendant le Setup. Les DSN de SMTP personnalisé (`MAILER_DSN`) et de Mailtrap (`MAILTRAP_DSN`) sont facultatifs et vides par défaut. Le développeur configure seulement les DSN utilisés, dans son environnement ou `.env.local`. Le transport natif Symfony est créé à la première livraison de ce transport via `ConfiguredTransportFactory`, sur le modèle du transport différé Brevo : une valeur manquante ou invalide ne bloque jamais l'initialisation des autres transports, la liste des admins ni le Setup. Si le transport concerné est sélectionné pour un envoi, il échoue explicitement sans fallback ni suppression silencieuse du message. Un `null://null` explicitement configuré reste un choix Symfony volontaire, non un défaut. Les tests vérifient le conteneur réel sans DSN facultatif, le routage sur un autre transport sans accès réseau et le refus des configurations absentes ou invalides. CT réel Mailpit requis.

## Choix du mot de passe administrateur

Le wizard natif affiche les cinq critères en direct (rouge/vert avec symbole) et une jauge indicative : au moins 12 caractères Unicode, une majuscule, une minuscule, un chiffre et un caractère spécial (ponctuation ou symbole). Le serveur valide indépendamment les mêmes règles que la politique Auth des nouveaux mots de passe, ainsi que le plafond technique de 1024 octets UTF-8 et l'absence de NUL. Le contrôle est indépendant du Kernel Symfony. La confirmation reste obligatoire. L'import d'une base existante et les mots de passe déjà enregistrés ne sont pas concernés. Le score visuel ne mesure pas l'entropie réelle.

La jauge affiche au moins un segment dès la première saisie et réserve son niveau maximal aux mots de passe conformes.

## Technical diagnostics (ADR 0012)

Project metadata, production repository configuration and production environment publication report storage and filesystem failures in English. Existing form validation messages and Setup interface text are unchanged; they belong to the interface localization workstream. Private file formats, permissions, atomic publication, channel retention, secret handling and the existing Setup error redaction remain unchanged.

Database connection and server-version failures, native SQL import failures and temporary administrator storage diagnostics are also in English. Field validation messages remain part of the Setup interface localization workstream. Connection validation, native SQL client arguments, manual recovery warnings, suppression of client stderr, password hashing and private storage safeguards are unchanged.

Standalone Setup technical failures involving sessions, channel provenance, local environment publication, database configuration and console execution are reported in English. The private command log, sensitive-line redaction (including legacy French password wording), credential-bearing command omission, Setup state transitions and the HTTP interface text remain unchanged. CD dispatch messages and their existing success recognition are handled separately.

Production CD dispatch diagnostics are emitted in English. The internal dispatcher returns display messages and the count of HTTP 204 responses separately. Production Setup requires that count to equal the configured repository count before completion; invalid URLs, refused requests and transport errors never count as accepted. The PAT remains transient, requests still target deploy.yml on main, and a 204 acknowledges dispatch only, not publication. Symfony MockHttpClient regression tests cover acceptance, mixed results, invalid configuration and transport failure without contacting GitHub.

The final technical-output audit covers the production bootstrap removal warning. If cleanup fails after completion, Setup still reports that access is locked by setup.json and advises checking permissions, now in English. A source-order regression check protects the existing completion-before-removal ordering without deleting the actual bootstrap. Browser page text, field validation, HTTP access-denial messages and recovery instructions remain in the separate interface localization workstream. The audit does not replace local crash-test qualification.

## Stockage documentaire / Document storage (PR draft)

FR : si Documents est installé, les deux Setup affichent un champ URL publique facultatif. Tooling valide puis prépare le dossier frère storage et fournit STORAGE_ROOT/STORAGE_PUBLIC_URL aux écrivains d'environnement existants. Une URL vide sélectionne l'origine Back configurée avec /media/ ; une URL explicite désigne directement le dossier public et impose HTTPS en production. Les fichiers d'environnement restent non versionnés, la copie privée production et les permissions actuelles sont conservées. Les valeurs sont vérifiées par le parseur Dotenv avant publication. Les projets sans Documents ne voient pas ce champ et leurs configurations sont inchangées. Les nouveaux textes emploient Symfony Translation avant démarrage du Kernel, FR/EN avec fallback EN ; les autres textes historiques du wizard ne sont pas modifiés. Le provisionneur Tooling doit être compatible. La CI séparée teste les sources réelles de la branche Documents et du commit Tooling de la PR #88 sans modifier les dépendances stables. Aucun alias HTTP ni ACL n'est créé par cette étape : accès effectif, protection des espaces privés, droits PHP/serveur, déploiement et CT restent à qualifier. Aucun merge ni changement du manifeste natif avant coordination.

EN: when Documents is installed, both Setup paths expose an optional public URL field. Tooling validates and prepares sibling storage, returning STORAGE_ROOT/STORAGE_PUBLIC_URL to the existing environment writers. Blank selects the configured Back origin with /media/; an explicit URL points directly at the public directory and requires HTTPS in production. Environment files remain unversioned, production private copy and existing modes preserved. Values are verified by the Dotenv parser before publication. Projects without Documents see no field and retain their configuration. New text uses Symfony Translation before Kernel startup with FR/EN and EN fallback; other historical wizard strings remain untouched. Compatible Tooling is required. Separate CI exercises actual Documents branch and Tooling PR #88 commit sources without changing stable dependencies. This step creates no HTTP alias or ACL: actual access, private-space isolation, PHP/server permissions, deployment and crash tests remain to qualify. No merge or native manifest changes before coordination.

### Publication HTTP directe / Direct HTTP publication

FR : conformément au contrat existant, Setup ne configure pas le serveur HTTP ni ses vhosts. Avec STORAGE_PUBLIC_URL vide, l'alias /media/ de l'origine Back doit viser exclusivement storage/public/. Exemple Nginx : [nginx-documents.conf.example](../examples/nginx-documents.conf.example), à adapter au chemin physique et à inclure dans le bloc server Back. Le bloc statique exclut le handler PHP global, les extensions non autorisées, les chemins cachés, les liens symboliques et le listing ; seuls GET/HEAD sont autorisés et les MIME publics sont explicites. Le serveur ne doit pas appliquer de fallback applicatif ou de réécriture vers PHP pour cet emplacement ; vérifier les directives héritées (notamment error_page et les en-têtes HTTP). Si une URL dédiée est renseignée, configurer son vhost/alias vers le seul dossier public avec les mêmes restrictions, sans interpréteur de scripts. Ne jamais exposer le dossier storage lui-même, même temporairement. Les liens physiques malveillants créés par un acteur capable d'écrire directement dans les dossiers restent hors de ce modèle de confiance : seuls les processus autorisés doivent pouvoir écrire dans le stockage. La fixture Nginx démarre un serveur local non privilégié, utilise le véritable exemple et teste réponse statique, MIME, nosniff, HEAD, méthodes interdites, scripts, liens symboliques, listing et accès aux espaces protégés. Elle qualifie l'alias local Nginx, pas la configuration réelle du VPS, les permissions FPM, Apache, le vhost dédié ou les paramètres d'un CDN tiers. Adapter et vérifier ces déploiements avant exposition.

EN: consistent with the existing contract, Setup does not configure the HTTP server or its virtual hosts. With blank STORAGE_PUBLIC_URL, the Back origin's /media/ alias must point exclusively at storage/public/. Nginx example: [nginx-documents.conf.example](../examples/nginx-documents.conf.example), adapted to the physical path and included in the Back server block. The static location excludes the global PHP handler, unapproved extensions, hidden paths, symlinks and directory listings; only GET/HEAD are allowed and public MIME types are explicit. Do not configure application fallbacks or PHP rewrites for this location; check inherited directives (especially error_page and HTTP headers). For an explicit dedicated URL, configure its virtual host/alias for the public directory alone with equivalent restrictions and no script interpreter. Never expose the storage root itself, even temporarily. Malicious hard links created by actors with direct write access are outside the trust model: only authorized processes may write to storage. The Nginx fixture launches an unprivileged local server, uses the actual example and verifies static response, MIME, nosniff, HEAD, rejected methods, scripts, symlinks, directory listing and protected-space access. It qualifies the local Nginx alias, not the actual VPS configuration, FPM permissions, Apache, dedicated virtual hosts or third-party CDN settings. Adapt and verify those deployments before exposing files.

### Qualification du volume / Volume qualification

FR : la CI Documents utilise désormais le commit Tooling dcbe3de87d09d0edf2548152d71a45ba7b7da670, qualifié sous Linux, macOS et Windows. Avant de publier les variables, le Setup appelle le provisionneur qui teste réellement l’écriture, la synchronisation, les liens physiques, la relecture et le nettoyage sous l’identité courante. Les deux diagnostics d’échec de qualification et de nettoyage sont traduits à partir des catalogues natifs Tooling, FR/EN avec fallback EN ; un refus empêche la publication de la configuration. Les tests intégrés vérifient les deux traductions et le refus d’écriture réel lorsque les permissions POSIX sont effectives. Cela ne valide pas les droits d’un compte PHP-FPM distinct, ni les ACL du serveur HTTP ; ces CT restent nécessaires. Aucun changement de dépendance stable, aucun merge.

EN: Documents CI now uses Tooling commit dcbe3de87d09d0edf2548152d71a45ba7b7da670, qualified on Linux, macOS and Windows. Before environment publication, Setup calls the provisioner to exercise actual writes, synchronization, hard links, readback and cleanup under the current identity. Both qualification and cleanup failure diagnostics use native Tooling catalogues, FR/EN with EN fallback; a refusal prevents configuration publication. Integration tests check both translations and actual write denial when POSIX permissions are effective. This does not qualify a separate PHP-FPM account or HTTP server ACLs; those crash tests remain necessary. No stable dependency change or merge.

### Conservation lors des CD / CD preservation

FR : la fixture native de livraison vérifie maintenant la conservation du volume documentaire frère lors du clone, des mises à jour et de la reprise du SHA exact après échec. Aucun changement du transport ni des permissions du stockage. Voir [le contrat de livraison](../guides/05-deployment/03-livraison.md) pour le périmètre et les limites de ces tests.

EN: the native delivery fixture now verifies preservation of the sibling document volume through cloning, updates and exact SHA recovery after failures. No changes to the transport or storage permissions. See the [delivery contract](../guides/05-deployment/03-livraison.md) for test scope and limitations.

### Qualification assemblée / Assembled qualification

FR : le job Documents utilise les commits qualifiés Tooling 96eb692 et Documents 2e395be. Il étend la fixture d'assemblage native de maintenance avec une source Composer path optionnelle pour Documents, uniquement dans un projet temporaire BO-only. La résolution, le registre, le bundle, les migrations natives, le kernel prod, les deux commandes de récupération, le fallback EN et le verrou HTTP réel sont exercés sur SQLite. Une seule alias de service publique, exclusivement dans le projet de test, permet de résoudre DocumentService depuis le vrai conteneur. Le verrou HTTP est testé directement avec la même primitive native que la récupération ; il ne s'agit pas d'une preuve d'arrêt des producteurs hors HTTP. Le job Mails existant et le mode de qualification maintenance à trois arguments sont conservés. Aucun manifeste natif, verrou Composer stable, configuration de production ni merge vers dev modifié. Les CT sur hébergement réel restent nécessaires.

EN: the Documents job uses qualified Tooling 96eb692 and Documents 2e395be commits. It extends the existing native maintenance assembly fixture with an optional Documents Composer path source, solely in a disposable BO-only project. Resolution, inventory, bundle, native migrations, prod kernel, both recovery commands, EN fallback and actual HTTP locking are exercised on SQLite. A test-only public service alias resolves DocumentService from the actual container. HTTP locking is tested directly through the same native primitive as recovery; it does not prove that non-HTTP writers are stopped. The existing Mails job and three-argument maintenance qualification mode are preserved. No native manifest, stable Composer lock, production configuration or merge into dev. Actual hosting crash tests remain necessary.

### Configuration littérale de la fixture / Literal fixture configuration

FR : l'assemblage Documents utilise DocumentStorageSetup::prepare, assertParameters et encode pour publier les variables dans .env.local, comme les writers natifs. L'encodage JSON brut de la première fixture pouvait conserver les antislashs d'échappement des barres obliques lors de l'interprétation Dotenv et produire un chemin non absolu. La fixture vérifie le chemin exact et l'URL vide par le parseur Symfony avant le boot, puis la racine effectivement chargée par Dotenv avant de résoudre le service. En cas d'échec, les journaux HTTP sont regroupés séparément et une annotation CI désigne l'erreur principale. Aucun changement de comportement runtime ni désactivation des avertissements de dépréciation.

EN: the Documents assembly uses DocumentStorageSetup::prepare, assertParameters and encode to publish .env.local values, like the native writers. Raw JSON encoding in the first fixture could retain escaped slash backslashes when parsed by Dotenv and produce a non-absolute path. The fixture checks the exact path and empty URL using the Symfony parser before boot, then checks the root actually loaded by Dotenv before resolving the service. On failure, HTTP logs are grouped separately and a CI annotation identifies the primary error. No runtime behavior change or suppression of deprecation warnings.

### Identité documentaire et refus de permissions / Document identity and permission refusals

FR : conformément à l'ADR Documents du 03/12/2026, le Setup PHP et les traitements documentaires utilisent une identité d'écriture unique. Le job Documents utilise désormais Tooling 724fe75 (CI #1272 verte) et Documents a78ec88 (QA #25 verte). Le Setup ne reproduit aucun contrôle d'ACL : il conserve la délégation au provisionneur et traduit les deux nouveaux diagnostics identity_mismatch et unsafe_permissions à partir de ses catalogues natifs. Un refus intervient avant publication des variables ; aucune modification des permissions existantes, aucun changement de propriétaire. Les tests vérifient les deux catalogues FR/EN et le fallback EN, puis le refus réel d'un dossier privé trop permissif en Setup local et production, l'intégrité de son contenu, l'absence de résidu et de publication d'environnement, ainsi que la reprise après correction externe des droits. Le refus du second propriétaire même avec ACL d'écriture est qualifié dans Tooling. Les permissions des descendants, les comptes PHP-FPM/CLI effectifs, les verrous natifs partagés avec le compte de livraison, l'alias statique et les ACL NTFS/macOS restent des préconditions d'hébergement à qualifier ; un probe POSIX ne les remplace pas. Aucun changement de manifeste natif ou de verrou Composer stable.

EN: following the Documents ADR dated 2026-12-03, PHP Setup and document processing use a single writing identity. The Documents job now uses Tooling 724fe75 (green CI #1272) and Documents a78ec88 (green QA #25). Setup does not duplicate ACL checks: it delegates to the provisioner and translates the new identity_mismatch and unsafe_permissions diagnostics from its native catalogues. Refusal occurs before environment publication; existing permissions and owners are not changed. Tests verify both FR/EN catalogues and EN fallback, actual rejection of an overly permissive private directory in local and production Setup, preserved contents, absence of probe residue or environment publication, and successful retry after external permission correction. Tooling qualifies refusal of a second owner even with a write ACL. Descendant permissions, actual PHP-FPM/CLI accounts, native locks shared with the deployment account, static alias and NTFS/macOS ACLs remain hosting qualification prerequisites; a POSIX probe does not replace them. No native manifest or stable Composer lock change.

### Récupération assemblée avec comptes distincts / Assembled recovery under distinct accounts

FR : le job Documents utilise Tooling a5aac2b (CI #1274 verte). Après les tests natifs de maintenance existants, la fixture Linux attribue uniquement son répertoire de contrôle et ses trois fichiers natifs à un second compte non privilégié, distinct du compte Symfony propriétaire du stockage. Elle vérifie les refus d'écriture sur le répertoire et les deux verrous existants, un journal de livraison synthétique dans un répertoire Git temporaire traversable mais non lisible, la prise du verrou de transition par un processus réel sous l'identité de livraison, le refus par Symfony Console (FR et fallback EN), les métadonnées préservées, puis la récupération réelle et l'exclusion HTTP sous le compte documentaire. Les inodes, modes et propriétaires des verrous restent inchangés. Le transfert d'identité concerne exclusivement la fixture CI et est annulé pour son nettoyage ; aucun changement de permissions ni du transport CD dans un projet installé. L'état Git synthétique ne constitue pas un test de concurrence du transport complet. Les livraisons doivent être suspendues et les écrivains hors HTTP arrêtés avant toute récupération ; l'option --writers-stopped porte cette confirmation. Les CT PHP-FPM, droits d'ancêtres, verrous, sauvegardes et accès HTTP réels restent nécessaires.

EN: the Documents job uses Tooling a5aac2b (green CI #1274). After existing native maintenance tests, the Linux fixture assigns only its control directory and three native files to a second unprivileged account, distinct from the Symfony storage owner. It verifies denied writes to the directory and both existing locks, a synthetic pending delivery journal in a temporary searchable but unreadable Git directory, an actual transition lock holder under the deployment identity, Symfony Console refusals (FR and EN fallback), unchanged metadata, then actual recovery and HTTP exclusion under the document account. Lock inodes, modes and ownership remain unchanged. Ownership transfer applies exclusively to the CI fixture and is reversed for cleanup; no permission or CD transport change in an installed project. Synthetic Git state does not qualify full transport concurrency. Delivery must be suspended and non-HTTP writers stopped before recovery; --writers-stopped carries that confirmation. Actual PHP-FPM, ancestor rights, locks, backups and HTTP access still require hosting crash tests.

### Parcours HTTP consommateur / Consuming business HTTP flow

FR : la qualification assemblée ajoute un contrôleur et une table métier exclusivement dans le projet SQLite temporaire CI. Le contrôleur utilise BoAccessGate natif (Auth/Admins/ACL), sélectionne la relation par objet et acteur autorisé, puis délègue à DocumentService et DocumentResponseFactory ; aucun endpoint générique basé sur un identifiant documentaire ni nouveau mécanisme de sécurité. Les comptes supplémentaires et tokens sont des fixtures (pas un test de connexion interactive/2FA). Les scénarios couvrent multipart réel, politique de taille et MIME détecté indépendamment du MIME client, diagnostics FR/EN, ACL refusée, mauvais contexte, autre acteur, objet inconnu, absence de route générique, refus de remplacement, stockage privé dans le dossier métier, octets exacts et SHA-256 persisté, aperçu PNG, téléchargement avec nom UTF-8, CORS natif, en-têtes de sécurité, HEAD et Range non pris en charge (réponse complète), documents pending et fichiers manquants/tronqués, maintenance fonctionnelle et révocation de session. Des instantanés SQL et fichiers contrôlent les refus et lectures. Aucun contrôleur métier, table, compte ou route ajouté au Back distribué ; les sources sont sous tests/Fixtures, copiées uniquement dans l'assemblage CI. La relation de démonstration est mono-écrivain : la concurrence, la rétention et la compensation de rattachement restent au module consommateur. Le test vérifie la taille à la lecture, pas un recalcul SHA-256 systématique ni un antivirus. L'intégration navigateur BO/App et les CT hébergement restent à qualifier.

EN: assembled qualification adds a business controller and table solely to the disposable CI SQLite project. It uses native BoAccessGate (Auth/Admins/ACL), selects the relationship by authorized object and actor, then delegates to DocumentService and DocumentResponseFactory; no generic document-ID endpoint or new security mechanism. Additional accounts and tokens are fixtures, not a test of interactive login/2FA. Scenarios cover real multipart, size policy and detected MIME independent of the client MIME, FR/EN diagnostics, denied ACL, wrong context, another actor, unknown object, no generic route, replacement refusal, private business-folder storage, exact bytes and persisted SHA-256, PNG preview, UTF-8 download name, native CORS, security headers, HEAD and unsupported Range (full response), pending documents, missing/truncated files, functional maintenance and session revocation. SQL/file snapshots check denials and reads. No business controller, table, account or route is added to distributed Back; sources live under tests/Fixtures and are copied only into the CI assembly. The sample relation is single-writer: concurrency, retention and attachment compensation belong to the consuming module. Tests check length on read, not per-read SHA-256 recalculation or antivirus. BO/App browser integration and hosting CT remain outstanding.

### Qualification croisée navigateur et Back réel / Cross-origin browser and real Back qualification

FR : le job Documents assemble aussi le BO 615e524 (CI #214, deux jobs verts) avec les vrais composants et dictionnaires Documents. Le banc Chromium utilise le client, la session et les composants réels, le Back assemblé SQLite sur un port distinct et la politique CORS native. Seules la remise initiale du jeton et la fermeture locale de session sont simulées, avec de vrais tokens émis par TokenIssuer pour les comptes de fixture ; /me, multipart, lectures, ACL, refus, santé et Settings sont des appels HTTP réels. Aucun bypass du contrôle d'accès métier. Le test exige une origine navigateur distincte, l'aperçu réellement décodé, le téléchargement exact, les refus MIME/taille/ACL/propriétaire, la limite binaire navigateur, le 503 fonctionnel, la reprise après sonde et l'absence de cookie de refresh dans les requêtes métier. Un contrôle final SQL et filesystem compare la métadonnée SHA-256 et les octets et vérifie l'absence de rattachement, de fichier ou de métadonnée pour les uploads refusés. L'exception CORS loopback est limitée au .env.local jetable du test, les origines de production et le code distribué sont inchangés ; les jetons de fixture ne sont ni journalisés ni versionnés, la configuration temporaire est supprimée. Le test ne remplace pas la qualification 2FA/cookies, les tests de maintenance technique et verrous déjà couverts séparément, ni les CT sur PHP-FPM, CDN ou App. Aucun merge ni publication.

EN: the Documents job also assembles BO 615e524 (CI #214, both jobs green) with actual Documents components and dictionaries. Chromium uses the real client, session and components, the assembled SQLite Back on a distinct port and native CORS policy. Only initial access-token delivery and local session teardown are simulated, using actual TokenIssuer tokens for fixture accounts; /me, multipart, reads, ACL, denials, health and Settings are real HTTP requests. No business authorization bypass. The test requires a distinct browser origin, actual image decoding, exact download bytes, MIME/size/ACL/owner denials, the browser binary bound, functional 503, recovery after a probe and no refresh cookie on business requests. Final SQL/filesystem verification checks SHA-256 metadata and bytes and verifies no attachment, file or metadata for denied uploads. The loopback CORS exception is confined to disposable test .env.local; production origins and distributed code remain unchanged; fixture tokens are neither logged nor committed and temporary configuration is removed. This test does not replace 2FA/cookie qualification, separately covered technical maintenance and lock tests, or actual PHP-FPM, CDN and App CT. No merge or publication.

FR : la réponse native /apibo/auth/me inclut également maintenance: false lorsque le Back est ouvert. La fixture Chromium vérifie explicitement ce champ, l'identifiant et le contexte BO ; elle ne réduit pas le contrat à la réponse simulée précédente. Correctif de test uniquement, sans changement de la session ni de l'API.

EN: the native /apibo/auth/me response also includes maintenance: false when Back is open. The Chromium fixture explicitly verifies this field, the actor ID and BO context instead of assuming the previous simulated response shape. Test-only correction; no session or API change.

### Manifeste natif et préparation CT / Native manifest and CT preparation

FR : Documents est ajouté à la liste commune du manifeste, jamais à une liste conditionnelle App. La CLI dev lit déjà ce manifeste et délègue une transaction unique ; aucune nouvelle commande ni ACL documentaire. La CI résout les variantes BO seul, complète et Tracking. L'assemblage Maintenance provisionne aussi le stockage lorsque Documents est installé ; la fixture vérifie le bundle et l'absence de routes génériques. La qualification Documents utilise les versions Tooling et BO mergées sur dev et la recette du module corrigée. Le job Mails est exécuté aussi sur les PR vers dev avant promotion. Le CT Windows vérifie le volume persistant, les deux tables, l'activation réelle du bundle et l'absence de route Documents. Les migrations, les synchronisations Svelte et les vérifications d'installation restent celles du framework. Le manifeste ne publie pas la recette Flex ; son déploiement est une précondition distincte. Aucune promotion main ou release.

EN: Documents joins the shared manifest, never the conditional App list. Dev CLI already reads this manifest and delegates one transaction; no new command or document ACL. CI resolves BO-only, full and Tracking variants. Maintenance assembly also provisions storage when Documents is installed; the fixture checks bundle activation and absence of generic routes. Documents qualification uses Tooling and BO revisions merged to dev and the corrected module recipe. Mails job runs on dev-target PRs before promotion. Windows CT checks the persistent volume, both tables, actual bundle activation and absence of Documents route import. Migrations, Svelte synchronization and installation checks remain native. Manifest does not publish the Flex recipe; deployment is a separate prerequisite. No main promotion or release.

FR : la CI Windows #637 a échoué avant Setup, sur la résolution Composer de ext-fileinfo. Le job active désormais explicitement fileinfo et le vérifie avant create-project. L'extension reste obligatoire pour la détection MIME réelle ; aucune option de contournement, aucun changement de package ni du stockage. Le guide de prérequis et le guide Windows sont synchronisés.

EN: Windows CI #637 failed before Setup during Composer resolution of ext-fileinfo. The job now explicitly enables fileinfo and verifies it before create-project. The extension remains required for actual MIME detection; no bypass, package or storage change. Prerequisite and Windows guides are synchronized.


## Identité documentaire locale / Local document writer

FR : le wizard intégré tourne sous l'identité CLI. Si la CLI POSIX transmet l'UID du compte HTTP distinct (détecté ou sélectionné avec SYMSVEL_HTTP_USER), le Back vérifie l'identité et les modes du stockage natif avant la finalisation et avant la création du premier administrateur. Sur un volume neuf et vide, transférer explicitement la propriété des quatre répertoires natifs au compte HTTP après la phase 1, sans élargir les permissions et sans opération récursive. Qualifier le probe physique sous ce compte avant la première opération documentaire ; le contrôle du wizard est seulement une vérification de métadonnées. Le formulaire de phase 2 présente le diagnostic traduit FR/EN, fallback EN. Aucun changement de la production, aucune élévation de privilèges dans le Back, aucune modification automatique des ACL.

EN: the embedded wizard runs as the CLI identity. When the POSIX CLI passes the UID of a distinct HTTP account (detected or selected using SYMSVEL_HTTP_USER), Back checks the native storage owner and modes before completing Setup and before creating the first administrator. On a new empty volume, explicitly transfer ownership of the four native directories to the HTTP account after phase 1, without widening permissions or recursive changes. Qualify the physical probe under that account before the first document operation; the wizard check only inspects metadata. The phase 2 form displays FR/EN diagnostics with English fallback. No production change, privileged operation in Back or automatic ACL modification.


## Correction des saisies / Correcting input

FR : dans les deux parcours natifs, une erreur de validation identifiable renvoie la phase courante en HTTP 422, avec un résumé en tête, un message et une bordure rouge sur le ou les champs concernés (aria-invalid). Les valeurs non sensibles soumises sont conservées dans la réponse, sans session de brouillon ; les mots de passe, PAT et fichiers importés sont à ressaisir. Les suggestions d'origine et de port ne remplacent pas les valeurs réaffichées. Les validations de saisie de phase 2 interviennent avant les migrations, l'import ou la création de compte ; une panne technique conserve le mécanisme de reprise existant. Les nouveaux diagnostics sont traduits FR/EN avec fallback EN. Le contrôle d'identité documentaire reste obligatoire et son diagnostic apparaît en tête de phase 2.

EN: both native flows return the current phase with HTTP 422 on identifiable input errors, a summary at the top and red invalid-field borders and messages (aria-invalid). Submitted non-sensitive values are preserved in the response without storing a draft session; passwords, PATs and upload files must be entered again. Origin and port suggestions do not overwrite redisplayed values. Phase 2 input checks precede migrations, imports and account creation; technical failures retain the existing recovery path. New diagnostics use FR/EN with English fallback. The document writer check remains mandatory and its diagnostic appears at the top of phase 2.


## Stockage local préparé par la CLI / CLI-prepared local storage

FR : sur macOS/Linux, la CLI prépare le stockage avant le wizard et réalise le probe natif sous le compte HTTP choisi. Le wizard local accepte uniquement l'indication de qualification issue de son environnement de processus ; aucun champ HTTP ne peut définir cette indication. Il vérifie à nouveau les quatre propriétaires/modes et normalise l'URL publique, sans écriture documentaire sous le compte développeur. La phase 2 conserve son contrôle d'identité. Le Setup production utilise toujours son provisionnement et son probe physiques propres. Si une autorisation système est refusée, relancer symsvel setup depuis le projet après résolution ; aucun reset nécessaire. Le transfert est limité à un volume neuf ou vide et n'élargit aucune ACL. Windows conserve le parcours existant.

EN: on macOS/Linux, CLI prepares storage before the wizard and runs the native probe as the selected HTTP account. The local wizard only accepts the qualification indication from its process environment; no HTTP field can set it. It rechecks all four owners/modes and normalizes the public URL without document writes as the developer account. Phase 2 retains its identity check. Production Setup still provisions and physically probes storage itself. If system authorization is refused, resume with symsvel setup from the project after resolving it; no reset is needed. Transfer is limited to a new or empty volume and does not widen ACLs. Windows retains its existing flow.


### Suggestions d'origines / Origin suggestions

FR : modifier le domaine principal actualise les URL proposées des quatre composants (HTTP en local, HTTPS en production). Une URL personnalisée, y compris une URL facultative volontairement vide, reste inchangée. Après une erreur de validation, les URL correspondant aux suggestions du domaine soumis restent automatiques ; les valeurs personnalisées sont conservées. Pour réactiver une suggestion, saisir l'URL proposée pour le domaine courant. Les deux parcours sont qualifiés dans un navigateur réel.

EN: changing the main domain updates the four suggested component URLs (HTTP locally, HTTPS in production). A customized URL, including an intentionally empty optional URL, remains unchanged. After a validation error, URLs matching the submitted domain's suggestions remain automatic; customized values are preserved. To restore automatic behavior, enter the suggested URL for the current domain. Both flows are exercised in a real browser.

FR : si PHP-FPM utilise un compte différent du développeur, macOS/Linux peut demander votre **mot de passe système dans le terminal** (sudo), avant l'ouverture du navigateur. Il s'agit du mot de passe de votre session système, et non du mot de passe PostgreSQL/MySQL ni du futur administrateur SymSvel. Sudo n'affiche normalement aucun caractère pendant la saisie. Le mot de passe n'est ni lu ni stocké par SymSvel. Si sudo dispose déjà d'une autorisation valide, aucune saisie supplémentaire n'est nécessaire.

EN: if PHP-FPM runs under a different account, macOS/Linux may request your **system password in the terminal** (sudo) before opening the browser. This is your operating-system account password, not the PostgreSQL/MySQL password or the future SymSvel administrator password. Sudo normally displays no characters while typing. SymSvel neither reads nor stores the password. A valid cached sudo authorization may avoid another prompt.

## Racines runtime et identité PHP / Runtime roots and PHP identity

FR : avec le Back et Tooling compatibles, un clone neuf prépare `var/cache` et `var/log` pendant le précache Composer, avant `cache:clear`. Si le compte de déploiement et PHP HTTP sont distincts sous Linux, identifier explicitement le compte PHP réel depuis le terminal : `SYMSVEL_PRODUCTION_HTTP_USER=COMPTE composer install` (compte non root, `setfacl` disponible). La CD initiale transmet son `RUNTIME_USER` existant. Aucun compte n'est deviné en production ; sans variable, aucun droit additionnel n'est accordé. Les ACL automatiques distinctes sont limitées aux racines vides. En cas de reprise sur racines non vides, conserver les journaux et faire qualifier/provisionner les ACL par l'hébergement plutôt que relancer un transfert de droits. Le Setup vérifie les écritures sous l'identité HTTP réelle avant l'initialisation et avant les soumissions valides, sans changer les ACL. Les livraisons incrémentales ne reprovisionnent pas les droits. Les anciennes versions de Tooling sans ce contrat conservent le comportement précédent ; le nouveau mécanisme n'est alors pas actif. Les droits de traversée, les autres écritures nécessaires au Setup, les identités et permissions des descendants générés restent à qualifier sur l'hébergement réel. Aucun changement de vhost, de stockage documentaire ou de secrets.

EN: with compatible Back and Tooling, a fresh clone prepares `var/cache` and `var/log` during Composer precache before `cache:clear`. For distinct Linux deployment and HTTP PHP accounts, explicitly identify the actual PHP user from the terminal: `SYMSVEL_PRODUCTION_HTTP_USER=ACCOUNT composer install` (non-root account, native `setfacl` available). Initial CD forwards its existing `RUNTIME_USER`. Production accounts are never guessed; without the variable no extra access is granted. Automatic split-account ACLs are limited to empty roots. When resuming with nonempty roots, preserve logs and have the hosting environment qualify/provision existing ACLs instead of repeating permission grants. Setup probes writes under the actual HTTP identity before initialization and valid submissions, without changing ACLs. Incremental delivery does not reprovision permissions. Older Tooling without this contract retains its previous behavior; the new mechanism is inactive there. Parent traversal, other required Setup writes, identities and effective permissions on generated descendants remain subject to real hosting qualification. No virtual host, document storage or secret changes.

## Apache et PHP-FPM locaux / Local Apache and PHP-FPM

FR — Le Wizard local tourne sous PHP CLI. Le compte affiché est celui choisi pour le stockage. Si Apache et PHP-FPM utilisent des UID distincts, saisir le compte PHP réel du vhost à l’invite de la CLI ou définir SYMSVEL_HTTP_USER pour cette commande uniquement. Avec mod_php, choisir le compte des processus enfants Apache. Avec FastCGI, choisir celui du pool PHP du projet. Le Wizard vérifie le nom transmis par la CLI, l’UID qualifié et les propriétaires des quatre répertoires à chaque étape, reprise comprise. Il ne sonde pas le vhost externe. En cas d’écart, interrompre le Setup et vérifier le volume avant toute reprise. Changer la variable seule ne transfère aucun fichier.

EN — The local wizard runs under PHP CLI and displays the account selected for storage. When Apache and PHP-FPM have distinct UIDs, enter the actual virtual host PHP account at the CLI prompt or set SYMSVEL_HTTP_USER for this command only. For mod_php choose the Apache worker account. For FastCGI choose the project PHP pool account. The wizard checks the CLI-supplied name, qualified UID and ownership of all four directories at each stage, including resumption. It does not probe the external virtual host. If they differ, stop Setup and inspect the volume before resuming. Changing the variable alone does not transfer files.

FR : lors de la finalisation de production, le PAT temporaire Variables:write sur le dépôt Back permet de créer les trois variables CD (DEPLOY_PATH canonique, HEALTH_URL dérivée de l’origine Back, RUNTIME_USER issu de l’UID PHP courant non root). Le dépôt cible est uniquement le remote origin GitHub du checkout déployé. Les valeurs existantes identiques sont acceptées ; tout conflit impose une correction explicite dans GitHub. Les erreurs ne divulguent ni PAT ni réponse API ; la reprise après initialisation BDD reste possible, sans nouvelle migration. Aucun déclenchement Back, activation de CD automatique ou modification des secrets SSH.

EN: production finalization uses temporary Variables:write on Back to publish the three CD variables derived from canonical checkout, configured HTTPS Back origin and actual non-root PHP UID. Only the deployed checkout’s GitHub origin is targeted; identical existing values are accepted, conflicting ones require explicit correction in GitHub. API errors never disclose PAT or response bodies; finalization can resume without resetting the DB. No Back dispatch, auto-CD enablement or SSH secret changes.
