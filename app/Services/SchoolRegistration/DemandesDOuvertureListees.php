<?php

declare(strict_types=1);

namespace App\Services\SchoolRegistration;

use App\Enums\SchoolRequestStatus;
use App\Models\SchoolRegistrationRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Les demandes d'ouverture d'école d'un statut, page par page (#803, #1882).
 *
 * - `en_attente` : la file du supradmin, la plus ancienne d'abord. C'est l'ordre d'avant #1882.
 * - `validee`, `refusee` : la plus récemment tranchée d'abord. C'est ce que l'écran « Demandes traitées » relit
 *   après coup (front#781).
 *
 * Le jeton du lien est chargé avec la page (`with`) : une requête de plus par page, jamais une par ligne. Seuls
 * son identifiant et son envoi sont lus : l'empreinte ne quitte pas la base.
 *
 * PAGINÉE, et ce n'est pas du confort : la file est alimentée par un endpoint ANONYME. Un throttle borne le débit
 * d'entrée, pas le volume accumulé.
 */
final class DemandesDOuvertureListees
{
    /**
     * Les colonnes qu'une ligne montre, dans l'ordre où elles sortent : une LISTE FERMÉE. Rien d'autre ne sort,
     * ni `institution_id`, ni `decide_par_user_id`, ni `activation_token_id`.
     *
     * #1976 : `type_etablissement` et sa précision suivent le nom de l'école ; nuls pour une demande antérieure.
     */
    public const CHAMPS = [
        'id', 'nom_demandeur', 'email_demandeur', 'telephone_demandeur', 'nom_ecole', 'type_etablissement',
        'type_etablissement_precision', 'slug_souhaite', 'usage_prevu', 'created_at', 'statut', 'decide_le',
        'motif_refus',
    ];

    /** @return LengthAwarePaginator<int, SchoolRegistrationRequest> */
    public function page(SchoolRequestStatus $statut, int $parPage): LengthAwarePaginator
    {
        $requete = SchoolRegistrationRequest::query()
            ->where('statut', $statut->value)
            ->with('jetonDActivation:id,envoi,envoi_le');

        if ($statut === SchoolRequestStatus::EnAttente) {
            $requete->orderBy('created_at')->orderBy('id');
        } else {
            $requete->orderByDesc('decide_le')->orderByDesc('id');
        }

        return $requete->paginate($parPage, [...self::CHAMPS, 'activation_token_id']);
    }
}
