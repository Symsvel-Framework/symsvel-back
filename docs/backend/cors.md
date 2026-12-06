# CORS et origines du projet

SymSvel utilise NelmioCorsBundle pour les endpoints `/api`, `/apibo` et `/apiopen`.
Le Back est la cible de ces appels, tandis que les interfaces BO, App
et Front sont les origines navigateur à autoriser.

## Mapping des URL au Setup (22/11/2026)

Le premier écran du Setup local et du premier déploiement production associe
quatre **scopes logiques** à leurs URL réelles :

| Scope | Exemple | Rôle |
| --- | --- | --- |
| `back` | `https://api.choralys.com` | API cible, non ajoutée aux CORS |
| `bo` | `https://admin.choralys.com` | Origine BO |
| `app` | `https://manager.choralys.com` | Origine App |
| `front` | `https://www.choralys.com` | Origine Front |

Ces URL sont **des exemples** ; seul `manager.choralys.com` est le cas
Choralys explicitement prévu. Les autres sont à saisir selon l'hébergement
réel. Aucune convention `app.<domaine>` n'est imposée et aucun dossier
physique n'est renommé. App et Front peuvent rester vides s'ils ne sont
pas installés.

Les URL doivent être des origines HTTP(S) sans chemin, query string,
userinfo ou fragment. HTTPS est requis pour les URL renseignées en production.
En local, l'HTTP est autorisé pour les serveurs de développement.

Le Setup publie dans `backend/.env.local` :

- `SYMSVEL_BACK_ORIGIN`, `SYMSVEL_BO_ORIGIN`, `SYMSVEL_APP_ORIGIN` et
  `SYMSVEL_FRONT_ORIGIN` : le mapping explicite des URL ;
- `SYMSVEL_CORS_ALLOW_ORIGIN` : expression régulière générée **uniquement**
  à partir des origines BO, App et Front renseignées ;
- `SYMSVEL_BO_DOMAIN` : domaine historique conservé comme fallback pour
  les anciennes versions d'Auth.

Le filtrage CORS compare exactement schéma, hôte et port. Il ne permet
ni variantes de sous-domaines ni ports non déclarés. Un scope absent
n'autorise aucune origine supplémentaire. Le fichier `.env.local` est
propre à chaque installation et ne doit jamais être versionné avec des secrets.

## Authentification navigateur BO

Le transport navigateur BO utilise
`POST /apibo/auth/browser/{login,refresh,logout}`.
Le module Auth vérifie séparément l'en-tête `Origin` :
`SYMSVEL_BO_ORIGIN` prime sur le domaine historique. Les URL
d'invitation et d'activation App utilisent `SYMSVEL_APP_ORIGIN`
lorsqu'elle est déclarée.

Le cookie de renouvellement de production est
`__Host-symsvel-bo-refresh` (`Secure`, `HttpOnly`, `SameSite=Strict`,
`Path=/`, sans attribut Domain).
Le chemin `^/apibo/auth/browser(?:/|$)` active `allow_credentials: true`,
comme le préfixe App dédié décrit ci-dessous ; les routes métier restent à `false`.
L'access token est conservé en mémoire par le navigateur.

En développement local, Auth peut accepter une origine BO HTTP explicite
seulement pour un hôte de développement réservé (`.localhost`, `.local`,
`.test`) ou un accès réellement loopback, sur une requête non HTTPS.
Le cookie local n'est pas marqué Secure ; il reste host-only et HttpOnly.
Ce traitement n'est jamais autorisé en production.

## Validation

Les CORS ne remplacent ni l'authentification ni le contrôle d'origine propre
au module Auth. Les tests doivent couvrir un préflight autorisé et refusé,
une requête avec credentials BO, le refus d'une origine étrangère, la
connexion/rotation/logout et les liens d'invitation App sur le domaine mappé.

Les CI Back et Auth, puis les crash-tests Choralys en local et sur le VPS,
sont nécessaires avant de déclarer le comportement validé.

## API publiques (27/11/2026)

Le préfixe `/apiopen` utilise les mêmes origines exactes publiées par Setup et les mêmes en-têtes/méthodes que `/api`, sans credentials ni wildcard. Cela permet notamment les appels statiques App/Front aux API publiques des modules. Les modules restent responsables de leurs contrôles d'accès et d'origine ; aucune règle métier GDPR n'est ajoutée au Back. Les seuls chemins avec credentials sont les transports navigateur Auth BO et App. Test de configuration dédié ; CT preflight sur les origines réelles requis.


