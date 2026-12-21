# Cache Composer de la CI Back

Les jobs qui installent des paquets partagent les archives Composer par système et par graphe (lock du squelette ou assemblage). Une modification du lock ou du catalogue natif renouvelle la clé. Les archives précédentes restent réutilisables si Composer les demande. À froid, plusieurs jobs peuvent télécharger les mêmes archives avant le premier enregistrement.

Seul le dossier files est sauvegardé. Les identifiants, les métadonnées des dépôts, les clones et vendor restent propres au job. Les variantes de résolution sans installation utilisent directement Git et ne restaurent aucune archive.

Pour vérifier le fonctionnement, comparer les étapes Composer archives et le nombre de téléchargements sur deux exécutions de la même branche. En cas de cache corrompu, supprimer la clé concernée dans Actions ou changer le préfixe de version.
