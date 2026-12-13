# ADR-1882-01 — L'état de l'envoi d'un lien vit sur son jeton

**Date :** 2026-12-12  
**Statut :** accepté (superviseure, 12/12)  
**Issue :** #1882 · complète ADR-803-02 (jeton d'activation à usage unique) et #1620 (envoi du lien par courriel) · prépare #1883

## Décision

L'état de l'envoi par courriel d'un lien d'activation est porté par **le jeton de ce lien** :
`activation_tokens.envoi` (`en_file` | `envoye` | `echec`, ou `null`) et `activation_tokens.envoi_le`.

Un jeton = un lien = un envoi. La demande d'ouverture validée **désigne** son jeton
(`school_registration_requests.activation_token_id`), comme elle désigne déjà l'institution créée.

| Transition | Écrite par | Quand |
|---|---|---|
| → `en_file` | `AnnonceDuLienDActivation`, devenu `RemiseDuLienDActivation::annoncer()` (#1883) | à la validation, AVANT la mise en file, seulement si le canal de courriel existe |
| `en_file` → `envoye` | `EnvoyerLeLienDActivation::handle` | le relais SMTP a ACCEPTÉ le courriel |
| `en_file` → `echec` | `EnvoyerLeLienDActivation::handle` | titulaire ou école introuvable : un nouvel essai n'y changerait rien |
| `en_file` → `echec` | `EnvoyerLeLienDActivation::failed` | le dernier des trois essais a échoué |

Un seul écrivain bas niveau : `SuiviDeLEnvoi::poser()`. Il n'écrit que l'état et sa date : ni le lien, ni l'adresse.

**`envoye` veut dire « remis au service d'envoi »**, pas « reçu ». La notification n'est pas en file : un `handle`
réussi prouve que Brevo a accepté le message, rien de plus. L'API et l'écran le disent ainsi.

## Pourquoi sur le jeton, et non sur la demande comme le disait l'issue

- **#1883 le réutilise tel quel.** Un compte élève ou enseignant créé par l'école reçoit un jeton et la même tâche.
  Un renvoi du lien émet un nouveau jeton, donc un nouvel état. Un état posé sur la demande ne servirait qu'aux
  écoles : il faudrait un second foyer pour les comptes, et les deux finiraient par diverger.
- **Le « dernier jeton du compte » ne suffit pas.** Activation et réinitialisation (#808) partagent
  `activation_tokens`, sans colonne d'usage. La demande désigne donc SON jeton par une clé explicite.

## Alternatives écartées

- **L'état sur `school_registration_requests`** : inutilisable par #1883 (raison ci-dessus).
- **Le relire dans `jobs` ou `failed_jobs`** : la charge est chiffrée (`ShouldBeEncrypted`), le jeton y est
  introuvable sans la déchiffrer, et `failed_jobs` se purge.
- **Des colonnes sur `users`** : la migration de `activation_tokens` refuse déjà de mêler le cycle d'un lien au cycle
  du compte (« Table dédiée, et non colonnes sur users »).

## Compatibilité

- Une tâche mise en file avant ce changement n'a pas d'identifiant de jeton. `SerializesModels::__unserialize()` laisse
  alors la propriété non initialisée : la tâche la lit par `isset`, envoie, et n'écrit aucun état. Mesuré en
  production le 12/12 : 0 tâche en file, 0 en échec. La tolérance est gardée quand même, car elle ne coûte rien.
- `GET /admin/school-requests` sans `statut` rend la même file qu'avant. `per_page` garde son comportement
  (ramené entre 1 et 100).

## Comment on le vérifie

- `tests/Feature/SchoolRegistration/LEtatDeLEnvoiDuLienEstSuiviTest.php` couvre :
  - les trois transitions et leur date ;
  - l'école disparue, qui finissait auparavant en silence ;
  - la tâche d'avant #1882 ;
  - le cas sans canal ;
  - l'absence du lien et de l'adresse au journal.
- `tests/Feature/Docs/DemandesDOuvertureContractTest.php` couvre :
  - la spec, avec `additionalProperties: false` sur une ligne de la liste, et la preuve qu'elle mord ;
  - le filtre `statut` ;
  - le 422 ;
  - une seule lecture des jetons par page.
