# Intégration continue

Depuis le 22/11/2026, la CI des dépôts publics SymSvel s'exécute sur **GitHub-hosted Ubuntu 24.04 et Windows Server 2025**, sans runner local. `.github/workflows/ci.yml` utilise PHP 8.4, Composer et PHPUnit ; déclencheurs : push sur `dev` et `main`, PR vers `dev` et `main`. `ci.yml.stub` est une archive inactive.

Les runners auto-hébergés du mainteneur restent réservés aux dépôts privés `symsvel-packages` et `symsvel-recipes`. Les validations CI ne remplacent pas les crash-tests locaux.

## Releases sur GitHub-hosted (22/11/2026)

La publication de tags `vX.Y.Z` par `.github/workflows/release.yml` s'exécute sur GitHub-hosted Ubuntu 24.04. Elle conserve PHP 8.4 et Composer, la vérification du tag, les contrôles existants et la création de GitHub Release via `actions/github-script@v7`. Aucun tag n'a été créé durant cette migration ; la validation d'une release réelle reste nécessaire.


## Audit des dépendances PHP

`composer audit --locked` est bloquant dans la CI et dans `composer qa`. Aucun avis n'est ignoré. Le lock du squelette Back doit être résolu par Composer, puis validé par `composer validate --strict --no-check-publish` et les audits complet et production (`composer audit --locked --no-dev`). En novembre 2026, les planchers de sécurité de Symfony 8.1 sont relevés pour HttpClient, Mime, Security HTTP, Serializer, Validator et YAML ; PHPUnit est relevé à 13.4.4. Les CT restent obligatoires après mise à jour et avant release.

### Correctif Twig (24/11/2026)

L'audit du lock a détecté neuf avis concernant `twig/twig` (CVE-2026-133763 à 133768, 133770 à 133772). Le plancher de Twig est relevé à `^3.31.1` et le lock doit être résolu par une mise à jour ciblée Composer (`--with-dependencies --minimal-changes`), avec les audits complet et production. Aucun avis ignoré, aucune modification des contrôles CI. Le CT reste nécessaire.

### Correctif EmailValidator (29/12/2026) / EmailValidator security fix (2026-12-29)

FR : les avis PKSA-q5t3-8g8c-p7t9 et PKSA-vkg8-98zx-4wms affectent la version 4.0.5 du package transitif `egulias/email-validator` requis par Symfony Mailer. Mettre à jour uniquement ce package vers 4.0.7 avec Composer (`composer update egulias/email-validator:4.0.7 --minimal-changes --no-scripts`), sans modifier les contraintes du squelette ni ignorer d'avis. Valider le manifeste et les audits du lock complet et production ; CI et CT restent obligatoires avant publication stable.

EN: advisories PKSA-q5t3-8g8c-p7t9 and PKSA-vkg8-98zx-4wms affect version 4.0.5 of the transitive `egulias/email-validator` package required by Symfony Mailer. Update only this package to 4.0.7 with Composer (`composer update egulias/email-validator:4.0.7 --minimal-changes --no-scripts`), without changing skeleton constraints or ignoring advisories. Validate the manifest and full and production lock audits; CI and crash tests remain mandatory before stable publication.

## Promotion stable du 24/11/2026

Le Back requiert Core `^1.3` et Tooling `^1.5`. Régénérer le lock par `composer update symsvel-framework/core symsvel-framework/tooling --with-dependencies --minimal-changes --no-scripts`, puis valider le manifeste et les audits complet et production. Le test `StandaloneSetupPhpCliTest` exige désormais le résolveur PHP CLI dans Tooling stable : une absence est un échec, pas un test ignoré. Le parcours de premier déploiement utilise encore `composer install` avec les dépendances de développement ; `--no-dev` n'est pas validé pour le Setup initial.

`ComposerStableLockTest` vérifie explicitement les contraintes du manifeste (`^1.3`, `^1.5`), les versions stables minimales (Core 1.3.0, Tooling 1.5.0), le content-hash du lock et la cohérence des références source/dist. Lors d'une promotion, ces assertions doivent être actualisées avec le manifeste et le lock généré par Composer.

