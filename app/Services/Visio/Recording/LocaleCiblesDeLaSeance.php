<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\RecordingFailureReason;
use App\Models\Classe;
use App\Models\Matiere;
use App\Models\Seance;
use App\Services\Seances\LocalSeanceCreator;
use App\Services\Seances\ResponsableDeSeance;

/**
 * Les cibles d'une séance d'école AUTONOME (#1483) : ses colonnes locales, celles qu'écrit
 * {@see LocalSeanceCreator}. Rien n'y est jamais rangé dans `klassci_*`.
 *
 * ## L'enseignant est son responsable, à défaut son auteur
 *
 * La règle de `VisioActorAuthorization::teacherOwns` et de `SeanceRecordingAccessService` :
 * pour une séance sans identité KLASSCI, son propriétaire est son responsable, à défaut son
 * auteur ({@see ResponsableDeSeance}, #1908). Un compte absent ou hors de l'école donne `[]`,
 * donc AUCUN candidat : jamais une recherche élargie, qui enverrait la vidéo dans le cours
 * d'un collègue de la même matière (#707).
 */
final class LocaleCiblesDeLaSeance implements CiblesDeLaSeance
{
    public function matiere(Seance $seance): Matiere|RecordingFailureReason
    {
        if ($seance->matiere_id === null) {
            return RecordingFailureReason::MissingLocalMatiereId;
        }

        return Matiere::query()
            ->where('institution_id', $seance->institution_id)
            ->whereKey($seance->matiere_id)
            ->first() ?? RecordingFailureReason::MatiereNotFound;
    }

    public function classe(Seance $seance): ?Classe
    {
        if ($seance->classe_id === null) {
            return null;
        }

        return Classe::query()
            ->where('institution_id', $seance->institution_id)
            ->whereKey($seance->classe_id)
            ->first();
    }

    /**
     * Jamais `null` : une séance locale déclare toujours son enseignant.
     *
     * @return list<int>
     */
    public function enseignants(Seance $seance): array
    {
        $enseignant = ResponsableDeSeance::enseignantDe($seance);

        return $enseignant === null ? [] : [(int) $enseignant->id];
    }
}
