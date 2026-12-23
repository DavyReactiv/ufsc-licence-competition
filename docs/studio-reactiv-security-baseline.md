# Socle Studio Reactiv Security — v1.0

## Contrôles
- GitHub Actions : PR vers main, push main et exécution manuelle. Jeton en lecture seule sauf publication SARIF CodeQL sur dépôt public. Aucune fusion ou mise en production par ces nouveaux workflows.
- Dependabot : mises à jour hebdomadaires des écosystèmes présents ; activer également Dependency graph, Dependabot alerts et security updates dans Settings si disponibles. Examiner les PR avant fusion.
- Gitleaks : analyse de l'historique et logs expurgés ; traiter les alertes et révoquer tout secret confirmé avant suppression.
- Semgrep CE : analyse locale, sans télémétrie ; les règles publiques p/default évoluent. Pas de service Semgrep Cloud. 
- CycloneDX : artefact JSON dans Actions, inventaire de l'arbre source avec Syft ; peut être incomplet sans fichier de verrouillage ou pour les composants non déclarés. Inventaire de l'archive de livraison à compléter si nécessaire.
- CodeQL : JS/TS uniquement ; PHP non pris en charge.
- PHPStan / WPCS : contrôles existants dans Competition Quality.
- ZAP : workflow manuel uniquement ; configurer la variable Actions STUDIO_REACTIV_ZAP_STAGING_URL avec l'origine HTTPS d'une recette isolée autorisée, sans données réelles. Confirmer lors du lancement. Ne jamais viser la production. Analyse passive non authentifiée, ne vérifie pas toute la logique d'autorisation.

## Validation
1. Ouvrir les PR, vérifier les diff et exécuter les jobs disponibles. Les workflows de recette manuels deviennent utilisables après fusion.
2. Examiner les échecs et faux positifs, ne pas ignorer une alerte sans justification. Aucun statut requis ajouté automatiquement ; activer les protections de branche après stabilisation si le forfait le permet.
3. Les quotas GitHub Actions existants s'appliquent ; vérifier les limites et éviter les dépenses payantes. Aucun abonnement activé.
4. Ne jamais publier de données réelles dans les rapports ou fixtures. Ne pas considérer les scans comme une certification de conformité RGPD/CRA.
5. Rollback : revert de la PR de configuration ; ne pas supprimer les protections existantes. Les dépendances d'outillage des nouveaux jobs PHP sont installées en environnement CI temporaire et ne modifient pas les dépendances applicatives.

## Suivi
Conserver les résultats, corriger les alertes, tester les permissions métier et les sauvegardes. Contrôler périodiquement les versions des outils et les dépendances. Les versions majeures d'actions et règles publiques non figées doivent être revues régulièrement ; les images versionnées ne sont pas immuables par digest.