Sur dev, le job `windows-installation` exécute la vraie création de projet avec la CLI dev, les deux phases du Setup HTTP en SQLite, les builds BO/App/Front, la documentation et le healthcheck. Le premier succès complet est le [run 45876116082](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/45876116082). La CI ne remplace pas le CT indépendant sur Windows 11 ni la qualification des serveurs HTTP permanents et des autres moteurs SQL.

## CI and dependency maintenance (2026-11-29)

Pushes to `dev` and `main`, pull requests targeting either branch (opened, synchronize, reopened), and manual dispatch run the existing QA. Feature-branch pushes no longer duplicate PR checks; superseded executions of the same ref are cancelled. A dev-to-main promotion may intentionally validate both the dev commit and the PR merge ref. Release, deployment and runner responsibilities are unchanged.

Dependabot configuration targets `dev` for weekly grouped version updates. Major upgrades require an explicit compatibility review; SymSvel's own package versions are maintained by the coordinated release process, not Dependabot. No automatic merge. The config becomes active on the default branch; confirm group acceptance and first run after promotion. Security updates use the default branch and are not constrained by the version-update PR limit. Coordinate bot PRs with the one-open-PR-per-repository rule; never close a security update merely to satisfy that rule. CI and local CT remain distinct gates.

### Dependency baseline and scheduled qualification

The dev skeleton locks Symfony 8.1.12, Doctrine ORM 3.7.5, DBAL 4.6.0, Migrations 3.9.8, DoctrineBundle 3.3.3, MigrationsBundle 4.0.1 and PHPUnit 13.4.8. These are the lockfile's versions, not a claim about the latest upstream versions. The public `symsvel update [PACKAGE]` still delegates to Composer; without a package list Composer can resolve the entire compatible graph and `bump-after-update: true` may raise manifest constraints. Do not change that documented contract silently or pin application dependencies merely to match the skeleton. ADR 0007 requires testing changes before adoption.

Weekly scheduled QA checks out dev for the existing native resolver (BO-only, all, optional Tracking), audits its resolved lock, and runs the real Windows SQLite installation with the existing fixture. The resolver alone is not an installation or a four-engine CT. Tooling separately exercises its database matrix. No production or deployment credentials are used.

### Routage Documents dans le CT Windows / Documents routing in the Windows CT (2026-12-29)

FR : depuis Documents v1.1.0, la recette Flex 1.0 installe `config/routes/documents.yaml` conformément à l'ADR 0003. Le CT Windows exige désormais ce fichier et vérifie avec le routeur Symfony réel que les méthodes GET et PUT de `/apibo/documents/image-policy` correspondent aux routes nommées du module. Les contrôles existants (bundle, migrations, stockage, Setup, canal et healthcheck) restent obligatoires. La qualification des droits métier et des CT indépendants n'est pas remplacée par ce contrôle de routage.

EN: since Documents v1.1.0, Flex recipe 1.0 installs `config/routes/documents.yaml` under ADR 0003. The Windows CT now requires this file and uses the actual Symfony router to verify that GET and PUT on `/apibo/documents/image-policy` match the named module routes. Existing bundle, migration, storage, Setup, channel and healthcheck checks remain mandatory. This routing check does not replace business permissions qualification or independent crash tests.

## Modèle de CD initiale du Back / Initial backend CD (2026-12-01)

FR : le squelette fournit `.github/workflows/deploy.yml.stub` et le script SSH `.github/scripts/deploy-backend.sh`. Le modèle est inactif dans le framework, à activer uniquement dans le projet consommateur. La CI Linux vérifie la syntaxe Bash et les refus sur un dépôt Git local réel avec Composer simulé : répertoire non vide, état Setup, lien symbolique et commit obsolète ; le clone neuf doit utiliser le lock avec les dépendances dev. Aucun accès SSH réel ni secret dans ce test. Aucun changement dans le Setup. La fixture de livraison incrémentale vérifie aussi le fast-forward Git, les fichiers privés préservés, les refus et l'ordre des commandes. Le CT réel reste obligatoire.

