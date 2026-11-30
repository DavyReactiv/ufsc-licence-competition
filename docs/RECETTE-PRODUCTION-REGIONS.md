# Recette avant production — UFSC Licences & Compétitions

La PR #580 est limitée à la stabilisation territoriale. Ne pas considérer les imports XLSX de plateaux, la création effective des combats ou les PV PDF comme livrés.

## Préconditions
- Sauvegarde de la base et des deux versions installées des plugins ; environnement de recette avec UFSC Gestion actif.
- Télécharger le ZIP du workflow Build production plugin sur le commit final fusionné, pas le ZIP Source code.
- Vérifier le véritable déroulement du test WordPress E2E ; les étapes ignorées faute de secret UFSC_PARENT_TOKEN ne sont pas un test fonctionnel réussi.

## Contrôles bloquants
- National : accès complet autorisé, recherche licences, événements et tarifs.
- Régional A : recherche licence et accès direct à une compétition A autorisés ; B refusés ; exports hors territoire refusés.
- Multi-régional A+B : accès aux deux, C refusé.
- Régional sans région : aucune liste ni compteur de compétition, aucune recherche licence, aucune écriture.
- Lecture seule : aucune écriture même en POST direct ; révocation des droits effective.
- Vérifier les libellés de régions historiques et outre-mer, les événements sans région et les compétitions interrégionales.
- Vérifier import FFST, création native de licence, affiliations, WooCommerce et génération des PDF existants.
- Vérifier les nouveaux menus et permissions réelles des comptes, y compris si UFSC Gestion est désactivé sur une instance de recette isolée.

## Déploiement
Installer sur recette, exécuter les contrôles ci-dessus, puis installer sur production après sauvegarde. En cas d'anomalie d'accès, suspendre les accès concernés et restaurer la version antérieure si nécessaire. Aucun tag de publication ni déploiement automatique n'est demandé par cette PR.
