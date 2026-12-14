<?php

declare(strict_types=1);

namespace App\Services\Visio\Lifecycle;

use App\Models\Seance;
use App\Models\User;
use App\Services\Seances\AutoClose\SeanceClosingService;
use Carbon\CarbonInterface;

/**
 * #1888 — le SEUL point qui écrit la fin d'une visio : la fin manuelle ({@see VisioSessionService::end()}) et la
 * fermeture automatique ({@see SeanceClosingService}) l'appellent toutes deux.
 *
 * La visio passe à `terminee`, inactive. Sa fin n'est jamais avant son début : une fin antérieure est ramenée au
 * début (durée nulle), et la base de présence retombe alors sur la séance prévue (`BaseDeLaSeance::de`).
 *
 * Avant, la fermeture automatique ne posait pas le statut : la séance restait « active » pour toujours, car le job
 * ne relit que les séances sans fin (mesuré en prod le 14/12 : séances 6 et 11).
 */
final class FinDeLaVisio
{
    public function terminer(Seance $seance, CarbonInterface $fin, ?User $par = null): void
    {
        $debut = $seance->visio_started_at;

        $seance->forceFill([
            'visio_status' => 'terminee',
            'visio_active' => false,
            'visio_ended_at' => $debut !== null && $fin->lessThan($debut) ? $debut->copy() : $fin,
        ] + ($par === null ? [] : ['updated_by' => $par->id]))->save();
    }
}