EN: the initial backend CD stub is inactive in the framework and activated in consumer projects only. Linux CI tests Bash syntax, real local Git cloning, refusal of occupied/initialized/symlinked targets and stale commits, and the locked install command including development dependencies, using a Composer fixture. No real SSH connection or secrets are used. Production Setup remains unchanged; the incremental fixture also checks the Git fast-forward, private file preservation, refusal cases and command order. Real deployment CT is required.

## Livraison incrémentale / Incremental delivery

FR : le stub CD prend aussi en charge la livraison d'un backend déjà initialisé, sans réinstaller les modules ni relancer le Setup. Voir [le contrat de livraison et de reprise](guides/05-deployment/03-livraison.md).

EN: the stub also supports incremental delivery of an initialized backend, without module installation or Setup replay. See the [deployment and recovery contract](guides/05-deployment/03-livraison.md).

FR : la qualification réelle du nouveau contrat Tooling en `dev` utilise Symfony/Doctrine sur un backend isolé SQLite et un module de fixture déclaré dans les métadonnées Composer. Elle vérifie une migration de version antérieure à la dernière version déjà exécutée, le refus sans confirmation de maintenance, les données existantes, le checkpoint privé, le reçu et la seconde livraison sans rejeu SQL. Le déploiement SSH reste couvert séparément par la fixture Git ; le CT réel reste obligatoire.

EN: the dev Tooling integration qualifies actual Symfony/Doctrine production CLI delivery with an isolated SQLite backend and a fixture module in Composer metadata. It tests a pending version older than the last executed version, maintenance refusal, retained data, private backup, receipt and idempotent retry. SSH delivery has a separate local Git fixture; actual hosting CT is still mandatory.

FR : la fixture Git exerce aussi le refus du push sans Setup/hook, l'ordre enter/health/leave, la conservation de la maintenance et du SHA après échec HTTP, le blocage d'une révision ultérieure et la reprise exacte après avancement de main. Le hook de test est simulé ; le drainage réel et les identités Unix distinctes doivent être vérifiés au CT.

EN: the Git fixture also tests automatic delivery refusal without Setup/hook, enter/health/leave ordering, retained maintenance and SHA after HTTP failure, refusal of a newer release and exact retry after main advances. The hook is simulated; real draining and distinct Unix accounts remain hosting CT requirements.

### Vérification du déploiement dans un projet installé / Deployment verification in an installed project

Le test de déploiement conserve l'obligation d'un workflow inactif dans le dépôt du framework. Dans un projet installé (marqueur `.symsvel/project.json`), le template `.stub` ou le workflow activé `deploy.yml` est accepté ; les tests du script de livraison restent exécutés dans les deux cas. Cette vérification ne configure pas les secrets ni la maintenance de production.

The deployment test still requires an inactive workflow in the framework repository. In an installed project (`.symsvel/project.json` marker), either the `.stub` template or the activated `deploy.yml` workflow is accepted; deployment-script tests still run in both cases. This check does not configure production secrets or maintenance.

FR : le hook automatique doit bloquer aussi la sonde HTTP pendant la mutation ; la fixture vérifie le passage `enter`, `probe`, contrôle HTTP, puis `leave` et le maintien de la fermeture des routes applicatives après échec.

EN: the automatic maintenance hook must block the HTTP probe during mutation; the fixture checks `enter`, `probe`, HTTP verification, then `leave`, and retention of the application gate after failure.

## Livraison native (02/12/2026) / Native delivery (2026-12-02)

FR : ce lot remplace la fixture historique de hook (enter/probe/leave) par un dépôt Git local réel et le superviseur Tooling réel, issu de dev (révision exacte journalisée par le checkout). PHP applicatif et HTTP restent simulés ; la fixture teste le marqueur, le refus avant mutation sans 503 technique, la vérification sous verrou, l'échec de readiness, la reprise exacte, le refus de modifier le bootstrap et les migrations immuables. La qualification réelle du kernel assemblé, des SAPI, des comptes distincts, des processus orphelins et des workers demeure nécessaire. Aucun hook obligatoire ni parcours FTP assisté. Les sections historiques relatives au hook décrivent le contrat remplacé.

