# ADR-1885-02 — L'appel arrive pré-rempli, et les présences calculées sont écrites à la finalisation

**Date :** 2026-12-13  
**Statut :** accepté (ARRÊT 1 du lot 2 validé par la superviseure le 13/12, décisions 1 à 4)  
**Issue :** #1885 · lot 2 de 2 · écran : frontend_lms#797 · précédent : ADR-1885-01

## Contexte

Le lot 1 calcule la présence depuis le temps cumulé en visio, mais ce calcul n'était que montré, dans la liste des
participants. Aucune marque n'était écrite. Or, sans marque, `PresenceRetenue` compte PRÉSENTE toute ligne
« connecté » ou « déconnecté », QUEL QUE SOIT le temps passé. Un élève resté 2 minutes sur 60 était donc présent dans
les rapports et le tableau de bord. Le seuil de l'école ne changeait rien à ce qui était retenu.

## Décision

1. **Le calcul est montré dans l'appel, et n'y est posé que s'il est clos.**
   - `GET …/appel` rend `seuil_presence` (le seuil de l'école) et, pour chaque élève, `presence_calculee` :
     `{mark, pourcentage, minutes, minutes_base, base, provisoire}`. Il vaut `null` quand la visio n'a jamais démarré.
   - `provisoire` : la base n'est pas close. La visio n'est pas terminée et la fin prévue n'est pas passée. Un calcul
     provisoire rapporte le temps déjà écoulé à TOUTE la base : il marquerait absente presque toute la classe. L'écran
     le montre, sans pré-remplir.
   - La lecture n'écrit rien.
2. **Le serveur décide l'origine, jamais l'écran.**
   - À l'écriture (`PUT …/appel`), une marque égale au calcul NON provisoire du moment reçoit l'origine `visio`.
     Toute autre marque reçoit `delegated`. Qui l'a posée et quand restent écrits dans les deux cas.
   - Le client n'envoie aucune origine. Ainsi « validé tel que calculé » et « corrigé à la main » se distinguent sur la
     ligne, sans qu'un client puisse s'attribuer l'origine `visio`.
3. **La finalisation écrit les présences calculées, une fois par séance.**
   - Elle passe par le port `ConsignationDesPresences`, appelé par `FinalizeSeanceAttendances` APRÈS la déconnexion,
     qui ferme les intervalles. La source est choisie par l'école de la SÉANCE (`sourceForInstitution`), parce qu'un
     job n'entre pas le tenant.
   - Chaque élève actif de la classe SANS marque reçoit la marque calculée, avec l'origine `visio` et sans auteur.
     Un élève jamais connecté reçoit une ligne de statut visio nul, marquée absent.
   - **Une marque existante n'est jamais touchée** : la marque de l'appel l'emporte. Une justification validée plus
     tard rend l'absence « Excusé », par la règle existante (`DecisionSurJustificatif`).
   - La nouvelle colonne `seances.presences_consignees_at` est posée dans la MÊME transaction que les marques, sous le
     verrou de la séance. Une seconde passe, concurrente ou non, n'écrit rien. Un nouveau seuil ne réécrit donc pas
     le passé.
   - **Le passé n'est pas réécrit.** La migration pose la date du déploiement sur les séances dont la visio est déjà
     terminée, sans écrire aucune marque. Elle est idempotente et ne touche que sa colonne. La superviseure mesure
     en production, avant la fusion, le nombre de séances concernées.
4. **École KLASSCI : rien n'est écrit.** L'appel s'y fait dans KLASSCI (`KlassciSaisieDeLAppel` refuse déjà). Deux
   sources écrivant la même présence, c'est la cause racine de #673. `KlassciConsignationDesPresences` n'écrit ni
   marque ni date ; le calcul reste indicatif dans la liste des participants.

## Conséquences

- Le défaut est fermé pour les séances à venir : un élève sous le seuil est retenu absent, même s'il s'est connecté.
- Un seul calcul par séance (`PresencesDeLaClasse`), lu par l'appel et par la finalisation. La ligne « jamais
  connecté » vient d'un seul constructeur, `LigneSansConnexion`, partagé par l'appel et la
  consignation.
- Une séance finalisée avant la fin prévue de sa base garde sa date nulle : elle est reprise à la passe suivante.
- **Dette tracée :** une séance passée sans marque reste comptée par l'ancienne règle (connecté = présent), par
  choix : la réécrire changerait des rapports déjà lus.
