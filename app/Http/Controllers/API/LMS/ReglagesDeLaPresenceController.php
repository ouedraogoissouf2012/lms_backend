<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Services\Attendances\Presence\ReglagesDeLaPresence;

/**
 * #1885 : `GET|PUT /api/lms/suivi/presence/reglages`, le seuil de présence de l'école de l'appelant (la part du temps
 * de la séance passée en visio pour être compté présent), réservé à son administration (`permission:suivi.reglages`).
 *
 * Sous `settings.presence`, de 1 à 100 ({@see ReglagesDeLaPresence}) ; journal `presence_settings_updated`. La
 * porte commune : {@see ReglagesDeLEcoleController}.
 */
final class ReglagesDeLaPresenceController extends ReglagesDeLEcoleController
{
    protected function section(): string
    {
        return ReglagesDeLaPresence::class;
    }

    protected function journal(): string
    {
        return 'presence_settings_updated';
    }
}