## Authentification navigateur App (29/11/2026)

Le préfixe exact `^/apiopen/auth/browser(?:/|$)` autorise les credentials uniquement pour POST/OPTIONS et Content-Type. Il précède la règle générale /apiopen ; aucun autre endpoint public ni métier ne reçoit d'autorisation CORS avec credentials. Auth vérifie indépendamment l'origine exacte SYMSVEL_APP_ORIGIN publiée par Setup. Le cookie App host-only est distinct du BO, Secure/HttpOnly/SameSite=Strict en production, HTTP local limité au développement. Le Back et l'App doivent partager le même site pour que le navigateur transmette le cookie. Les installations existantes doivent appliquer `symsvel update back` avant la mise à jour de l'App. Tests de configuration pour les deux préfixes et leur ordre ; validation HTTP réelle au CT.

## Maintenance technique native / Native technical maintenance (en cours / in progress)

FR : le premier lot de l'ADR 0013 lit le marqueur privé workspace/.symsvel/maintenance.json avant Symfony et émet HTTP 503 JSON (maintenance=true, code maintenance), no-store et X-SymSvel-Maintenance. Le préflight des origines exactes BO/App/Front générées par Setup dans .env.local reste possible sans Composer. Pas de wildcard ; credentials limités aux deux transports Auth existants. Une configuration absente, ambiguë ou invalide n'autorise aucune origine. Le marqueur ne constitue pas encore une procédure de livraison : writer, drainage, reprise et cycle CD restent à intégrer.

EN: ADR 0013 first lot reads the private workspace/.symsvel/maintenance.json marker before Symfony and emits HTTP 503 JSON (maintenance=true, code maintenance), no-store and X-SymSvel-Maintenance. Exact Setup-generated BO/App/Front origins in .env.local allow preflight without Composer; no wildcard and credentials restricted to the two existing Auth transports. Missing, ambiguous or invalid configuration authorizes no origin. This marker is not a delivery procedure yet; writer, draining, recovery and CD integration remain pending.

### Drainage des requêtes / Request draining

FR : après Setup, le front controller prend un verrou partagé natif sur workspace/.symsvel/maintenance-requests.lock avant Composer et revérifie le marqueur. Le verrou est conservé jusqu'à la fin du processus de requête (y compris les handlers de shutdown). Un second chargement du front controller par Symfony Runtime conserve l'admission. La livraison devra tenir le verrou exclusif sur le même fichier, jamais supprimé ni tronqué. Échec d'ouverture ou d'acquisition : HTTP 503. Le test à deux processus vérifie la fermeture des nouvelles requêtes, le drainage des requêtes en cours et la fin des handlers de shutdown. Linux, Windows et macOS en CI CLI ; la qualification des SAPI HTTP, permissions de comptes distincts et workers reste nécessaire. La CD n'est pas encore raccordée.

EN: after Setup, the front controller acquires a shared native lock on workspace/.symsvel/maintenance-requests.lock before Composer and rechecks the marker. It retains the lock until request termination including shutdown handlers. Symfony Runtime's repeated inclusion preserves admission. Delivery must hold the exclusive lock on the same inode, never deleted or truncated. Failure to open or acquire fails closed with HTTP 503. Two-process tests cover new admissions, running requests and shutdown handlers. CLI CI on Linux, Windows and macOS; HTTP SAPI, separate-account permissions and workers still require qualification. CD is not yet wired.

### En-têtes de maintenance / Maintenance headers

FR : les deux chemins de réponse (Nelmio CORS après Symfony et bootstrap PHP natif) exposent `X-SymSvel-Maintenance` et `X-SymSvel-Maintenance-Mode` aux origines autorisées. Le bootstrap annonce le mode technical ; Core annonce functional si l’état BDD est actif. Aucun élargissement des origines, méthodes, en-têtes de requête ou transports de cookies. Tests de configuration et du contrat natif ; la qualification HTTP conjointe avec Core/Settings reste nécessaire.

EN: both response paths (Nelmio CORS after Symfony and the native PHP bootstrap) expose `X-SymSvel-Maintenance` and `X-SymSvel-Maintenance-Mode` to allowed origins. The bootstrap reports technical mode; Core reports functional when database state is active. No wider origins, methods, request headers or cookie transports. Configuration and native contract tests included; joint Core/Settings HTTP qualification remains required.
