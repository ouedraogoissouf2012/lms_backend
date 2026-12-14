# ADR — #1888 : une seule fin de visio, et la réouverture bornée par la consignation

- **Date** : 2026-12-14
- **Statut** : accepté (ARRÊT 1 validé le 14/12)
- **Issue** : lms_backend#1888
- **Lié** : #1885 (lot 1 : la présence par le temps en visio ; lot 2 : l'appel pré-rempli et la consignation)

## Contexte

Mesure en lecture seule de la prod, le 14/12 : deux séances étaient `visio_status = active` avec une fin posée.

| Séance | École | Début | Fin | État |
|---|---|---|---|---|
| 6 | 1 | 2026-09-23 09:39:58 | 09:39:49 | fin AVANT le début, `visio_active = 1` |
| 11 | 2 | 2026-11-27 10:48:00 | 11:45:27 | fin après le début, `visio_active = 0` |

Ces deux séances avaient reçu `presences_consignees_at = 2026-12-14 01:04:56` par la migration de #1898 (sans aucune
marque écrite : 0 ligne `origin = visio`).

Deux causes, lues dans le code :

1. **La fermeture automatique n'écrivait pas le statut.** `SeanceClosingService::close` posait `visio_active` et
   `visio_ended_at`, jamais `visio_status`. `AutoCloseEmptySeances` ne relit que les séances sans fin : « active »
   pour toujours (séance 11).
2. **Un redémarrage gardait l'ancienne fin.**
   - Le front réaffiche « Démarrer » dès que la visio n'est plus active (`VisioManager.vue`).
   - `VisioSessionService::start` ne contrôlait aucun état.
   - `demarrer()` réécrivait `visio_started_at = now()` sans toucher `visio_ended_at`.
   - Séance 6 : une entrée à 09:39:58, 9 secondes après la fin (mesure M2), désigne le redémarrage.

Effet aggravé par #1898. `FinalizeSeanceAttendances` prend toute séance dont la fin date de plus de 30 min. Une visio
redémarrée était donc finalisée **pendant qu'elle tournait** :
- ses élèves étaient déconnectés à l'ancienne fin ;
- ses présences étaient consignées une fois pour toutes, sur la base de la séance prévue.

## Décision

1. **Un seul point écrit la fin d'une visio** : `FinDeLaVisio::terminer`.
   - Il pose `terminee`, `visio_active = false` et une fin jamais antérieure au début (ramenée au début si besoin).
   - La fin manuelle (`VisioSessionService::end`) et la fermeture automatique (`SeanceClosingService::close`)
     l'appellent toutes deux.
   - La fermeture automatique ne lit plus que les sorties de CETTE visio (`left_at` ≥ début).
2. **Démarrer, c'est ouvrir LA visio de la séance** : `OuvertureDeLaVisio::ouvrir`.
   - Premier démarrage : début maintenant, et qui démarre est retenu (#1682).
   - Redémarrage, avant consignation : la même visio se rouvre. Le premier début reste, la fin s'efface. La base
     « réelle » du calcul couvre les deux sessions ; écraser le début effaçait la présence des élèves de la première.
   - **Après consignation : refus 409 `visio_consignee`**, sans aucune écriture. Le message dit quoi faire : « Les
     présences de cette séance sont déjà arrêtées. Créez une nouvelle séance pour reprendre le cours. » La
     consignation est un acte unique qui n'écrase jamais une marque (ADR #1885-02). Rouvrir après elle laisserait des
     « Absent » définitifs aux élèves de la seconde session.
   - La lecture de `presences_consignees_at` et la réouverture se font sous le verrou de la ligne, celui que prend
     la consignation : les deux ne se croisent pas.
3. **Reprise des données** par la migration `2026_12_14_030000_reprend_les_visios_restees_actives`.
   - Liste fermée des ids mesurés (6 et 11), et seulement s'ils sont encore « active » avec une fin.
   - Statut `terminee`, inactive ; fin bornée par le début (la dernière sortie d'après le début, sinon le début).
     Séance 6 : 09:56:05. Séance 11 : inchangée.
   - **Les deux restent marquées consignées** : `presences_consignees_at` n'est pas touché.
   - Idempotente, sans `down()` qui recréerait le défaut.
4. **Les écrans savent, avant le clic, si la visio se rouvre** (élargissement validé le 14/12, front#814).
   - Un seul calcul, `OuvertureDeLaVisio::presencesArretees`, à côté du refus qu'il annonce.
   - Il est lu par les projections des écrans qui démarrent une visio, dans les deux volets :
     - `visio.presences_arretees` : calendrier, « Mes séances », détail ;
     - `visio_presences_arretees` : forme plate, séances à venir, séances d'une matière.
   - Le détail ferme `window.can_start` une fois les présences arrêtées : le serveur ne propose plus ce qu'il
     refuserait.

## Conséquences

- Plus aucune séance ne reste « active » après une fermeture automatique. La finalisation ne prend plus une visio
  rouverte.
- Un enseignant coupé par erreur (fermeture automatique sur une coupure réseau) peut redémarrer jusqu'à la
  consignation, soit au moins 30 min après la fin. Après, il fait l'appel à la main ou crée une séance.
- Le front (#814) lit `presences_arretees` : il propose « Reprendre la visio » avant consignation, et sinon dit quoi
  faire. Le 409 reste le filet de sécurité ; son motif se lit **sous le bouton** qui l'a déclenché (règle R2).
- Un second clic sur « Démarrer » ne déplace plus le début, et ne change pas qui a démarré.

## Preuves

`tests/Feature/LMS/Visio/FinDeLaVisioTest.php`, `RepriseDesVisiosResteesActivesTest.php` et
`PresencesArreteesDansLesEcransTest.php` (une projection par test, et `can_start` faux après l'arrêt). Tous ont été
poussés seuls d'abord, et vus rouges, puis verts avec le code. Une falsification poussée en CI le confirme (cycle D74).
