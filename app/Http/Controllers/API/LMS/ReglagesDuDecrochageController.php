<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Services\Suivi\Decrochage\ReglagesDuDecrochage;

/**
 * #1704 : `GET|PUT /api/lms/suivi/decrochage/reglages`, les seuils de l'alerte de décrochage de
 * l'école de l'appelant, réservés à son administration (`permission:suivi.reglages`).
 *
 * Les trois seuils, bornés par {@see ReglagesDuDecrochage::regles()}, sous `settings.decrochage` ;
 * journal `decrochage_settings_updated`. La porte commune : {@see ReglagesDeLEcoleController}.
 */
final class ReglagesDuDecrochageController extends ReglagesDeLEcoleController
{
    protected function section(): string
    {
        return ReglagesDuDecrochage::class;
    }

    protected function journal(): string
    {
        return 'decrochage_settings_updated';
    }
}