EN: this lot replaces the historical hook fixture (enter/probe/leave) with a real local Git repository and actual Tooling supervisor from dev (exact checkout revision logged). Application PHP and HTTP remain simulated; the fixture covers the marker, refusal before mutation without technical 503, verification under lock, failed readiness, exact retry, protected bootstrap and immutable migrations. Real assembled kernel, SAPIs, separate accounts, orphan processes and workers still require qualification. No mandatory hook or assisted FTP delivery. Historical hook sections describe the superseded contract.

## Qualification conjointe / Joint maintenance qualification

FR : `assembled-maintenance` assemble Back avec Core, Tooling et Settings de dev via Composer path vérifiés et les autres modules BO natifs dev. Flex désactivé dans la fixture, Runtime autorisé, bundle map réel et imports déclarés. Migrations initiales SQLite, Settings sync, admin initial et jeton émis par le vrai store Auth (pas de test interactif 2FA). Serveur PHP HTTP réel et readiness prod : défaut false, refus anonyme, bascule autorisée, santé, CORS, blocage métier, priorité technique, sortie technique sans modifier le booléen, reprise fonctionnelle. CT SAPI et navigateur réels encore nécessaires. Aucun pin dans le Composer projet.

EN: `assembled-maintenance` assembles Back with verified Composer path sources Core, Tooling and Settings from dev and the remaining native BO dev modules. Isolated fixture disables Flex, enables Runtime, uses real bundle map and declared imports. SQLite initial migrations, Settings sync, initial admin, real Auth store fixture token (not interactive 2FA). Real PHP HTTP server and prod readiness: default false, anonymous refusal, authorized toggle, health, CORS, business blocking, technical precedence, release retaining functional state, recovery. Target SAPI and browser CT remain required. No pins in project Composer requirements.

FR : suite au défaut d'enregistrement du fournisseur natif détecté par le premier assemblage, la fixture vérifie immédiatement la ligne `settings.maintenance` et sa valeur par défaut après `settings:sync`. Le correctif explicite est intégré à dev ; aucun affaiblissement du contrôle HTTP.

EN: following the missing native provider detected by the first assembly, the fixture checks the `settings.maintenance` row and its default immediately after `settings:sync`. The explicit Settings fix is integrated into dev; HTTP checks remain strict.

FR : après intégration coordonnée sur dev, les pins temporaires des branches du chantier sont retirés. Les sources dev sont contrôlées par leur SHA Git, le lock Composer (référence path) et les liens installés. Les tests de livraison et d'assemblage suivent ainsi les changements intégrés, sans toucher aux contraintes Composer des projets. Le CT reste obligatoire.

EN: after coordinated dev integration, temporary feature-branch pins are removed. Dev sources are verified by Git SHA, Composer path lock reference and installed symlinks. Delivery and assembly tests now follow integrated changes without altering project Composer constraints. CT remains mandatory.

## Qualification conjointe Mails / Joint Mails qualification (2026-12-03)

FR : sur dev, le job `assembled-mails` réutilise la fixture HTTP appartenant à Mails (`back/tests/Fixtures/Assembly/qualify.sh`) avec Back courant et les sources dev de Mails, Auth, Users et Settings. La fixture exporte les révisions Git dans un espace temporaire, vérifie les liens Composer, compile le conteneur prod, exécute les migrations SQLite et synchronise Settings. Elle vérifie les ACL BO/App, les six modèles Auth en FR/EN, le rejet des liens obligatoires manquants, la persistance et la réinitialisation des surcharges, les conflits de révision, l'isolation des comptes App et les autorisations de configuration SMTP. Le solveur indépendant `native-dev-resolution` vérifie le graphe réel sans adaptations path de la fixture. Aucun changement de Composer, du manifeste natif ou du runtime Back. Les essais SMTP réels, la matrice SQL du module et les CT locaux restent des qualifications distinctes.

