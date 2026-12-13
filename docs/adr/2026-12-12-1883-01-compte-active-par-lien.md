# ADR-1883-01 — Un compte créé par l'école s'active par un lien

**Date :** 2026-12-12  
**Statut :** accepté (superviseure, 12/12 ; décision du user du 12/12 : « le mot de passe est automatique »)  
**Issue :** #1883 · s'appuie sur ADR-803-02 (jeton à usage unique) et ADR-1882-01 (état de l'envoi sur le jeton) · écran : frontend_lms#788

## Décision

**L'école ne choisit jamais le mot de passe d'autrui.** `POST /api/users` refuse `password` et
`password_confirmation` (422). Le compte naît **en attente** (`users.activation_en_attente = true`), avec un secret
aléatoire que personne ne connaît, et reçoit un lien d'activation : la personne le suit et pose SON mot de passe.

Un seul chemin remet un lien d'activation, quel que soit le parcours : `RemiseDuLienDActivation`.
1. `preparer()`, dans la transaction de création : le jeton est émis, et le précédent invalidé.
2. `annoncer()`, après le commit : `en_file` (#1882), puis la tâche `EnvoyerLeLienDActivation`.

| Parcours | Raison du lien | Où |
|---|---|---|
| Titulaire d'une école validée | `ouverture_ecole` | `SchoolRequestDecisionService` |
| Compte créé par la gestion | `compte_cree` | `CreationDeCompte` |
| Compte créé par import (avec une adresse) | `compte_cree` | `ImportApplyService` |
| « Renvoyer le lien » | `compte_cree` | `RenvoiDuLienDActivation` |
| « Mot de passe oublié » sur un compte en attente | `compte_cree` | `EnvoyerLeLienDeReinitialisation` |

La raison ne choisit que le texte du courriel (« Votre compte élève à l'école X »).

## Le marqueur : `activation_en_attente`, positif, `false` par défaut

- **Aucune reprise de données.** Les comptes existants, KLASSCI compris, gardent leur accès. Une colonne
  `activated_at` aurait imposé de dater tous les comptes, et une erreur de reprise aurait fermé des connexions en
  production.
- **Il passe à `false`** quand un mot de passe est posé :
  - par un lien (`ActivationController`, que ce soit un jeton d'activation ou de réinitialisation) ;
  - par l'administration (#1275).
- **Il passe à `true`** à chaque création sans mot de passe : gestion, import, titulaire d'école. Mesuré en production
  le 12/12 : les 4 jetons existants sont consommés, donc aucun titulaire n'est aujourd'hui en attente.

## La connexion d'un compte en attente ne dit rien (contre le texte de l'issue)

L'issue demandait un 403 `account_not_activated`. Mais un compte en attente n'a aucun mot de passe valide :
répondre avec ce motif, c'est répondre **sans vérifier de secret**, et dire à n'importe qui qu'une adresse a un compte
qui attend dans une école. La connexion répond donc « identifiants invalides », exactement comme pour une adresse
inconnue. Le leurre de hachage existant égalise le temps.

En échange, **« Mot de passe oublié » sur un compte en attente émet un nouveau lien d'ACTIVATION** :
- l'ancien lien est invalidé ;
- même anti-bombardement ;
- même réponse neutre.

La personne qui a perdu son courriel retrouve donc un lien seule, sans que rien ne soit révélé.

## Le lien de secours ne sort que vers l'administration, et seulement sans courriel

Quiconque tient le lien peut poser le mot de passe à la place de la personne, ce que #1275 refuse au coordinateur.
`activation_url` n'est donc rendu que si le lien NE PART PAS par courriel, et seulement à `comptes.mot_de_passe`
(l'administration). Sinon `null`. La même règle vaut pour le renvoi, et donc pour un compte importé sans adresse.

## Renvoyer le lien

`POST /api/users/{user}/activation-link` :
- accès : la gestion (`comptes.gerer`), sur un compte de son école (404 sinon) de rang strictement inférieur ;
- 409 si le compte est déjà actif ;
- deux limites :
  - par acteur : la limite nommée `lien-activation-renvoye`, 5 par minute ;
  - par compte : `activation.renvoi_intervalle_minutes`, 2 minutes, 429. Elle protège la boîte de la personne.

## Les deux volets

`POST /api/users` n'est borné par aucun mode (mesuré le 12/12 : gardes de route, matrice). La règle vaut donc aussi
pour un compte créé dans le LMS d'une école KLASSCI. Les comptes venus de KLASSCI, eux, ne passent pas par ici.

## Hors périmètre

- **L'inscription par code** (`InscriptionParCodeService`) : l'élève y choisit lui-même son mot de passe.
- **La synchronisation KLASSCI** (`ClasseStudentsSynchronizer`) : le mot de passe est celui de KLASSCI.

## Rupture de contrat et ordre de fusion

L'écran actuel envoie un mot de passe à `POST /api/users`. Il prendra un 422 tant que frontend_lms#788 n'est pas en
ligne. Ordre décidé : front#788 prêt et vert AVANT la fusion du serveur, puis les deux fusions se suivent.

## Comment on le vérifie

- `tests/Feature/Admin/LeCompteCreeSActiveParLienTest.php` couvre :
  - la naissance en attente, dans les deux volets, et le lien suivi ;
  - le courriel selon le rôle ;
  - la connexion identique à celle d'une adresse inconnue ;
  - l'activation, puis la connexion ;
  - la règle du lien de secours ;
  - #1275 ;
  - la tâche sans raison.
- `tests/Feature/Admin/RenvoyerLeLienDActivationTest.php` couvre : l'ancien lien → 410, l'envoi suivi, 409, 429, 404,
  403, et « Mot de passe oublié » sur un compte en attente.
- `tests/Feature/Import/ImportRemetUnLienDActivationTest.php` couvre : les comptes créés en attente, un lien par
  adresse, le compte existant non touché, et le rapport (`counts.liens`).
