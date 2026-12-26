<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Models\Seance;
use App\Models\SeanceUserHidden;
use App\Models\User;
use App\Services\Audience\ClasseAudienceSource;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use App\Services\Seances\ResponsableDeSeance;
use App\Services\Visio\VisioActorAuthorization;

/**
 * lms#1936 (R6) : QUI reçoit le rappel d'une séance, en lot (une séance à la fois, quelle que soit sa classe).
 *
 * - Les apprenants, si l'école les prévient : l'audience de la séance ({@see ClasseAudienceSource::studentsOf()}),
 *   la classe désignée par la séance et les inscriptions actives selon l'autorité de l'école (C40) : un élève admis
 *   dans la séance est prévenu, et réciproquement.
 * - L'enseignant, si l'école le prévient : par la règle de {@see VisioActorAuthorization::teacherOwns()} (l'identité
 *   d'enseignant KLASSCI, à défaut le responsable de la séance, #1881, #1908).
 * - Sont écartés : la séance masquée par l'élève, les rappels coupés par le compte (R1), le compte injoignable.
 *
 * Hors requête, aucun tenant n'est posé : chaque lecture est bornée à l'école de la séance, explicitement.
 */
final class DestinatairesDuRappel
{
    public function __construct(
        private readonly ClasseAudienceSource $audience,
        private readonly VisioActorAuthorization $proprietaires,
        private readonly PreferencesDeRappel $preferences,
    ) {}

    /** @return list<User> par identifiant croissant */
    public function de(Seance $seance, ReglagesDesRappels $reglages): array
    {
        $comptes = [];
        $eleves = $reglages->apprenants ? $this->audience->studentsOf($seance)->all() : [];
        $enseignants = $reglages->enseignant ? $this->enseignants($seance) : [];
        foreach ([...$eleves, ...$enseignants] as $compte) {
            $comptes[(int) $compte->id] = $compte;
        }
        ksort($comptes);

        $ecartes = array_flip([
            ...$this->ontMasque($seance),
            ...$this->preferences->coupesParmi((int) $seance->institution_id, array_keys($comptes)),
        ]);

        return array_values(array_filter(
            $comptes,
            static fn (User $compte): bool => ! isset($ecartes[(int) $compte->id]) && RegleDuRappel::joignable($compte),
        ));
    }

    /** @return list<User> */
    private function enseignants(Seance $seance): array
    {
        $comptes = User::query()->withoutGlobalScope('institution')->where('institution_id', $seance->institution_id);
        $candidats = $seance->klassci_enseignant_id !== null
            ? $comptes->where('klassci_enseignant_id', $seance->klassci_enseignant_id)->get()
            : $comptes->whereKey(ResponsableDeSeance::idDe($seance) ?? 0)->get();

        return array_values($candidats->filter(fn (User $compte): bool => $this->proprietaires->teacherOwns($seance, $compte))->all());
    }

    /** @return list<int> */
    private function ontMasque(Seance $seance): array
    {
        $ids = [];
        foreach (SeanceUserHidden::query()->withoutGlobalScopes()->where('seance_id', $seance->id)->pluck('user_id') as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}
