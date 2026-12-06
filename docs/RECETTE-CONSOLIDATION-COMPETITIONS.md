# Recette de consolidation Licence & Compétition

## Avant production
- Sauvegarder la base et les fichiers, conserver le ZIP précédent. Utiliser uniquement des clubs et sportifs fictifs sur DEV.
- L'import premium accepte déjà 10 fichiers CSV et 100 événements par lot ; vérifier les statuts français, erreurs par ligne, sélection partielle, forclusion J-5 si absente, création en brouillon et rapport de création.
- Deux imports premium simultanés du même événement : vérifier un seul brouillon et un résultat explicite pour l'autre demande. Le verrou ne couvre pas les créations manuelles hors import premium.
- Calendrier public : vérifier événements publics ouverts/clôturés, brouillons et privés masqués ; tester comptes hors région, nationaux et DROM-COM, affiliation/licence et forclusion. Contrôler aussi les URL directes, AJAX et POST avec comptes non autorisés.
- Inscriptions : vérifier EntryDeduplication::guarded_insert avec deux requêtes simultanées pour le même licencié, puis licences différentes. Ne pas exécuter de résolution destructive de doublons. Vérifier également les participants externes, dont la clé de dédoublonnage est distincte.
- RegistrationSnapshotService existe : vérifier configuration de UFSC_REGISTRATION_BACKUP_KEY (clé aléatoire privée de 32 caractères minimum) et extension sodium, cron et état des deux sauvegardes horaires et de clôture. Ne pas mettre la clé dans GitHub. Vérifier restauration sélective d'une inscription manquante sur DEV, et refus sur données modifiées ou dépendances incompatibles. Les snapshots locaux ne remplacent pas une sauvegarde externe.
- Charge : sur DEV uniquement, créer un jeu de 1000 inscriptions fictives, mesurer latence médiane et p95, erreurs, doublons, mémoire et cohérence des compteurs. Rejouer génération multi-tatamis, pesées, impressions A4, saisie/verrouillage résultats. Comparer à la version précédente dans les mêmes conditions. Aucun seuil de performance ni mesure ne sont revendiqués ici.
- Vérifier les tests GitHub et la recette réelle avant publication. Aucun test de charge, audit complet des endpoints ou exercice de restauration réel n'a été exécuté dans cette PR.
