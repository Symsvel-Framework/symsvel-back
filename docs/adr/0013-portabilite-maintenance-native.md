# ADR 0013 : Portabilité et maintenance native / Portability and native maintenance

**Décision validée le 01/12/2026 ; implémentation en cours / Decision accepted on 2026-12-01; implementation in progress.**

## FR

Le socle doit être utilisable par un débutant et automatisable par un expert, sur macOS, Linux et Windows, avec Apache, Nginx ou IIS, sur hébergement applicatif (semi-dédié, VPS, dédié, cloud ou mutualisé évolué). Décision complémentaire validée le 02/12/2026 : PHP CLI et Composer accessibles sont des prérequis ; le FTP seul est hors périmètre et aucun parcours assisté FTP ne sera développé. SSH est requis uniquement pour le transport CD fourni ; une livraison manuelle avec terminal ou panneau de commandes compatible reste possible après qualification. Un CT client ne dicte jamais les prérequis du framework. Aucun hook Bash, sudo, Nginx ou SSH obligatoire pour le contrôle natif de maintenance ; les adaptations d'hébergement restent facultatives.

Deux états indépendants, combinés par OU : maintenance technique (fichier privé workspace/.symsvel/maintenance.json, présence = actif, identité de livraison pour reprise) et fonctionnelle (booléen Settings, false par défaut, BDD). Aucun miroir ni synchronisation fichier/BDD. Le Back contrôle le fichier avant Composer, Symfony et les routes Setup. Un marqueur illisible/malformé ou dangereux ne doit jamais rouvrir le service. Tooling pilote le verrou technique, les checkpoints, migrations et synchronisations ; la CD ne modifie jamais Settings. Le BO ne peut jamais lever le verrou technique. La maintenance fonctionnelle permet à un administrateur habilité de maintenir l'accès de gestion BO et d'en sortir, sans autoriser les opérations métier bloquées. La politique de contrôle d'accès réutilise Auth/ACLs/Settings.

Les réponses JSON exposent le booléen maintenance avant data/error, et un en-tête X-SymSvel-Maintenance pour les réponses sans corps JSON (dont 204). Une maintenance renvoie HTTP 503 avec maintenance=true et code machine maintenance, sans dépendance de traduction côté Back natif. Préflight CORS strict autorisé seulement pour les origines configurées ; pas de wildcard ni élargissement des cookies Auth. BO/App/Front centralisent la détection dans le client API et le layout, avec une route /maintenance statique et personnalisable, traductions FR/EN embarquées et fallback EN, contrôle au démarrage même sans API métier, sondage de disponibilité et reprise automatique. Ne pas assimiler n'importe quelle 503 ou panne réseau à un état confirmé de maintenance. L'accès BO de gestion fonctionnelle et sa sortie doivent être testés.

Ne pas muter le code ou les dépendances avant que le verrou soit visible et les requêtes/opérations d'écriture déjà engagées drainées. Les workers/cron ne passent pas nécessairement par le front controller. Un verrou PHP doit être qualifié sur les SAPI et systèmes de fichiers concernés (notamment IIS/FastCGI et concurrence multithread) ; pas de promesse universelle de flock. Les transferts doivent préserver le marqueur et le point d'entrée pendant toute la livraison ; prévoir un bootstrap initial compatible avant la première mise à jour. Le transfert manuel statique peut utiliser FTP/FTPS et la maintenance fonctionnelle ; pour le Back, celle-ci ne protège pas un runtime partiellement transféré, donc un verrou technique ou une fenêtre d'arrêt réelle est nécessaire. Aucune console Web arbitraire. Pas de second moteur de migrations.

