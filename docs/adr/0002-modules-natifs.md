# ADR 0002 : Modules natifs minimalistes et extensibles

- Statut : acceptée
- Date : 2026-11-03

## Contexte

Les modules natifs doivent être utiles au plus grand nombre sans imposer des données ou fonctionnalités propres à certains métiers.

## Décision

Chaque module natif couvre uniquement son besoin commun et sa responsabilité. Il propose des points d'extension ciblés permettant de l'enrichir sans modifier son code source.

Exemple de périmètre minimal envisagé pour Users : nom, prénom, email, mot de passe et rôle. Les adresses, informations familiales et autres données métier n'appartiennent pas par défaut à ce socle.

Les extensions doivent privilégier les mécanismes existants de Symfony et Svelte lorsque cela répond au besoin. Aucun catalogue massif de hooks préventifs : un hook répond à un cas d'extension identifié.

Auth rejoint les modules natifs obligatoires avec Admins, Roles, ACLs et Settings : le BO étant systématiquement présent, son authentification doit être disponible dès l'installation. Le module Auth est partagé par les contextes BO et App, sans rendre App obligatoire. La 2FA reste une fonctionnalité distincte et optionnelle. Settings rejoint les modules natifs obligatoires (Admins, Roles et ACLs). Il fournit le stockage de paramètres applicatifs déclarés par les modules, sans transporter de logique métier ou de configuration d'infrastructure dans Back/Core. Users reste requis uniquement lorsque App est activée. La déclaration d'un module obligatoire ne valide pas à elle seule son installation, sa migration ni son fonctionnement multi-SGBD.

## Conséquences

- Les fonctionnalités supplémentaires sont développées dans des modules ou extensions distincts.
- Les modules natifs restent légers et faciles à adopter.
- On évite à la fois le module monolithique et la multiplication artificielle de micro-modules.
- On ne crée pas des dizaines de hooks pour personnaliser un détail d'interface.


## Languages : module natif obligatoire (16/11/2026)

Languages rejoint la liste des modules obligatoires de chaque
distribution, BO seul compris. Le référentiel des langues, ses
statuts, les traductions de noms et sa sélection lors du Setup
appartiennent à ce module, pas à Back ni Core. Le Setup appelle
un point d'entrée CLI spécifique du module pour initialiser la
langue principale sans importer sa logique métier. Le statut
de migration et les essais multibase doivent être validés avant
publication stable.

## Traductions natives et modulaires (18/11/2026)

Les traductions restent une responsabilité du **module natif Languages**, même
dans les projets monolingues : la langue principale est configurable lors du
Setup, et ses textes demeurent éditables depuis le BO sans activer le
multilinguisme. Aucun module « Translations » supplémentaire n'est introduit.

**Identité publique d'une clé :** `<scope>.<module|system>.<key>`, avec les
scopes BO, App et Front. Le stockage Languages conserve `scope` distinct de
`translation_key` (`module.key`), sans dupliquer le scope dans la BDD ni
introduire de colonne propriétaire dérivable. Le préfixe `system` est réservé
aux seuls composants natifs des hôtes Svelte sans propriétaire modulaire.
Même lorsqu'une route Auth est physiquement dans BO/App, ses libellés
fonctionnels appartiennent au module Auth. `generated` est un répertoire
réservé aux personnalisations publiées, jamais un nom de module propriétaire.

Chaque module ayant des textes par scope fournit des fichiers
`<scope>/src/lib/translations/<lang>.ts`. Le Module Maker crée le dossier
vide, sans clés fictives. Les dictionnaires TypeScript sont des exports d'objets
JSON stricts (`export default {"key":"Texte"} as const;`), lus comme données
sans exécution TypeScript. Ils sont exclus du formatage automatique pour
garantir ce contrat. Tooling déploie les sources dans l'hôte à
`<scope>/src/lib/translations/<module>/<lang>.ts`, et les textes
strictement natifs demeurent dans `.../translations/system/<lang>.ts`.

**Cycle de vie :** Tooling découvre les modules Composer installés et leurs
fichiers, prépare un inventaire validé, puis invoque Languages **après les
migrations** pour persister les clés et traductions initiales. Les valeurs
historiques ou modifiées dans le BO/CSV sont protégées ; seules les valeurs
livrées par défaut et non personnalisées peuvent être mises à jour. Le cycle
s'applique à l'installation de modules et à la mise à jour native des hôtes,
à l'intérieur des transactions et checkpoints existants. La lecture du runtime
reste statique dans SvelteKit : les surcharges sont publiées par Tooling en
`lib/translations/generated/<lang>.ts`, puis intégrées au build, sans
requêtes de dictionnaire runtime, Redis obligatoire ou serveur Node de prod.