EN: on dev, `assembled-mails` reuses the Mails-owned HTTP fixture (`back/tests/Fixtures/Assembly/qualify.sh`) with the current Back and dev sources of Mails, Auth, Users and Settings. The fixture exports Git revisions to a disposable workspace, verifies Composer symlinks, compiles the prod container, executes SQLite migrations and synchronizes Settings. It tests BO/App ACLs, six Auth templates in FR/EN, required action link rejection, override persistence/reset, revision conflicts, App account isolation and SMTP configuration permissions. The independent `native-dev-resolution` solver verifies the actual dependency graph without fixture path adaptations. No Back runtime, Composer or native manifest changes. Real SMTP tests, the module SQL matrix and local crash tests remain separate qualification gates.


## Promotion stable du socle / Stable foundation promotion (2026-12-06)

FR : le squelette Back requiert Core `^1.3` et Tooling `^1.5`. Pour cette promotion, le verrou doit être résolu par Composer avec Core v1.3.0 et Tooling v1.5.0. Le canal projet `--dev` conserve `dev-dev`. La validation du manifeste, les audits complet et production ainsi que la CI et les CT stables restent obligatoires.

EN: the Back skeleton requires Core `^1.3` and Tooling `^1.5`. For this promotion, Composer must resolve the lockfile with Core v1.3.0 and Tooling v1.5.0. The project `--dev` channel continues to use `dev-dev`. Manifest validation, full and production audits, CI and stable crash tests remain mandatory.

## Validation du formulaire et permissions runtime / Form validation and runtime permissions (06/12/2026)

FR : avec Tooling stable 1.5, le Setup production contrôle réellement les répertoires `var/cache` et `var/log` avant de valider un POST. La fixture `SetupFormValidationTest` reproduit les répertoires préparés par le hook Composer natif ; elle vérifie toujours le HTTP 422, les champs en erreur et l'absence de mutation de configuration, ainsi que l'absence de résidus de la sonde. `ProductionRuntimeSetupTest` conserve le contrôle indépendant du HTTP 503 si les répertoires sont absents. Aucune modification du contrôle de permissions en production.

EN: with stable Tooling 1.5, production Setup probes `var/cache` and `var/log` before validating POST requests. The form validation fixture models the directories prepared by the native Composer hook and continues to assert HTTP 422, invalid fields, unchanged configuration and no probe residue. The dedicated runtime test still asserts HTTP 503 when directories are absent. Production permission checks are unchanged.


### Editorial hierarchy qualification / Qualification de la hiérarchie éditoriale

FR : Native editorial assembly épingle les candidats Contents et Menus. Les variantes BO seul et tous composants vérifient la langue principale et les capacités, les créations et déplacements, la navigation publique exacte. La variante complète qualifie aussi la conservation des liens et générations Menus lors du rattachement d'un article solo, le refus atomique d'une nouvelle association, le retrait explicite et la rééligibilité après retour à la racine. Aucune modification du Back métier. EN: Native editorial assembly pins Contents and Menus candidates. BO-only and all-component variants verify primary language/capabilities, creation/moves and exact public navigation. The full variant also qualifies preservation of Menus links and generations when attaching a standalone article, atomic rejection of new membership, explicit removal and eligibility after returning to root. No Back business logic changes.


### Editorial deletion qualification / Qualification de la suppression éditoriale

FR : les assemblages HTTP BO seul et complet épinglent la version candidate Contents et Menus dev qualifié. Ils vérifient les compteurs, le déplacement à la racine sans perte de publication, la suppression récursive et la restauration sans republication. L'assemblage complet vérifie aussi la disparition publique des liens de la rubrique supprimée, la conservation de la configuration, le refus des nouvelles associations et leur retrait explicite. Aucun code métier ajouté au Back. EN: BO-only and full HTTP assemblies pin the Contents candidate and qualified Menus dev. They verify counts, relocation to root without publication loss, recursive deletion and restoration without republication. Full assembly also checks public disappearance of deleted-section links, retained configuration, rejected new memberships and explicit removal. No business logic added to Back.

