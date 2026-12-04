# Recette bloquante — intégrité sportive UFSC

Cette première correction de l'import événement ne constitue pas une garantie de durabilité des inscriptions. Ne pas déployer sur cette seule base.

## Travaux restant à implémenter et vérifier

- Import multi-lignes et multi-fichiers avec prévisualisation, validation, rapport par ligne, normalisation des statuts et forclusion J-5 à 23h59 locale si absente ; conserver les dates explicites.
- Vérifier le sélecteur athlètes, les filtres de saison/statut et permissions territoriales, y compris les brouillons administrativement accessibles. Ne pas ouvrir publiquement les brouillons.
- Auditer toutes les écritures d'inscriptions (club, administration, individuel, CSV, plateau). Référence stable, confirmation uniquement après commit et relecture, preuve téléchargeable, idempotence durable et résistance aux soumissions concurrentes. Préserver les engagements multiples autorisés.
- Transactions compatibles avec le moteur SQL, traitement des erreurs partielles, reprise après interruption, journal d'audit sécurisé et rapport réconcilié avec les données persistées. Échec e-mail sans annulation de l'inscription.
- Annulation/archivage réversibles, détection des orphelins sans suppression automatique. Aucun écrasement des données historiques ni migration destructive.
- Sauvegardes cohérentes et versionnées avec manifeste, empreintes et compteurs, stockage privé, copie indépendante chiffrée, planification fiable, alertes en cas d'échec. Définir et mesurer RPO/RTO ; restauration sélective avec prévisualisation, sauvegarde préalable et préservation des données plus récentes. Tester hors production.
- Contrôle d'intégrité et état de référence à la forclusion ; vérifier le plateau avant génération des combats. Préserver pesées, combats et résultats.
- Respecter les permissions nationales/régionales et DROM-COM, minimisation des données personnelles et politique de conservation.

## Recette obligatoire avant mise en production

- Quatre disciplines Normandie le 16/01/2027 (forclusion 11/01) et K1 Réunion le 20/02/2027 (forclusion 15/02). Vérifier cinq événements distincts, disponibilité du sélecteur et absence de doublons.
- Tester inscriptions fictives 100, 500 et 1000, concurrence, double clic, perte réseau avant/après commit, échec SQL, échec e-mail, import partiel, actualisation, changement de saison et mise à jour.
- Comparer identifiants et volumes exacts avant/après ; aucune disparition silencieuse ni confirmation non persistée.
- Restaurer une sauvegarde dans un environnement isolé et mesurer la perte maximale et le délai de reprise ; vérifier les inscriptions plus récentes.
- Exécuter lint PHP, CI, tests de permissions et non-régression. Documenter les résultats et les limites. Aucun test destructif sur production.

Toutes ces cases restent à valider. Un CI vert seul ne prouve pas la restauration ni la durabilité. Ne pas fusionner ou déployer automatiquement.