**Parcours BO :** sélectionner la langue, afficher les modules réellement
installés et `system` avec pourcentages et compteurs, puis ouvrir le module,
filtrer et éditer. Les statistiques comptent les textes explicitement stockés
et non vides, **jamais les fallbacks**, et la progression globale est pondérée
par le nombre de clés. Une catégorie sans clé n'est pas affichée à 100 %.
Les scopes BO/App/Front sont proposés dans un module uniquement lorsqu'ils
disposent de clés.

Ce contrat n'est considéré terminé qu'après CI verte, tests automatisés,
essais de migrations multibase, crash-tests locaux validés par l'utilisateur
et documentation synchronisée.

## Countries : module natif obligatoire, menu conditionnel (19/11/2026)

Countries rejoint Languages parmi les **modules natifs installés sur tous les
projets**, BO seul compris. Le catalogue des pays et territoires et ses
migrations appartiennent au module Countries, jamais à Back ni Core. Le module
est initialisé lors du cycle normal d'installation/migrations, sans
consultation réseau ni migration conditionnelle au mode multilingue.

**Visibilité administrative :** Countries n'apparaît dans la navigation BO
que si le paramètre existant `languages.multilingual` vaut `1` et si
l'administrateur est autorisé à consulter les pays. L'API du module masque
son endpoint-sonde lorsque la fonction est désactivée. L'App et le Front
continuent à consulter les pays actifs, y compris en projet monolingue.
Le changement de paramètre peut déclencher une nouvelle vérification de
navigation sans rechargement ; le BO ne possède pas la règle Countries.

**État d'intégration :** portage en PR draft Countries ; le manifeste natif
`config/symsvel-native-modules.json` inclut maintenant Countries après
Languages, sans rendre son administration visible en monolingue. La
distribution distante de la recette et le CT XT restent à réaliser.
Ne pas annoncer un projet installé avec Countries tant que ces opérations,
les tests de migrations multibase et la CI distribuée ne sont pas validés.

## Cadrage avant le prochain CT (19/11/2026)

**Countries** est natif obligatoire dans la distribution cible :
l'installation et la migration ont lieu même si le site reste monolingue.
Le BO n'affiche sa navigation que si `languages.multilingual` est activé
et si les ACL l'autorisent. Les données de pays restent disponibles pour
l'App/Front en mode monolingue. L'intégration dans le manifeste de Back
reste conditionnée aux preuves de distribution de la recette, tests de
migrations multibases et crash-tests ; la PR du module est encore draft.

**Storage**, contrairement à une décision historique de novembre, est
désormais un **module facultatif et différé**. Même si son contrat
local-first/fallback reste utile, il n'appartient pas à Core et ne doit
pas faire partie des dépendances natives du prochain Setup.

**Mails personnalisables** était différé dans ce cadrage du 19/11 ; voir la décision intégrée du 03/12 ci-dessous.

Les **profils BO/App** sont à implémenter via les modules d'identité
respectifs et Auth, sans remplacer les permissions administratives par
une autorisation de libre modification d'autres comptes.

Les **alertes de configuration** appartiennent déjà au shell BO et à
Settings. Elles suivent les déclarations `required` et `configured`
des propriétaires, sans inventer un autre moteur d'onboarding.

## GDPR natif et Tracking facultatif (28/11/2026)

GDPR rejoint le manifeste natif obligatoire, BO seul compris, après Settings et Mails. Le mécanisme existant de Tooling protège les modules du manifeste contre la désinstallation. Users reste conditionné à App ; Tracking n'est déclaré dans aucune liste native et dépend de GDPR. Back et Core n'intègrent aucun code métier. La commande de traitement est dry-run par défaut, sans cron créé. Le catalogue Flex et le graphe Composer du canal dev doivent être validés avant CT. Aucune promotion stable avant les CT quatre SGBD et variantes, consentement réel et conservation.

## Personnalisation native Mails / Native mail customization (03/12/2026)

FR : Mails reste obligatoire, BO seul compris. La personnalisation appartient à ce module natif, sans module supplémentaire ni logique métier dans Back/Core. Le BO autorisé personnalise l'apparence globale et les modèles explicitement ouverts par leurs propriétaires. Les six modèles Auth conservent leurs liens d'action obligatoires ; le contenu d'inactivité GDPR reste natif. Le rendu restreint n'exécute pas de Twig utilisateur ; les surcharges globales incompatibles sont conservées et journalisées, avec repli natif. Les incompatibilités statiquement détectables des surcharges globales des modèles et langues enregistrés alimentent les alertes BO natives, via une lecture protégée par mails.list. Les alertes ne contiennent ni contenu ni donnée App ; les logs de rendu restent nécessaires pour les erreurs liées aux seules valeurs réelles.

