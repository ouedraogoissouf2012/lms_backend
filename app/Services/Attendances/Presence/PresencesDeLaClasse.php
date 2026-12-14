<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use App\Models\ESBTPAttendance;
use App\Models\Seance;
use Carbon\CarbonInterface;

/**
 * #1885 lot 2 — le calcul de la présence d'une séance pour toute sa classe : une seule lecture des intervalles
 * ({@see IntervallesDeConnexion}), le seuil de l'école ({@see ReglagesDeLaPresence}) et la base
 * ({@see BaseDeLaSeance}). L'appel (`LocalSaisieDeLAppel`) et la finalisation (`LocalConsignationDesPresences`) le
 * lisent ici : aucun ne recompte à sa façon.
 *
 * `null` quand rien ne se calcule : une séance dont la visio n'a jamais démarré (il n'y a rien à pré-remplir, c'est
 * un appel à la main), ou sans base.
 */
final class PresencesDeLaClasse
{
    public function __construct(private readonly IntervallesDeConnexion $intervalles) {}

    /** @param  iterable<ESBTPAttendance>  $lignes  les lignes de présence de la séance */
    public function de(Seance $seance, iterable $lignes, CarbonInterface $maintenant): ?CalculDeLaClasse
    {
        if ($seance->visio_started_at === null) {
            return null;
        }
        $base = BaseDeLaSeance::de($seance);
        if ($base === null) {
            return null;
        }

        return new CalculDeLaClasse(
            $base,
            ReglagesDeLaPresence::deLEcole($seance->institution_id)->seuilPourcentage,
            $base->nature !== BaseDeLaSeance::REELLE && $base->fin->greaterThan($maintenant),
            $this->intervalles->deLaSeance($seance, $lignes),
            $maintenant,
        );
    }
}
