# 3. Créer un projet

Créez un dossier vide, puis lancez la CLI depuis votre terminal. Ce parcours suppose une CLI fonctionnelle. Sous Windows, suivez le [guide de qualification](01a-windows.md) et utilisez impérativement `symsvel create-project --components=all --dev` pour le CT initial SQLite ; l'exemple stable ci-dessous concerne les systèmes déjà validés :

~~~bash
mkdir catalogue
cd catalogue
symsvel create-project --components=all
~~~

Le BO est toujours installé. Choisissez les interfaces selon vos besoins :

| Option | Backend | BO | App | Front |
| --- | --- | --- | --- | --- |
| bo | Oui | Oui | Non | Non |
| app | Oui | Oui | Oui | Non |
| front | Oui | Oui | Non | Oui |
| all | Oui | Oui | Oui | Oui |

App est destinée à l'espace utilisateur ; Front à l'interface publique. Pour un projet métier, utilisez le canal stable (par défaut). L'option --dev sélectionne les branches de développement du framework ; elle est réservée aux essais de nouvelles fonctionnalités.

La CLI récupère les dépendances, installe les modules natifs nécessaires, prépare les interfaces et ouvre automatiquement le wizard dans votre navigateur.

Si vous configurez un serveur web local, dirigez le document root du backend vers backend/public et les interfaces compilées vers leurs dossiers build. Ne pointez jamais un document root sur la racine du projet.

## Préparer les vhosts et le stockage / Prepare virtual hosts and storage

**FR : le dossier des médias et documents se nomme `storage`, au même niveau que `backend`.** SymSvel le crée automatiquement ; préparez les chemins de vos vhosts dès maintenant, sans créer ce dossier manuellement.

**EN: the media and document directory is named `storage`, alongside `backend`.** SymSvel creates it automatically; prepare your virtual host paths now, without manually creating this directory.

~~~text
catalogue/
├── backend/
│   └── public/
└── storage/
    ├── public/
    ├── private/
    └── system/
~~~

| Usage | Chemin / Path |
| --- | --- |
| Racine web Back / Back document root | `catalogue/backend/public` |
| Médias publics / Public media | `catalogue/storage/public` |
| Documents privés / Private documents | `catalogue/storage/private` |
| Fichiers internes / Internal files | `catalogue/storage/system` |

**FR :** un vhost dédié (par exemple `http://cdn.catalogue.test`) doit viser exclusivement `storage/public`. Sans URL dédiée, configurez l'alias `/media/` sur le Back vers ce même dossier. Ne jamais exposer `storage`, `storage/private` ni `storage/system` ; désactiver le listing, les liens symboliques et l'exécution de scripts et appliquer les restrictions de service statique du [contrat Setup](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/projets/setup.md). Le wizard ne crée pas vos vhosts. Si votre serveur exige des chemins existants au démarrage, attendez le provisionnement avant d'activer le vhost, mais préparez sa configuration à l'avance.

**EN:** a dedicated virtual host (for example `http://cdn.catalogue.test`) must point exclusively to `storage/public`. Without a dedicated URL, configure the Back `/media/` alias to point to the same directory. Never expose `storage`, `storage/private` or `storage/system`; disable directory listing, symlinks and script execution and apply the static-serving restrictions in the [Setup contract](https://github.com/Symsvel-Framework/symsvel-back/blob/main/docs/projets/setup.md). The wizard does not create virtual hosts. If the server requires existing paths at startup, activate the virtual host after provisioning, but prepare its configuration in advance.

[Étape suivante : configurer le projet](04-setup-local.md).
