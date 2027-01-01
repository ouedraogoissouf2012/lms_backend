<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\SousPeriode;
use App\Models\TrainingSession;
use Carbon\CarbonInterface;

/**
 * École du LMS : la période de la classe, et la sous-période qui contient le jour de l'école (bornes incluses ; deux
 * sœurs ne se chevauchent jamais, `SousPeriodesDeLaPeriode`). Toutes deux bornées explicitement à l'établissement.
 */
final class LocalePeriodeDeLaClasse implements PeriodeDeLaClasse
{
    public function de(Classe $classe, CarbonInterface $aujourdhui): ?array
    {
        $periode = $classe->training_session_id === null ? null : TrainingSession::query()
            ->where('institution_id', $classe->institution_id)
            ->find($classe->training_session_id, ['id', 'libelle', 'starts_on', 'ends_on']);
        if (! $periode instanceof TrainingSession) {
            return null;
        }

        $jour = $aujourdhui->toDateString();
        $sousPeriode = SousPeriode::query()
            ->where('institution_id', $classe->institution_id)
            ->where('training_session_id', $periode->id)
            ->whereDate('debut', '<=', $jour)
            ->whereDate('fin', '>=', $jour)
            ->orderBy('debut')
            ->first(['libelle', 'debut', 'fin']);

        return [
            'libelle' => (string) $periode->libelle,
            'debut' => $periode->starts_on?->toDateString(),
            'fin' => $periode->ends_on?->toDateString(),
            'sous_periode' => $sousPeriode === null ? null : [
                'libelle' => (string) $sousPeriode->libelle,
                'debut' => $sousPeriode->debut->toDateString(),
                'fin' => $sousPeriode->fin->toDateString(),
            ],
        ];
    }
}
