<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use App\Models\ConnexionVisio;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use Carbon\CarbonInterface;

/**
 * #1885 — les intervalles de connexion de chaque participant d'une séance, en UNE requête.
 *
 * Un participant sans intervalle (séance d'avant #1885 : aucune reprise) compte sa ligne de présence comme un seul
 * intervalle, de `joined_at` à `left_at` ; ouvert s'il est encore connecté. Filtres explicites (école et séance) : la
 * lecture ne dépend pas de l'école résolue.
 */
final class IntervallesDeConnexion
{
    /**
     * @param  iterable<ESBTPAttendance>  $lignes  les lignes de présence de la séance
     * @return array<int, list<array{0: CarbonInterface, 1: CarbonInterface|null}>> par compte
     */
    public function deLaSeance(Seance $seance, iterable $lignes): array
    {
        $parCompte = [];
        $connexions = ConnexionVisio::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)
            ->where('seance_id', $seance->id)
            ->orderBy('entree_at')
            ->get(['user_id', 'entree_at', 'sortie_at']);
        foreach ($connexions as $connexion) {
            $parCompte[$connexion->user_id][] = [$connexion->entree_at, $connexion->sortie_at];
        }

        foreach ($lignes as $ligne) {
            if ($ligne->user_id !== null && $ligne->joined_at !== null && ! isset($parCompte[$ligne->user_id])) {
                $sortie = $ligne->status === 'connected' ? null : ($ligne->left_at ?? $ligne->joined_at);
                $parCompte[$ligne->user_id] = [[$ligne->joined_at, $sortie]];
            }
        }

        return $parCompte;
    }
}
