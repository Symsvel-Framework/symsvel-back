# 4. Configurer le projet en local

Le wizard s'ouvre sur une adresse 127.0.0.1 avec un port choisi par la CLI. Gardez le terminal ouvert pendant la configuration.

**Médias et documents / Media and documents :** le dossier `storage` est créé à côté de `backend`. Le vhost dédié ou l'alias Back `/media/` vise uniquement `storage/public`. Ne jamais exposer la racine du stockage ni ses dossiers protégés. / The `storage` directory is created alongside `backend`. The dedicated virtual host or Back `/media/` alias points only to `storage/public`. Never expose the storage root or its protected directories. Voir / See [les chemins et restrictions des vhosts](03-creer-un-projet.md#preparer-les-vhosts-et-le-stockage-prepare-virtual-hosts-and-storage).

## Étape 1 : projet et base de données

![Setup local : configuration du projet et choix du SGBD](images/local-config.png)

1. Saisissez le nom du projet et son domaine local.
2. Renseignez les origines réellement utilisées par le backend et les interfaces installées (schéma, hôte et port éventuel, sans chemin).
3. Choisissez PostgreSQL, MySQL, MariaDB ou SQLite.
4. Renseignez les informations de connexion à votre serveur SQL. Pour SQLite, choisissez le chemin du fichier relatif au backend.
5. Validez. SymSvel prépare la base et exécute les migrations.

Exemple : http://api.catalogue.test pour Back, http://bo.catalogue.test pour BO, http://app.catalogue.test pour App. Utilisez les adresses correspondant à vos propres hôtes virtuels.

## Étape 2 : premier administrateur

![Setup local : création du premier administrateur](images/local-admin.png)

Saisissez l'adresse e-mail, puis un mot de passe conforme aux critères affichés (au moins 12 caractères, majuscule, minuscule, chiffre et caractère spécial). Confirmez et validez.

La finalisation compile les interfaces installées. Ouvrez ensuite l'adresse du BO configurée à l'étape 1 et connectez-vous avec ce compte.

Si vous interrompez le wizard, reprenez-le depuis le workspace :

~~~bash
symsvel setup
~~~

En cas d'échec, consultez le message du wizard et le journal privé .symsvel/setup-error.log lorsqu'il est présent. Ne supprimez pas la base pour relancer une phase récupérable.

[Étape suivante : découvrir le projet](05-premiers-pas.md).

Les diagnostics techniques du Setup natif et de ses commandes sont en anglais (ADR 0012). En cas d'échec de commande, le journal privé `.symsvel/setup-error.log` reste la référence ; les informations sensibles sont masquées comme auparavant. Les formulaires et le parcours de reprise restent inchangés.


## Stockage local préparé par la CLI / CLI-prepared local storage

FR : sur macOS/Linux, la CLI prépare le stockage avant le wizard et réalise le probe natif sous le compte HTTP choisi. Le wizard local accepte uniquement l'indication de qualification issue de son environnement de processus ; aucun champ HTTP ne peut définir cette indication. Il vérifie à nouveau les quatre propriétaires/modes et normalise l'URL publique, sans écriture documentaire sous le compte développeur. La phase 2 conserve son contrôle d'identité. Le Setup production utilise toujours son provisionnement et son probe physiques propres. Si une autorisation système est refusée, relancer symsvel setup depuis le projet après résolution ; aucun reset nécessaire. Le transfert est limité à un volume neuf ou vide et n'élargit aucune ACL. Windows conserve le parcours existant.

EN: on macOS/Linux, CLI prepares storage before the wizard and runs the native probe as the selected HTTP account. The local wizard only accepts the qualification indication from its process environment; no HTTP field can set it. It rechecks all four owners/modes and normalizes the public URL without document writes as the developer account. Phase 2 retains its identity check. Production Setup still provisions and physically probes storage itself. If system authorization is refused, resume with symsvel setup from the project after resolving it; no reset is needed. Transfer is limited to a new or empty volume and does not widen ACLs. Windows retains its existing flow.


### Suggestions d'origines / Origin suggestions

FR : modifier le domaine principal actualise les URL proposées des quatre composants (HTTP en local, HTTPS en production). Une URL personnalisée, y compris une URL facultative volontairement vide, reste inchangée. Après une erreur de validation, les URL correspondant aux suggestions du domaine soumis restent automatiques ; les valeurs personnalisées sont conservées. Pour réactiver une suggestion, saisir l'URL proposée pour le domaine courant. Les deux parcours sont qualifiés dans un navigateur réel.

EN: changing the main domain updates the four suggested component URLs (HTTP locally, HTTPS in production). A customized URL, including an intentionally empty optional URL, remains unchanged. After a validation error, URLs matching the submitted domain's suggestions remain automatic; customized values are preserved. To restore automatic behavior, enter the suggested URL for the current domain. Both flows are exercised in a real browser.

FR : si PHP-FPM utilise un compte différent du développeur, macOS/Linux peut demander votre **mot de passe système dans le terminal** (sudo), avant l'ouverture du navigateur. Il s'agit du mot de passe de votre session système, et non du mot de passe PostgreSQL/MySQL ni du futur administrateur SymSvel. Sudo n'affiche normalement aucun caractère pendant la saisie. Le mot de passe n'est ni lu ni stocké par SymSvel. Si sudo dispose déjà d'une autorisation valide, aucune saisie supplémentaire n'est nécessaire.

EN: if PHP-FPM runs under a different account, macOS/Linux may request your **system password in the terminal** (sudo) before opening the browser. This is your operating-system account password, not the PostgreSQL/MySQL password or the future SymSvel administrator password. Sudo normally displays no characters while typing. SymSvel neither reads nor stores the password. A valid cached sudo authorization may avoid another prompt.


**Configuration locale / Local configuration :** le Setup génère `backend/.env.local` ; aucun `.env.dev` n'est distribué. Ne versionnez pas le secret généré. Pour un projet existant, voir [ADR 0011](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/adr/0011-bootstrap-php-natif.md) avant de retirer un ancien fichier d'environnement. / Setup generates `backend/.env.local`; no `.env.dev` is shipped. Never commit the generated secret. For existing projects, see ADR 0011 before removing a legacy environment file.