## Maintenance Composer / Composer maintenance (2026-12-20)

FR : le proxy Dependabot bloque le catalogue Satis public (HTTP 403, egress not allowlisted). La déclaration d’un registre `composer-repository` sans identifiants a été rejetée par le validateur GitHub sur le candidat stable. Rétablir la configuration précédente, sans identifiant fictif ni secret. La résolution du proxy reste distincte ; les audits bloquants Composer restent actifs, et le prochain job de maintenance doit être contrôlé.

EN: the Dependabot proxy blocks the public Satis catalogue (HTTP 403, egress not allowlisted). GitHub’s validator rejected a `composer-repository` declaration without credentials on the stable candidate. Restore the previous configuration, without dummy credentials or secrets. Proxy resolution remains separate; blocking Composer audits remain active and the next maintenance job must be checked.

## Security maintenance / Maintenance de sécurité (2026-12-18)

FR : l'audit bloquant Back sur dev du 18 décembre signale 66 avis sur 19 composants Symfony. Les correctifs publiés dans Symfony 8.1.15 le 16 décembre imposent de relever les planchers des dépendances directes concernées et du conflit `symfony/security-http` sans changer la branche 8.1 ni PHP 8.4. La résolution ciblée utilise Composer, `--with-dependencies --minimal-changes`, sans scripts ni installation ; la qualification isolée contraint les composants Symfony 8.1 du lock à rester dans cette série même sans plugin Flex. Les audits complet et production, la validation stricte du manifeste et la CI de dev sont obligatoires, ainsi que le CT avant promotion stable. Les versions Core/Tooling ne sont pas volontairement modifiées. Aucun avis ignoré ni modification des garde-fous CI.

EN: the blocking Back dev audit on December 18 reports 66 advisories affecting 19 Symfony components. Fixes released in Symfony 8.1.15 on December 16 require raising the affected direct dependency floors and `symfony/security-http` conflict without switching the Symfony 8.1 or PHP 8.4 series. Resolve the targeted packages with Composer `--with-dependencies --minimal-changes` without scripts or installation; the isolated qualification explicitly keeps Symfony 8.1 lock components in that series even without the Flex plugin. Full and production audits, strict manifest validation, dev CI and crash tests before stable promotion are mandatory. Core/Tooling versions are not intentionally changed. No ignored advisory or CI guard bypass.

FR : lors de la résolution isolée seulement, le catalogue Satis peut être écarté en cas de timeout au profit des déclarations VCS publiques déjà présentes ; le manifeste original est restauré intégralement, et seul le hash de contenu du lock est recalculé par l'implémentation native Composer. Les versions et références Git internes verrouillées doivent rester identiques. La distribution stable conserve Satis.

EN: only during isolated resolution, a Satis timeout may be worked around by using the existing public VCS declarations; restore the entire original manifest and recompute only the lock content hash using Composer's native implementation. Locked internal versions and Git references must remain identical. Stable distribution retains Satis.

FR : [qualification du verrou](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50263339778) : 20 composants Symfony mis à jour vers 8.1.15 (les 19 concernés et DependencyInjection), aucune installation ni suppression, Core/Tooling inchangés. Validation stricte et audits complet et production réussis (zéro avis). La génération Composer actualise aussi les métadonnées `published-time` et `plugin-api-version` sans modifier les références des autres paquets. CI et CT restent requis.

EN: [lock qualification](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50263339778): 20 Symfony components updated to 8.1.15 (the 19 affected components plus DependencyInjection), no installs or removals, Core/Tooling unchanged. Strict validation and full and production audits passed (zero advisories). Composer also refreshes `published-time` and `plugin-api-version` metadata without changing other package references. CI and crash tests are still required.

## Documents et Contents / Documents and Contents

