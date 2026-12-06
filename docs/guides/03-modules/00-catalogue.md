# Catalogue des modules

Les modules natifs sont installés automatiquement par la CLI. Ils fournissent les fonctions de base de votre application ; vous n'avez pas à les réinstaller.

| Module | Fonction |
| --- | --- |
| Admins | Comptes administrateurs du BO |
| Auth | Authentification et parcours de compte |
| Roles | Rôles et protection des rôles système |
| ACLs | Droits d'accès par rôle et fonctionnalité |
| Settings | Paramètres du projet et des modules |
| Mails | Envoi d'e-mails, choix du transport et personnalisation native des modèles et de l'apparence / Email delivery, transport selection and native template and appearance customization |
| Languages | Langues et traductions |
| Countries | Référentiel des pays |
| TwoFactor | Double authentification |
| Users | Comptes utilisateurs (si App est installée) |
| GDPR (canal dev, CT) | Consentements, confidentialité et traitement explicite des comptes inactifs |
| Documents (canal dev, CT / dev channel) | Stockage persistant public/privé, cycle documentaire et composants réutilisables / Persistent public/private storage, lifecycle and reusable components |

## Ajouter un module facultatif

Vérifiez d'abord son nom de package, les dépendances, sa disponibilité dans le canal de votre projet et ses instructions de configuration. Pour un module publié :

~~~bash
symsvel require symsvel-framework/module-NOM
~~~

Remplacez NOM par le nom réel du package. Les modules obligatoires ne peuvent pas être désinstallés. Les modules facultatifs possèdent leur propre guide une fois installés ; retrouvez-les dans cette rubrique.

Brevo et Google Login sont des modules facultatifs en préparation : ne les installez pas sur la seule base de leur nom. Attendez leur disponibilité dans votre canal et leur guide validé.

Pour découvrir les modules disponibles avant leur installation, consultez les [dépôts officiels](https://github.com/orgs/Symsvel-Framework/repositories).

Tracking est un module facultatif (canal dev, CT). Il propose GA4 et Meta Pixel sur App/Front, uniquement après consentement GDPR et sur les routes publiques auditées. Aucun suivi dans BO. Installer dans un projet dev avec `symsvel require symsvel-framework/module-tracking:dev-dev`. Compléter les informations légales via Languages et vérifier les SDK au CT. Aucune publication stable annoncée.

FR : Documents est natif, BO seul compris, sans bibliothèque ni menu générique. Les modules métier possèdent les autorisations et relations. La disponibilité du canal dev exige la recette Flex et les CT d'installation ; aucune release stable annoncée.

EN: Documents is native, including BO-only, without a generic library or menu. Business modules own authorizations and relations. Dev availability requires Flex recipe distribution and installation CT; no stable release announced.
