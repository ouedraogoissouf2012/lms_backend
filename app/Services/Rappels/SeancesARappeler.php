<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Models\Institution;
use App\Models\Seance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * lms#1936 (R6) : les séances dont un rappel PEUT être dû à cet instant, toutes écoles confondues, avec l'école et ses
 * réglages lus une fois par école. La recherche vise les débuts que chaque palier possible peut viser
 * ({@see EcheancesDuRappel::debutsVises()}) ; la règle de l'école et de la séance ({@see RegleDuRappel}) écarte le
 * reste. Les paliers dus de chaque séance se tranchent ensuite, à la seconde, par {@see EcheancesDuRappel::dus()}.
 */
final class SeancesARappeler
{
    public function __construct(private readonly RegleDuRappel $regle) {}

    /** @return list<array{0: Seance, 1: ReglagesDesRappels}> par début croissant */
    public function a(CarbonImmutable $maintenant): array
    {
        $plages = EcheancesDuRappel::debutsVises($maintenant, [...ReglagesDesRappels::PREMIERS, ...ReglagesDesRappels::SECONDS]);
        $seances = Seance::query()->withoutGlobalScope('institution')
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->where(static function (Builder $debuts) use ($plages): void {
                foreach ($plages as [$premier, $dernier]) {
                    $debuts->orWhereBetween('date_seance', [$premier, $dernier]);
                }
            })
            ->orderBy('date_seance')
            ->orderBy('id')
            ->get();

        $ecoles = Institution::query()->whereKey($seances->pluck('institution_id')->unique()->values()->all())->get()->keyBy('id');
        $retenues = [];
        foreach ($seances as $seance) {
            $ecole = $ecoles->get($seance->institution_id);
            $reglages = RegleDuRappel::reglagesDe($ecole instanceof Institution ? $ecole : null);
            if ($ecole instanceof Institution && $this->regle->pourLaSeance($seance, $ecole, $reglages, $maintenant) === null) {
                $retenues[] = [$seance, $reglages];
            }
        }

        return $retenues;
    }
}