FR — Le job `documents-setup` assemble Contents depuis `dev` avec des sources locales prioritaires pour Documents et Tooling. Les révisions Documents `214a55a2` et Tooling `cdc4a2d0` incluent les projections publiques et leur récupération. Lors d’une évolution de ce contrat, actualiser les deux références et vérifier le démarrage du conteneur Symfony puis les tests HTTP et navigateur de l’assemblage.

EN — The `documents-setup` job combines Contents from `dev` with local sources taking precedence for Documents and Tooling. Documents `214a55a2` and Tooling `cdc4a2d0` include public projections and recovery. When this contract changes, refresh both references and verify Symfony container startup followed by the assembled HTTP and browser tests.

### Twig 3.32.1 — 2026-12-21

FR — Après quatre avis sur Twig, le Back exige `twig/twig ^3.32.1`. La [qualification Composer](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50831004792) a uniquement mis à jour Twig de 3.31.1 à 3.32.1. Validation stricte réussie, aucun avis dans les audits complet et production. La CI de dev et le CT local restent nécessaires avant promotion.

EN — Following four Twig advisories, Back requires `twig/twig ^3.32.1`. The [Composer qualification](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50831004792) updated only Twig from 3.31.1 to 3.32.1. Strict validation passed and both full and production audits returned no advisories. Dev CI and a local crash test remain required before promotion.

### Composer — dev

FR — Dans les manifestes temporaires de `prepare-native-dev-resolution.php`, les dépôts VCS officiels SymSvel utilisent `no-api: true` pour lire les métadonnées via Git. Les trois variantes vérifient cette option et la résolution de chaque paquet attendu en `dev-dev`. Les archives, les audits, le manifeste distribué et Satis restent inchangés. GitHub peut encore être sollicité pour les téléchargements.

EN — In temporary manifests generated by `prepare-native-dev-resolution.php`, official SymSvel VCS repositories use `no-api: true` to read metadata via Git. All three variants check this option and the `dev-dev` resolution of each expected package. Archives, audits, the distributed manifest and Satis remain unchanged. Downloads may still contact GitHub.

FR — [Comparaison du 22 décembre](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50975363212) sur tracking, sans installation : 521 puis 0 lignes `Downloading https://api.github.com/repos/` dans la trace Composer, à versions et références source identiques. Ce compteur exclut les autres appels des workflows.

EN — [December 22 comparison](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/50975363212) on tracking without installation: 521 then 0 `Downloading https://api.github.com/repos/` entries in Composer logs with identical versions and source references. This count excludes other workflow requests.

## Qualification de promotion éditoriale / Editorial promotion qualification

FR : l'assemblage HTTP épingle les candidats dev Contents `50239355`, Menus `a34fc67b`, Documents `04b7cd4d`, Languages `94f91834` ainsi que Tooling/Auth/GDPR déjà qualifiés. Les sources path sont vérifiées par SHA et verrou Composer ; le solveur indépendant conserve son rôle. La variante complète crée un document légal versionné, enregistre une acceptation explicite via le contrat serveur de Contents dans la fixture isolée, vérifie la lecture HTTP du titulaire, le refus BO et autre compte, la conservation de la preuve et du média après désactivation/corbeille et le refus d'un compte désactivé. BO seul refuse l'accès sans App. Pas de nouvelle logique métier Back. Le contrôle de transport Composer reste bloquant ; aucun contournement de l'authentification ni des audits. EN: the HTTP assembly pins qualified dev candidates Contents `50239355`, Menus `a34fc67b`, Documents `04b7cd4d`, Languages `94f91834` alongside the existing Tooling/Auth/GDPR candidates. Path sources are verified by SHA and Composer lock; the independent solver remains unchanged. The full variant creates versioned legal content, records explicit evidence through Contents' trusted service in the isolated fixture, checks actual holder HTTP reads, BO/other-account denial, retained proof and media after disabling/trash, and inactive-account rejection. BO-only denies access without App. No Back business logic. Composer transport remains a blocking check; authentication and audits are not bypassed.

## Verrou stable éditorial / Stable editorial lock

