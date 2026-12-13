<?php

declare(strict_types=1);

namespace App\Services\Visio;

use App\Models\ConnexionVisio;
use App\Models\ESBTPAttendance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * #1885 — le seul écrivain des intervalles de connexion à la visio ({@see ConnexionVisio}).
 *
 * - {@see ouvrir()} : à l'arrivée ({@see AttendanceLifecycleService::record()}). Sans effet si un intervalle est
 *   déjà ouvert : un double clic ou un rechargement continue la MÊME session (#683), il n'en ouvre pas une seconde.
 * - {@see fermer()} : au seul point de sortie ({@see AttendanceLifecycleService::disconnect()}), par lequel passent la
 *   sortie volontaire, les deux détecteurs d'inactivité, la fermeture automatique et la finalisation.
 *
 * Écrit hors de toute école résolue (jobs planifiés) : l'école et la séance viennent de la ligne de présence, et le
 * scope de l'école est levé au profit de filtres explicites.
 */
final class ConnexionsVisio
{
    public function ouvrir(ESBTPAttendance $ligne, CarbonInterface $entree): void
    {
        if ($this->ouverts($ligne)->exists()) {
            return;
        }

        ConnexionVisio::query()->create([
            'institution_id' => $ligne->institution_id,
            'seance_id' => $ligne->seance_id,
            'user_id' => $ligne->user_id,
            'entree_at' => $entree,
            'sortie_at' => null,
        ]);
    }

    /** Une sortie antérieure à l'entrée (horloges, dernier signal) ferme l'intervalle à son entrée : jamais négatif. */
    public function fermer(ESBTPAttendance $ligne, CarbonInterface $sortie): void
    {
        $fin = Carbon::instance($sortie);
        foreach ($this->ouverts($ligne)->get() as $intervalle) {
            $intervalle->sortie_at = $fin->lessThan($intervalle->entree_at) ? $intervalle->entree_at : $fin;
            $intervalle->save();
        }
    }

    /** @return Builder<ConnexionVisio> */
    private function ouverts(ESBTPAttendance $ligne): Builder
    {
        return ConnexionVisio::query()->withoutGlobalScope('institution')
            ->where('institution_id', $ligne->institution_id)
            ->where('seance_id', $ligne->seance_id)
            ->where('user_id', $ligne->user_id)
            ->whereNull('sortie_at');
    }
}
