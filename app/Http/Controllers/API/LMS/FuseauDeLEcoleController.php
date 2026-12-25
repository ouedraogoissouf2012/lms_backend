<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Services\Ecole\FuseauDeLEcole;

/**
 * lms#1936 (R3, décision P10) : `GET|PUT /api/lms/ecole/fuseau`, le fuseau horaire de l'école de l'appelant. Le
 * coordinateur le consulte (`permission:pilotage.consulter`), l'administration le règle (`permission:ecole.fuseau`).
 *
 * Sous `settings.fuseau`, une zone de la liste fermée ({@see FuseauDeLEcole::regles()}) ; journal
 * `fuseau_settings_updated`. La porte commune : {@see ReglagesDeLEcoleController}.
 */
final class FuseauDeLEcoleController extends ReglagesDeLEcoleController
{
    protected function section(): string
    {
        return FuseauDeLEcole::class;
    }

    protected function journal(): string
    {
        return 'fuseau_settings_updated';
    }

    protected function enregistre(): string
    {
        return 'Fuseau horaire enregistré.';
    }
}
