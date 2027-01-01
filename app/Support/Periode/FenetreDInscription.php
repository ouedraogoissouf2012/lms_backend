<?php

declare(strict_types=1);

namespace App\Support\Periode;

use Illuminate\Support\Carbon;

/**
 * La fenêtre d'inscription d'une Période (#1208) : `enrollment_opens_at` et
 * `enrollment_closes_at`, lues au JOUR, bornes INCLUSIVES, dans le fuseau de
 * l'application (UTC, l'heure légale de la Côte d'Ivoire).
 *
 * Lue par la phase (`TrainingSessionPhase`). La porte des codes ne la lit plus
 * (#1977, décision du user du 01/01/2027) : seules une classe archivée ou pleine
 * refusent un code.
 *
 * ## Une borne nulle ne tranche rien
 *
 * Elle n'est ni « pas encore ouverte » ni « déjà fermée ». Pour la phase, sans
 * ouverture, pas d'« inscriptions ouvertes » : les dates absentes ne font pas
 * basculer de phase (ADR-711-04).
 */
final class FenetreDInscription
{
    public function __construct(
        private readonly ?Carbon $ouverture,
        private readonly ?Carbon $fermeture,
    ) {}

    /** Aujourd'hui est AVANT le jour d'ouverture ; le jour même est ouvert dès minuit. */
    public function pasEncoreOuverte(): bool
    {
        return $this->ouverture !== null
            && Carbon::today()->lessThan($this->ouverture->copy()->startOfDay());
    }

    /** Aujourd'hui est APRÈS le jour de fermeture ; le jour même reste ouvert jusqu'à minuit. */
    public function dejaFermee(): bool
    {
        return $this->fermeture !== null
            && Carbon::today()->greaterThan($this->fermeture->copy()->startOfDay());
    }
}
