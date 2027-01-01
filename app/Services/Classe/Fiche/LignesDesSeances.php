<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\SeanceUserHidden;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : chaque séance du programme, telle que la fiche la montre à ce lecteur. Les heures sont des
 * instants ISO en UTC : le front les met en forme dans le fuseau de l'école.
 *
 * Pour l'apprenant seulement : sans les séances qu'il a masquées (la règle de sa liste de séances, D119), et son
 * assiduité à chaque séance terminée ({@see Assiduite}), quand l'école a des présences lisibles.
 */
final class LignesDesSeances
{
    public function __construct(private readonly EnregistrementsPourLeLecteur $enregistrements) {}

    /**
     * @param  list<SeanceDuProgramme>  $seances
     * @return list<array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}>
     */
    public function de(array $seances, User $lecteur, ?PresencesDeLEleve $presences, CarbonInterface $maintenant): array
    {
        $apprenant = $presences !== null;
        $seances = $apprenant ? self::sansLesMasquees($seances, $lecteur) : $seances;
        $ids = array_map(static fn (SeanceDuProgramme $s): int => $s->seance->id, $seances);
        $marques = $presences?->marques($lecteur, $ids);
        $enregistrements = $this->enregistrements->de($ids, $lecteur, $apprenant);

        $lignes = [];
        foreach ($seances as $seance) {
            $statut = StatutDeSeance::de($seance, $maintenant);
            $marque = $statut === StatutDeSeance::Terminee ? ($marques[$seance->seance->id] ?? null) : null;
            $lignes[] = ['quand' => $seance->debut, 'seance' => $seance, 'ligne' => [
                'id' => $seance->identifiant,
                'titre' => $seance->seance->titre,
                'matiere' => $seance->seance->matiere_nom,
                'enseignant' => $seance->enseignant,
                'debut' => $seance->debut->toIso8601String(),
                'fin' => $seance->fin->toIso8601String(),
                'fin_estimee' => $seance->finEstimee,
                'facultative' => $seance->facultative(),
                'visio' => $seance->seance->visio_enabled === true,
                'statut' => $statut->value,
                'assiduite' => $marque === null ? null : Assiduite::depuis($marque, $seance->facultative())->value,
                'enregistrement' => $enregistrements[$seance->seance->id] ?? null,
                'chiffres' => null,
            ]];
        }

        return $lignes;
    }

    /**
     * @param  list<SeanceDuProgramme>  $seances
     * @return list<SeanceDuProgramme>
     */
    private static function sansLesMasquees(array $seances, User $apprenant): array
    {
        if ($seances === []) {
            return [];
        }
        $masquees = array_flip(Entiers::de(SeanceUserHidden::query()->withoutGlobalScope('institution')
            ->where('user_id', $apprenant->id)
            ->whereIn('seance_id', array_map(static fn (SeanceDuProgramme $s): int => $s->seance->id, $seances))
            ->pluck('seance_id')
            ->all()));

        return array_values(array_filter($seances, static fn (SeanceDuProgramme $s): bool => ! isset($masquees[$s->seance->id])));
    }
}
