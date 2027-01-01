<?php

declare(strict_types=1);

namespace App\Services\Classe\Synthese;

use App\Enums\AttendanceMark;
use App\Models\Classe;
use App\Services\Attendances\PresenceRetenue;
use App\Services\Attendances\Suivi\TauxDePresence;
use App\Services\Classe\Fiche\ChiffresDesSeances;
use App\Services\Classe\Fiche\SeanceDuProgramme;
use Carbon\CarbonImmutable;

/**
 * frontend_lms#913 (F4b) : la ligne d'une classe dans la synthèse, sur ses séances comptées, par les règles des
 * chiffres de F4a, bornées aux élèves de LA classe (les faits sont lus pour toutes les classes à la fois) :
 *
 * - présent : {@see PresenceRetenue::compteePresente()} ; sinon absent, justifié si `excused` ;
 * - `presence_moyenne` : LA règle du taux ({@see TauxDePresence}, décision de l'ARRÊT 1 de F4b) : les absences
 *   justifiées hors du dénominateur, pourcentage entier, `null` sans séance comptée ;
 * - `absents` : les absences (élève × séance), justifiées comprises, comme la liste de F4a ; `absents_ayant_ouvert` :
 *   celles dont l'élève a ouvert l'enregistrement de la séance ;
 * - `ouvertures` : la somme des `ouvert_par` de F4a (enregistrement `disponible` pour l'enseignant).
 *
 * École KLASSCI (`$marques` à `null`) : taux, absents et absents ayant ouvert valent `null` (Q1 de #1683).
 */
final class LigneDeLaSynthese
{
    /**
     * @param  list<int>  $eleves  ceux de la classe
     * @param  list<array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}>  $seances
     * @param  array<int, array<int, AttendanceMark>>|null  $marques  par séance puis élève
     * @param  array<int, array<int, string>>  $ouvertures  par chapitre puis élève
     * @return array{id: int, libelle: string, effectif: int, seances: int, presence_moyenne: int|null, absents: int|null, absents_ayant_ouvert: int|null, ouvertures: int}
     */
    public static function de(Classe $classe, int $identifiant, array $eleves, array $seances, ?array $marques, array $ouvertures): array
    {
        $presents = $absents = $justifiees = $ayantOuvert = $ouvertes = 0;
        $delaClasse = array_flip($eleves);
        foreach ($seances as $l) {
            $chapitre = ChiffresDesSeances::chapitreDisponible($l);
            $ouverts = $chapitre === null ? [] : array_intersect_key($ouvertures[$chapitre] ?? [], $delaClasse);
            $ouvertes += count($ouverts);
            foreach ($eleves as $eleve) {
                $marque = $marques[$l['seance']->seance->id][$eleve] ?? AttendanceMark::Absent;
                if (PresenceRetenue::compteePresente($marque)) {
                    $presents++;

                    continue;
                }
                $absents++;
                $justifiees += $marque === AttendanceMark::Excused ? 1 : 0;
                $ayantOuvert += isset($ouverts[$eleve]) ? 1 : 0;
            }
        }
        $lues = $marques !== null;

        return [
            'id' => $identifiant,
            'libelle' => (string) $classe->libelle,
            'effectif' => count($eleves),
            'seances' => count($seances),
            'presence_moyenne' => $lues ? TauxDePresence::de($presents, $absents - $justifiees) : null,
            'absents' => $lues ? $absents : null,
            'absents_ayant_ouvert' => $lues ? $ayantOuvert : null,
            'ouvertures' => $ouvertes,
        ];
    }
}