FR : Back requiert Tooling `^1.6` pour la promotion éditoriale ; Composer doit verrouiller la release stable v1.6.0 au commit qualifié `fc7b1eed`. Le canal dev conserve ses contraintes `dev-dev`. Validation Composer, audit du verrou et CI de PR avant release Back.

EN: Back requires Tooling `^1.6` for the editorial promotion; Composer must lock stable v1.6.0 at qualified commit `fc7b1eed`. The dev channel retains `dev-dev` constraints. Composer validation, lock audit and PR CI precede the Back release.

FR : `ComposerStableLockTest` vérifie la contrainte stable `^1.6` et le minimum verrouillé Tooling `1.6.0` ; les assertions du canal `dev-dev`, de fraîcheur du verrou et d'intégrité des références restent inchangées.

EN: `ComposerStableLockTest` checks the stable `^1.6` constraint and locked Tooling minimum `1.6.0`; dev-dev channel, lock freshness and reference integrity assertions are unchanged.

FR : le proxy Dependabot bloque le catalogue Satis public (HTTP 403, egress not allowlisted). La déclaration d’un registre `composer-repository` sans identifiants a été rejetée par le validateur GitHub. Le rétroportage de sécurité conserve la configuration valide de `main` ; aucun identifiant fictif ni secret n’est ajouté. La résolution du proxy est un chantier distinct ; les audits bloquants Composer restent actifs, et le prochain job de maintenance doit être contrôlé.

EN: the Dependabot proxy blocks the public Satis catalogue (HTTP 403, egress not allowlisted). GitHub’s validator rejected a `composer-repository` declaration without credentials. The security backport retains the valid `main` configuration; no dummy credential or secret is added. Proxy resolution is tracked separately; blocking Composer audits remain active and the next maintenance job must be checked.

FR : rétroportage sur la branche stable : conserver expressément Tooling `^1.6` / `v1.6.0` et les références internes déjà verrouillées sur `main`. Les 20 entrées Symfony qualifiées sur dev sont reprises ; le hash Composer est recalculé conformément à Locker::getContentHash et vérifié contre les hashes existants. La validation Composer stricte, les audits, la CI et le CT de ce candidat stable restent requis.

EN: stable backport explicitly retains Tooling `^1.6` / `v1.6.0` and internal references already locked on `main`. Carry over the 20 Symfony entries qualified on dev; recompute the Composer content hash following Locker::getContentHash, cross-checking existing hashes. Strict Composer validation, audits, CI and crash testing of this stable candidate are still required.

## Promotion stable 1.6.0 / Stable promotion 1.6.0

FR : Back nécessite Tooling `^1.7` ; le verrou doit être régénéré par Composer après publication de Tooling v1.7.0. Conserver les mises à jour de sécurité Symfony 8.1.15 et Twig 3.32.1. Validation stricte, audits et CI obligatoires avant fusion. Les fixtures d'assemblage éditorial épinglent les candidats dev qualifiés au 22 décembre.

EN: Back requires Tooling `^1.7`; regenerate the lock through Composer once Tooling v1.7.0 is published. Retain the Symfony 8.1.15 and Twig 3.32.1 security updates. Strict validation, audits and CI are required before merge. Editorial assembly fixtures pin the qualified December 22 dev candidates.

### Qualification des révisions historiques / Historical revision qualification

FR : conformément à l'ADR Contents 0004, le scénario éditorial assemblé vérifie que le contenu provisionné est ordinaire par défaut, puis active explicitement le versionnement avant la première publication. La vérification HTTP de la pièce jointe historique et de la révocation de son ancienne URL publique reste obligatoire dans les variantes BO seul et tous composants. Les révisions techniques ordinaires remplacées ne constituent pas un historique officiel.

EN: following Contents ADR 0004, the assembled editorial scenario checks that provisioned content defaults to ordinary mode, then explicitly enables versioning before its first publication. HTTP checks of the historical attachment and revocation of its former public URL remain mandatory in both BO-only and all-component variants. Superseded ordinary technical revisions are not official history.
