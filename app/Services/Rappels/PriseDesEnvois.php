<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Enums\EtatDuRappel;
use App\Models\EnvoiDeRappel;
use App\Models\Seance;
use Illuminate\Support\Carbon;

/**
 * lms#1936 (R6) : PRENDRE un rappel avant de le mettre en file. La clé unique `(seance, compte, palier, début visé)`
 * tranche : `insertOrIgnore` n'insère qu'une fois, et seule la prise qui a inséré met une tâche en file. Deux passages
 * de la commande, ou deux serveurs, n'envoient donc jamais deux fois le même rappel ; la base en est la garantie, pas
 * le verrou de la planification (`withoutOverlapping`, `onOneServer`), qui n'en est que la première ligne.
 */
final class PriseDesEnvois
{
    /** @return int|null la ligne prise ; `null` si une autre prise l'a déjà */
    public function prendre(Seance $seance, int $compteId, int $palier): ?int
    {
        $cle = [
            'seance_id' => $seance->id,
            'user_id' => $compteId,
            'palier_minutes' => $palier,
            'debut_vise' => $seance->date_seance,
        ];
        $maintenant = Carbon::now();

        $insere = EnvoiDeRappel::query()->insertOrIgnore([$cle + [
            'institution_id' => $seance->institution_id,
            'etat' => EtatDuRappel::EnFile->value,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]]);
        if ($insere !== 1) {
            return null;
        }

        $id = EnvoiDeRappel::query()->withoutGlobalScopes()->where($cle)->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Les comptes déjà pris pour ce palier et ce début : un passage suivant ne tente plus leur prise.
     *
     * @return list<int>
     */
    public function dejaPris(Seance $seance, int $palier): array
    {
        $ids = [];
        $lignes = EnvoiDeRappel::query()->withoutGlobalScopes()
            ->where('seance_id', $seance->id)
            ->where('palier_minutes', $palier)
            ->where('debut_vise', $seance->date_seance)
            ->pluck('user_id');
        foreach ($lignes as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}
