<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\SousPeriode;
use App\Models\TrainingSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * École du LMS : la période de la classe, et la sous-période qui contient le jour de l'école (bornes incluses ; deux
 * sœurs ne se chevauchent jamais, `SousPeriodesDeLaPeriode`). Toutes deux bornées explicitement à l'établissement de
 * la classe. Une classe sans établissement n'a aucune période.
 */
final class LocalePeriodeDeLaClasse implements PeriodeDeLaClasse
{
    public function de(Classe $classe, CarbonInterface $aujourdhui): ?array
    {
        return $this->desClasses([$classe], $aujourdhui)[$classe->id] ?? null;
    }

    public function desClasses(array $classes, CarbonInterface $aujourdhui): array
    {
        $lues = array_fill_keys(array_map(static fn (Classe $classe): int => $classe->id, $classes), null);
        $avecPeriode = array_values(array_filter($classes, static fn (Classe $c): bool => $c->training_session_id !== null && is_int($c->institution_id)));
        if ($avecPeriode === []) {
            return $lues;
        }

        $ecoles = array_values(array_unique(array_map(static fn (Classe $c): ?int => $c->institution_id, $avecPeriode)));
        $periodes = TrainingSession::query()
            ->whereIn('institution_id', $ecoles)
            ->whereKey(array_values(array_unique(array_map(static fn (Classe $c): ?int => $c->training_session_id, $avecPeriode))))
            ->get(['id', 'institution_id', 'libelle', 'starts_on', 'ends_on'])
            ->keyBy('id');
        $sousPeriodes = self::sousPeriodesDuJour($ecoles, $periodes, $aujourdhui);
        foreach ($avecPeriode as $classe) {
            $periode = $periodes->get($classe->training_session_id);
            if ($periode instanceof TrainingSession && $periode->institution_id === $classe->institution_id) {
                $lues[$classe->id] = self::enTableau($periode, $sousPeriodes[$periode->id] ?? null);
            }
        }

        return $lues;
    }

    /**
     * La première (par début) des sous-périodes qui contiennent le jour, par période, de l'établissement de sa période.
     *
     * @param  list<int|null>  $ecoles
     * @param  Collection<array-key, TrainingSession>  $periodes
     * @return array<int, SousPeriode>
     */
    private static function sousPeriodesDuJour(array $ecoles, Collection $periodes, CarbonInterface $aujourdhui): array
    {
        if ($periodes->isEmpty()) {
            return [];
        }

        $jour = $aujourdhui->toDateString();
        $parPeriode = [];
        $lues = SousPeriode::query()
            ->whereIn('institution_id', $ecoles)
            ->whereIn('training_session_id', array_values(array_map(static fn (TrainingSession $p): int => $p->id, $periodes->all())))
            ->whereDate('debut', '<=', $jour)
            ->whereDate('fin', '>=', $jour)
            ->orderBy('debut')
            ->get(['training_session_id', 'institution_id', 'libelle', 'debut', 'fin']);
        foreach ($lues as $sousPeriode) {
            $periode = $periodes->get($sousPeriode->training_session_id);
            if ($periode instanceof TrainingSession && $periode->institution_id === $sousPeriode->institution_id && ! isset($parPeriode[$periode->id])) {
                $parPeriode[$periode->id] = $sousPeriode;
            }
        }

        return $parPeriode;
    }

    /** @return array{libelle: string, debut: string|null, fin: string|null, sous_periode: array{libelle: string, debut: string, fin: string}|null} */
    private static function enTableau(TrainingSession $periode, ?SousPeriode $sousPeriode): array
    {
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
