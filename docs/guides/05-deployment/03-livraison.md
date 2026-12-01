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
