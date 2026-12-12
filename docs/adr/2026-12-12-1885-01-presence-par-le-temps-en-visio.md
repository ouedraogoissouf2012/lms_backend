# ADR-1885-01 — La présence se déduit du temps cumulé en visio

**Date :** 2026-12-12  
**Statut :** accepté (ARRÊT 1 validé par la superviseure le 12/12, décisions 1 à 4)  
**Issue :** #1885 (remarque n° 13 du test de bout en bout) · lot 1 de 2 · liées : #1683, #1886, #1887, #1888

## Contexte

`esbtp_attendance` n'a qu'UNE ligne par (séance, participant). `AttendanceLifecycleService::record` remet `joined_at`
à zéro à chaque retour, et chaque sortie réécrit `duration_minutes` avec la seule dernière session. Un élève présent
de 0 à 5 min puis de 55 à 60 min comptait donc 5 minutes, et son heure de première entrée était perdue. Quatre
chemins fermaient une connexion, chacun à sa façon. Sous 50 %, `AttendanceStatusService` étiquetait l'élève
« Présent ».

## Décision

1. **Les intervalles de connexion : la table `connexions_visio`** (entrée, sortie nulle tant que la session est
   ouverte).
   - `ConnexionsVisio` est le seul écrivain. `ouvrir()` est appelé à l'arrivée, sans effet si un intervalle est déjà
     ouvert : un rechargement reste la même session (#683). `fermer()` est appelé au seul point de sortie,
     `AttendanceLifecycleService::disconnect()`.
   - La sortie volontaire, les deux détecteurs d'inactivité, la fermeture automatique et la finalisation passent tous
     par `disconnect()`. Les heures de sortie restent celles d'avant ; la durée est désormais un entier partout.
   - Une table plutôt qu'un compteur cumulé : le seuil se règle et la base peut changer, donc on doit pouvoir
     recalculer ; le retard exige la première entrée ; une absence contestée se prouve.
   - Pas de reprise des données. Une séance d'avant compte sa ligne comme un seul intervalle (`IntervallesDeConnexion`).
2. **Une règle pure, `PresenceCalculee`.**
   - Le temps est l'UNION des intervalles (`UnionDesIntervalles`) : deux onglets ouverts ensemble ne comptent qu'une
     fois. Il est coupé à la base et à l'instant présent.
   - La base est donnée par `BaseDeLaSeance` :
     - `reelle` : la visio terminée ;
     - `prevue` : la séance programmée ;
     - `estimee` : le début plus 2 h quand `fin_seance` manque. La production en compte 3 sur 6 séances terminées.
   - Une visio dont la fin précède le début (#1888) n'est pas une base. Sans début programmé, rien n'est calculé.
   - Statut :
     - sous le seuil, ou sans connexion : `absent` ;
     - sinon `late` si la première entrée dépasse de plus de 5 min le démarrage RÉEL de la visio (le début programmé
       si la visio n'a pas démarré) ;
     - sinon `present`.
   - Comparaison en entiers : 49,9 % n'atteint pas 50 %.
3. **Le seuil par école** : `settings.presence.seuil_pourcentage`, de 1 à 100, 50 par défaut.
   - `GET|PUT /api/lms/suivi/presence/reglages`, `permission:suivi.reglages`.
   - Même porte que les seuils du décrochage, factorisée dans `ReglagesDeLEcoleController`, `ReglagesDeLEcole`
     (écriture sous verrou) et `SeuilsBornes`.
   - Journal : `presence_settings_updated`.
4. **Le défaut est corrigé.** Sous le seuil de l'école, `AttendanceStatusService` rend « Absent » ❌. La liste des
   participants lit le temps CUMULÉ et le seuil de l'école.
5. **KLASSCI : indicatif.** Le libellé s'affiche, mais aucune marque n'est écrite ; l'appel se saisit dans KLASSCI
   (cause racine de #673). Dit dans l'OpenAPI.

## Hors de ce lot

- **Lot 2** (avec front#797) :
  - `PresenceCalculee` pré-remplit l'appel (`presence_calculee`, jamais écrite à la lecture) ;
  - la finalisation écrit la marque des élèves sans marque, origine `visio`, une fois par séance ;
  - une marque manuelle n'est jamais écrasée.
- **Base de la liste des participants** : #1887 (programmation KLASSCI, sinon 120 min).
- **Les règles 75/25 et « plus de 3 min »** : #1683.
- **Les deux détecteurs d'inactivité** : #1886.

## Comment on le vérifie

- `PresenceCalculeeTest` :
  - les parts 0, 49, 50 et 100 % ;
  - les reconnexions ;
  - le chevauchement ;
  - le retard au-dessus et en dessous du seuil ;
  - le seuil de l'école ;
  - le temps hors de la base ;
  - une séance en cours, une base estimée, une fin avant le début, l'absence de base.
- `AttendanceStatusServiceTest` : la borne à 49 et 50 %, et le seuil de l'école.
- `LesConnexionsVisioSontGardeesTest` : les intervalles, les quatre chemins de sortie, et la liste (10 min et non 5 ;
  le seuil de l'école).
- `ReglagesDeLaPresenceTest` : défaut, réglage, bornes, une école sans effet sur une autre, rôles, contrat.
- Falsifications locales (12/12), chacune rougit sa garde :
  - sans la branche « Absent » : 4 échecs ;
  - sans `fermer()` : 5 échecs ;
  - la somme au lieu de l'union : 1 échec.