La livraison Back conserve le SHA/journal exact et le checkpoint en cas d'échec. Ne retirer le marqueur technique qu'après validation réelle de la version et des opérations (une réponse 503 native n'est pas une preuve de liveness Symfony). Ne jamais désactiver la maintenance fonctionnelle lors du succès CD. Respecter ADR 0009, 0011 et 0012. Aucun déploiement Choralys ni promotion stable pendant ce chantier.

### Qualification

Lot 1 : lecture native et contrat HTTP/CORS, sans activer de nouvelle CD. Lots suivants : writer et concurrence/drainage, contrôle santé/reprise, contrat API normal, Settings et ACLs, trois interfaces, suppression du hook obligatoire dans le template, documentation publique bilingue. Tests Linux/macOS/Windows et CT réels Apache/Nginx/IIS avant annoncer ces parcours. Le lot 1 n'est pas le système de déploiement final.

## EN

The framework must serve beginners and experts on macOS, Linux and Windows, with Apache, Nginx or IIS, application hosting (semi-dedicated, VPS, dedicated, cloud or capable shared hosting). Additional decision accepted on 2026-12-02: accessible PHP CLI and Composer are prerequisites; FTP-only hosting is out of scope, and no assisted FTP delivery will be developed. SSH is required only for the supplied CD transport; manual delivery using a suitable terminal or command panel remains possible after qualification. A client CT never dictates framework prerequisites; no mandatory Bash, sudo, Nginx or SSH for the native maintenance gate. Hosting integrations are optional.

Two independent states combined by logical OR: technical maintenance (private workspace/.symsvel/maintenance.json, presence means active, delivery identity for recovery) and functional maintenance (database Settings boolean, default false). No mirroring. Back checks the marker before Composer, Symfony and Setup; malformed/unsafe markers cannot reopen service. Tooling owns technical state, checkpoints, migrations and sync. CD never edits the functional setting; BO cannot clear the technical lock. Auth/ACLs/Settings must preserve authorized BO management access and recovery from functional maintenance without allowing blocked business operations.

JSON responses expose maintenance before data/error, with X-SymSvel-Maintenance for responses without JSON including 204. Maintenance returns HTTP 503 with maintenance=true and machine code maintenance, no native translation dependency. Strict CORS for configured origins only, no wildcard or expanded cookie privileges. BO/App/Front use their shared API clients and layouts, customizable static /maintenance routes, bundled FR/EN with English fallback, startup checks even without business API calls, polling and recovery. Do not interpret every 503 or network error as confirmed maintenance. Test the authorized BO management exception.

Do not mutate code or dependencies before the gate is visible and existing writes/requests are drained. Workers/cron may bypass the HTTP entry point. Qualify PHP concurrency on target SAPIs and filesystems (including IIS/FastCGI and multithreaded SAPIs); do not promise universal flock behavior. Preserve the marker and entry point during transfer, including a compatible bootstrap before the first update. Manual static file transfer may use FTP/FTPS and functional maintenance; Backend functional maintenance does not protect a partially transferred runtime, so technical maintenance or actual service downtime is required. No arbitrary Web command execution. No duplicate migration engine.

Retain exact revision/journal and checkpoint after failure. Clear technical state only after actual delivery verification; native 503 is not a Symfony liveness check. Never clear functional state on CD success. Follow ADR 0009, 0011 and 0012. No Choralys deployment or stable promotion during this work.

Qualification: first lot native read and HTTP/CORS contract only; then writer/concurrency/draining, liveness/recovery, normal API contract, Settings/ACLs, three interfaces, remove mandatory hook, bilingual public docs. Linux/macOS/Windows tests and real Apache/Nginx/IIS CT before claiming support. Lot 1 is not a complete delivery system.

## Lot 2 / Second lot

FR : le verrou partagé est tenu par le front controller après Setup, avant Composer, jusqu'à la fin PHP. Le fichier permanent maintenance-requests.lock est distinct du marqueur et du verrou de transition Tooling. Le test interprocessus couvre le drainage et les handlers de shutdown. Le verrou exclusif côté Tooling et les tests SAPI réels restent nécessaires avant de remplacer le hook CD.

EN: the front controller holds the shared request lock after Setup and before Composer until PHP termination. The persistent maintenance-requests.lock file is separate from the marker and Tooling transition lock. Interprocess tests cover draining and shutdown handlers. Tooling exclusive locking and real SAPI tests are required before replacing the CD hook.

## Lot 8 / Delivery wiring

FR : le transport SSH optionnel invoque le superviseur Tooling installé, sans hook serveur obligatoire. Preuve HTTP 503 technique avant mutation ; la sonde interne Symfony/BDD et le SHA sont vérifiés sous verrou avant libération. Les modifications du bootstrap natif lui-même sont refusées par cette livraison sur place : installer et qualifier une baseline séparément. Préqualifier les workers, permissions, cache opcode, SAPI et interruptions (processus orphelins). Le CT conjoint reste nécessaire.

EN: the optional SSH transport invokes installed Tooling supervision without a mandatory server hook. Confirm technical HTTP 503 before mutation; internal Symfony/DB readiness and SHA are verified under lock before release. In-place delivery refuses changes to the native bootstrap itself: install and qualify a separate baseline. Qualify workers, permissions, opcode cache, SAPI and interruption/orphan handling first. Joint CT remains required.

FR : qualification conjointe des révisions exactes Core/Settings/Tooling avec Back et les modules BO natifs sur SQLite ; HTTP réel et readiness prod. Les CT des SAPI d'hébergement et interfaces déployées restent nécessaires.

EN: joint qualification of exact Core/Settings/Tooling revisions with Back and native BO modules on SQLite; real HTTP and prod readiness. Hosting SAPI and deployed UI CT remain required.

FR : intégration dev coordonnée ; les tests de qualification suivent désormais les sources dev, en conservant la vérification des SHA et des chemins Composer. Les versions stables restent inchangées avant CT.

EN: coordinated dev integration; qualification follows dev sources while retaining SHA and Composer path checks. Stable versions remain unchanged before CT.

## Préservation des racines runtime / Runtime root preservation

FR : `var/cache` et `var/log` sont des points d'ancrage permanents des permissions runtime lorsqu'ils existent. Le précache Composer supprime uniquement les descendants de `var/cache`, y compris les entrées cachées, sans supprimer ni recréer sa racine. Symfony reste responsable des répertoires d'environnement et du warmup ; l'héritage effectif des ACL doit être qualifié sur le système de fichiers réel. Aucun élargissement des droits au reste de `var`, aux secrets ou au stockage documentaire. Cette correction ne provisionne pas les ACL manquantes : la qualification initiale locale et production reste distincte.

EN: existing `var/cache` and `var/log` are permanent runtime permission anchors. Composer precache removes only descendants of `var/cache`, including hidden entries, without deleting or recreating its root. Symfony remains responsible for environment directories and warmup; effective ACL inheritance must be qualified on the actual filesystem. No broader permissions on the rest of `var`, secrets or document storage. This fix does not provision missing ACLs: initial local and production qualification remains separate.