La personnalisation App et le SMTP individuel restent facultatifs, désactivés par défaut. Les modules métier autorisent explicitement les modèles et les comptes ; les extensions du profil passent par Users. Les préférences sont isolées par compte et effacées via GDPR. Les envois système restent séparés du circuit métier contextuel. Les secrets SMTP sont chiffrés ; destination exacte autorisée au déploiement, DNS public vérifié, TLS et authentification obligatoires, test et activation explicites, sans repli silencieux d'un SMTP sélectionné devenu inadmissible. Le filtrage réseau sortant et les limites globales d'exécution relèvent de l'hébergement. Le timeout SMTP de 8 secondes est par opération socket, non un délai global. En l'absence de qualification de l'hébergement (filtrage IPv4/IPv6, durée totale, capacité, confidentialité et réception réelle), conserver le SMTP individuel désactivé et sa liste de destinations vide. La CI dev conjointe Back/Mails/Auth/Users/Settings est verte (Back #625) ; Mails #141 valide les alertes, la matrice SQL, les interfaces, le Back assemblé et le scénario TLS silencieux en boucle locale. Ces preuves ne remplacent ni les CT sur le projet installé ni la qualification réelle du fournisseur et de l'hébergement.

EN: Mails remains mandatory, including BO-only projects. Customization belongs to this native module, without an additional module or business logic in Back/Core. Authorized BO users edit global appearance and explicitly opted-in templates. All six Auth templates retain mandatory action links; GDPR inactivity content stays native. Restricted rendering never executes user Twig; incompatible global overrides are retained and logged, with native fallback. Statically detectable incompatible global overrides for registered templates/locales feed native BO alerts through a mails.list-protected read. Alerts expose neither content nor App data; rendering logs remain necessary for failures dependent solely on real runtime values.

