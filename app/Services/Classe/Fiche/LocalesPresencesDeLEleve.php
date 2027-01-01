<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\AttendanceMark;
use App\Models\User;
use App\Services\Attendances\PresenceRetenue;
use App\Services\Attendances\Suivi\LocalSuiviDesPresences;
use Illuminate\Support\Facades\DB;

/**
 * École créée depuis le LMS : la marque de {@see PresenceRetenue::expression()}, lue en une requête, et la règle du
 * suivi des présences ({@see LocalSuiviDesPresences}) : sans ligne, l'élève est absent.
 */
final class LocalesPresencesDeLEleve implements PresencesDeLEleve
{
    /** @return array<int, AttendanceMark> */
    public function marques(User $eleve, array $seanceIds): array
    {
        $marques = array_fill_keys($seanceIds, AttendanceMark::Absent);
        if ($seanceIds === []) {
            return $marques;
        }

        $lignes = DB::table('esbtp_attendance as a')
            ->where('a.institution_id', $eleve->institution_id)
            ->where('a.user_id', $eleve->id)
            ->whereIn('a.seance_id', $seanceIds)
            ->selectRaw('a.seance_id, '.PresenceRetenue::expression('a.mark', 'a.status').' as marque')
            ->get();
        foreach ($lignes as $ligne) {
            $marque = is_string($ligne->marque ?? null) ? AttendanceMark::tryFrom($ligne->marque) : null;
            if ($marque !== null && is_numeric($ligne->seance_id ?? null)) {
                $marques[(int) $ligne->seance_id] = $marque;
            }
        }

        return $marques;
    }
}
