# Documentation : règles éditoriales

Les guides destinés au développeur sont placés sous docs/guides/<section>/, les notes de maintenance, ADR, incidents et procédures de release restent dans les autres dossiers de documentation GitHub. Ne pas ajouter de journal daté à un guide ; mettre à jour l'instruction concernée. Les anciens documents sont conservés comme historique et ne sont pas une seconde procédure d'installation.

Le parcours est validé par un développeur qui découvre SymSvel : installation CLI, création locale, code métier, module, mise à jour et production. Chaque guide décrit les fonctionnalités réellement supportées, avec commandes reproductibles. Les quatre captures Setup sont issues des vrais renderers de StandaloneSetup avec un workspace fictif, sans soumission de formulaire, base ni secrets. Le workflow Capture documentation Setup et la fixture tests/Fixtures/Documentation/render-setup.php permettent de régénérer les images à chaque évolution visuelle. Ce rendu n'est pas une validation fonctionnelle du déploiement ; les CT restent obligatoires. La prise en charge généralisée des vendors tiers et le premier déploiement entièrement manuel sans CD ne doivent pas être annoncés comme disponibles.

Les intitulés de navigation et les titres éditoriaux du site développeur sont en français. Une future version anglaise fera l'objet d'un chantier distinct ; les chemins techniques des rubriques ne sont pas traduits.

Pour tout nouvel environnement, distinguer préparation des prérequis, compatibilité de la CLI et installation complète qualifiée. Le guide Windows reste explicitement en préparation jusqu'au CT indépendant décrit dans [la procédure mainteneur](windows-qualification.md).


## Qualification de la navigation native / Native navigation qualification

FR : Native editorial assembly vérifie les origines Setup (BO seul ou tous composants), les six emplacements fixes, la suppression des anciennes routes génériques, les identités BO symboliques, les ACL et la conservation des arbres App désactivés. Le pont de lecture Contents/Menus reste testé sur l'assemblage complet ; la fixture isolée crée désormais l'association via GET/PUT /apibo/menus/content/{id}, vérifie les ACL, les générations obsolètes et l'interdiction de retirer le lien via l'éditeur générique. Aucun changement de logique métier Back.

EN: Native editorial assembly verifies Setup origins (BO-only or all components), fixed slots, removed generic routes, symbolic BO references, ACL and disabled App tree retention. The complete assembly still tests the Contents/Menus read bridge; the isolated fixture creates the association via GET/PUT /apibo/menus/content/{id}, verifying ACLs, stale generations and rejection of removal through the tree editor. No Back business logic changes.


FR : la qualification UX vérifie en HTTP l'activation et la désactivation du réglage natif languages.multilingual et le refus d'un enfant placé sous une route, avant la sauvegarde valide. EN: UX qualification checks the real native languages.multilingual setting enabled/disabled over HTTP and rejects a child under a route before a valid save.

FR : la qualification de promotion éditoriale inclut désormais les candidats Documents/Contents/Menus/Languages exacts et le contrôle HTTP des preuves par le véritable résolveur Auth. EN: editorial promotion qualification now pins exact Documents/Contents/Menus/Languages candidates and exercises HTTP evidence reads through the actual Auth resolver.