App customization and individual SMTP are optional and disabled by default. Business modules explicitly authorize templates and accounts; profile extensions use Users. Preferences are account-isolated and erased through GDPR. System sends remain separate from contextual business delivery. SMTP secrets are encrypted; exact deployment-approved destinations, validated public DNS, TLS and authentication, explicit testing and activation are mandatory, with no silent fallback for a selected SMTP configuration that becomes inadmissible. Outbound network filtering and overall execution limits belong to hosting. The 8-second SMTP timeout is per socket operation, not an overall deadline. Without hosting qualification (IPv4/IPv6 filtering, overall duration, capacity, confidentiality and actual receipt), keep individual SMTP disabled and its allowlist empty. Joint Back/Mails/Auth/Users/Settings dev CI is green (Back #625); Mails #141 qualifies alerts, the SQL matrix, interfaces, assembled Back and the silent TLS loopback scenario. These results do not replace crash tests in an installed project or actual provider and hosting qualification.

## Documents natif obligatoire / Mandatory native Documents (03/12/2026)

FR : conformément à l'ADR 0001 du module Documents, le stockage documentaire commun est un module natif obligatoire de chaque installation, BO seul compris. Il remplace pour ce besoin la proposition historique Storage facultatif et différé ; S3, fallback distant et GED restent hors V1. Le module possède ses métadonnées et ses services, sans route, menu ni logique métier dans Back/Core. Le Setup et Tooling possèdent le provisionnement et la récupération ; les modules métier possèdent les liens, l'autorisation et la conservation. Une seule identité d'écriture documentaire. Les composants Svelte ne sont synchronisés que dans les scopes installés. La CLI utilise le manifeste existant, sans liste parallèle. La recette Flex active seulement le bundle. La promotion du manifeste vers dev exige la résolution Composer et les CI d'assemblage ; la release reste conditionnée aux CT réels, à la distribution de la recette et aux validations existantes.

EN: under Documents module ADR 0001, shared document storage is a mandatory native module of every installation, including BO-only. It replaces the historical optional/deferred Storage proposal for this need; S3, remote fallback and document management remain out of V1. The module owns metadata and services, with no route, menu or business logic in Back/Core. Setup and Tooling own provisioning and recovery; business modules own relations, authorization and retention. One document writing identity. Svelte components are synchronized only into installed scopes. CLI uses the existing manifest, no parallel list. The Flex recipe activates only the bundle. Dev manifest promotion requires Composer resolution and assembled CI; releases remain conditional on real CT, recipe distribution and existing validations.

## Contents et Menus natifs / Native Contents and Menus (07/12/2026)

FR : décision mainteneur : deux modules natifs indépendants, BO seul compris. Contents possède la rédaction, les révisions, leur exposition et les liens vers Documents ; Menus possède l'organisation des liens et emplacements. Auth conserve l'identité, ACLs les autorisations, GDPR les consentements, Documents les fichiers. Le manifeste distribué n'est pas encore modifié : la qualification `Native editorial assembly` ajoute les deux candidats uniquement dans un Back exporté et jetable, avec les commits Auth/GDPR/Contents/Menus validés, le résolveur Composer dev natif et la vraie compilation des migrations et du conteneur. Les variantes BO seul et complète contrôlent la déclaration GDPR, l'absence de publication implicite, le transfert documentaire privé, la révocation d'un lien, la projection Contents/Menus et l'identité/ACL runtime. Les emplacements de qualification sont synthétiques, non livrés aux projets. Les recettes restent dans leur PR dédiée. Promotion du manifeste réel seulement après qualification du graphe, mise à disposition des modules dev et vérification du cycle de mise à jour ; montage des shells, CT et stable restent requis. Aucun code métier ajouté à Back.

EN: maintainer decision: two independent mandatory native modules, including BO-only. Contents owns authoring, revisions, exposure and Documents relations; Menus owns link organization and placements. Auth retains identity, ACLs authorization, GDPR consent and Documents files. Distributed manifest is not changed yet: the `Native editorial assembly` qualification adds both candidates only to an exported disposable Back, with qualified Auth/GDPR/Contents/Menus commits, native dev Composer resolution and actual migration/container compilation. BO-only and full variants check GDPR declaration, no implicit publication, private document delivery, link revocation, Contents/Menus projection and runtime identity/ACL. Fixture placements are synthetic, never shipped. Recipes remain in their dedicated PR. Promote the actual manifest only after graph qualification, available dev modules and update-cycle verification; host mounting, CT and stable remain required. No business code added to Back.

FR : la qualification conserve le garde-fou du préparateur Composer commun (source et cible distinctes). Une définition temporaire contient une copie du manifeste candidat, du composer.json initial et du préparateur inchangé ; les étapes prepare et verify utilisent cette même définition, séparée du Back d'installation. Ceci corrige le refus initial des deux variantes, sans désactiver la protection du dépôt source.

EN: qualification retains the shared Composer preparer's separate-source/target guard. A temporary definition contains a copy of the candidate manifest, original composer.json and unchanged preparer; both prepare and verify use that same definition, separate from the installed Back. This fixes the initial rejection of both variants without disabling source repository protection.

FR : seconde qualification sur les commits Contents 5fc214d, Menus 8e590b5 et Tooling d1521a7. Le fournisseur synthétique initial est retiré ; les tests HTTP exploitent les huit emplacements réellement déclarés par Menus, les routes native.contents et native.dashboard, et vérifient la présence conditionnelle de native.users. Les titres BO et la dépublication/republication localisée sont testés, ainsi que l'absence de lien public après dépublication. Le manifeste distribué reste inchangé à cette étape.

EN: second qualification on Contents 5fc214d, Menus 8e590b5 and Tooling d1521a7. Initial synthetic provider removed; HTTP tests use the eight actual Menus shell placements, native.contents and native.dashboard routes, and verify conditional native.users presence. BO titles and localized withdrawal/republication are tested, including absence of public links after withdrawal. The distributed manifest remains unchanged at this stage.

## Activation du manifeste natif / Native manifest activation (08/12/2026)

FR : Contents et Menus sont ajoutés au manifeste natif distribué, dans le socle obligatoire de toutes les variantes, y compris BO seul. Le résolveur CLI existant le consomme à la création ; Tooling intégré sur dev (a0933a6) adopte les nouvelles exigences dans la transaction de mise à jour Back. Les versions existantes des dépendances stables du squelette et son composer.lock ne sont pas modifiées. La qualification éditoriale utilise désormais le manifeste réel, sans ajout synthétique de packages ; les sources Auth, GDPR, Contents, Menus et Tooling sont épinglées à leurs commits de merge dev qualifiés. Le job de résolution natif standard contrôle également le graphe VCS officiel sur BO seul, All et Tracking. La qualification éditoriale est aussi exécutée après merge sur dev. La publication des recettes Flex, les CI et les CT locaux de création et de mise à jour restent des prérequis à la promotion stable. Aucune logique métier nouvelle dans Back/Core.

EN: Contents and Menus are added to the distributed native manifest as mandatory base modules for all variants, including BO-only. The existing CLI resolver consumes it at creation; Tooling merged into dev (a0933a6) adopts new requirements inside the Back update transaction. Existing stable skeleton dependency versions and composer.lock remain unchanged. Editorial qualification now uses the real manifest without synthetic package additions; Auth, GDPR, Contents, Menus and Tooling sources are pinned to their qualified dev merge commits. Standard native resolution also checks the official VCS graph for BO-only, All and Tracking. Editorial qualification also runs after merges into dev. Flex recipe publication, CI and local creation/update CT remain prerequisites for stable promotion. No new business logic in Back/Core.
