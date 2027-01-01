<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Services\Rappels\ReglagesDesRappels;

/**
 * lms#1936 (R3) : `GET|PUT /api/lms/rappels/reglages`, les rappels de séance de l'école de l'appelant. Le coordinateur
 * les consulte (`permission:pilotage.consulter`), l'administration les règle (`permission:rappels.reglages`).
 *
 * Sous `settings.rappels`, délais dans une liste fermée ({@see ReglagesDesRappels::regles()}) ; journal
 * `rappels_settings_updated`. La porte commune : {@see ReglagesDeLEcoleController}.
 */
final class ReglagesDesRappelsController extends ReglagesDeLEcoleController
{
    protected function section(): string
    {
        return ReglagesDesRappels::class;
    }

    protected function journal(): string
    {
        return 'rappels_settings_updated';
    }

    protected function enregistre(): string
    {
        return 'Réglages des rappels enregistrés.';
    }
}
