<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\SchoolRegistrationRequest;
use App\Services\SchoolRegistration\DemandesDOuvertureListees;
use Illuminate\Support\Arr;

/**
 * Une ligne de la liste des demandes d'ouverture d'école que lit le supradmin (#803, #1882).
 *
 * Une LISTE FERMÉE de champs ({@see DemandesDOuvertureListees::CHAMPS}), pour toutes les demandes, en attente ou
 * traitées. Les dates gardent la sérialisation du modèle, celle que la liste rendait avant #1882.
 *
 * #1882 ajoute `statut`, `decide_le`, `motif_refus` et `activation_envoi` ({@see EnvoiDuLienEnVue}) : l'écran
 * « Demandes traitées » (front#781) y lit la décision, sa date et l'état de l'envoi du lien.
 */
final class DemandeDOuvertureEnListe
{
    /** @return array<string, mixed> */
    public static function de(SchoolRegistrationRequest $demande): array
    {
        $ligne = Arr::only($demande->attributesToArray(), DemandesDOuvertureListees::CHAMPS);
        $ligne['activation_envoi'] = EnvoiDuLienEnVue::de($demande->jetonDActivation);

        return $ligne;
    }
}
