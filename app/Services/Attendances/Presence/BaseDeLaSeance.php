<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use App\Models\Seance;
use App\Services\Seances\SeanceHoraireResolver;
use Carbon\CarbonInterface;

/**
 * #1885 — la fenêtre sur laquelle se mesure la présence d'une séance, et ce qu'elle vaut (ARRÊT 1 validé le 12/12).
 *
 * - `reelle` : la visio, de son démarrage à sa fin, quand elle est terminée.
 * - `prevue` : la séance programmée (`date_seance` → `fin_seance`), quand la visio ne l'est pas.
 * - `estimee` : sans `fin_seance`, le début plus la durée d'ouverture par défaut
 *   ({@see SeanceHoraireResolver::OUVERTURE_PAR_DEFAUT_HEURES}) ; le calcul le DÉCLARE.
 *
 * Une visio dont la fin précède le début (#1888) n'est pas une base : la séance prévue la remplace. Sans début
 * programmé, aucune base, et rien n'est calculé (`null`).
 *
 * Le retard se mesure depuis le démarrage RÉEL de la visio : un élève n'entre pas avant que la salle soit ouverte, et
 * un enseignant en retard ne met pas toute la classe en retard. Sans visio démarrée, depuis le début programmé.
 */
final readonly class BaseDeLaSeance
{
    public const REELLE = 'reelle';

    public const PREVUE = 'prevue';

    public const ESTIMEE = 'estimee';

    private function __construct(
        public CarbonInterface $debut,
        public CarbonInterface $fin,
        public string $nature,
        public CarbonInterface $debutDuRetard,
    ) {}

    public static function de(Seance $seance): ?self
    {
        $demarree = $seance->visio_started_at;
        $terminee = $seance->visio_ended_at;
        if ($demarree !== null && $terminee !== null && $terminee->greaterThan($demarree)) {
            return new self($demarree, $terminee, self::REELLE, $demarree);
        }

        $prevu = $seance->date_seance;
        if ($prevu === null) {
            return null;
        }
        $fin = $seance->fin_seance ?? $prevu->copy()->addHours(SeanceHoraireResolver::OUVERTURE_PAR_DEFAUT_HEURES);
        if (! $fin->greaterThan($prevu)) {
            return null;
        }

        return new self($prevu, $fin, $seance->fin_seance === null ? self::ESTIMEE : self::PREVUE, $demarree ?? $prevu);
    }

    public function secondes(): int
    {
        return $this->fin->getTimestamp() - $this->debut->getTimestamp();
    }
}
