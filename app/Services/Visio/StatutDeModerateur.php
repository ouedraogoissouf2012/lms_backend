<?php

declare(strict_types=1);

namespace App\Services\Visio;

use App\Enums\ConsentPurpose;
use App\Models\Seance;
use App\Models\User;
use App\Services\Visio\Recording\RecordingConsentGuard;

/**
 * La SEULE source du statut de modérateur d'une salle : le claim `context.user.moderator` du jeton et
 * `is_moderator` de la réponse de `join` (front#903) la lisent tous deux.
 *
 * #1926 (décision du user, 24/12) : la gestion est traitée comme un apprenant. Elle ne modère qu'avec sa Captation ;
 * sans elle, elle entre en `member`, et la modération des micros que le client de l'enseignant active pendant
 * l'enregistrement la coupe comme un apprenant. Rien d'autre ne le permet : un modérateur se rallume toujours
 * (jicofo `stable/jitsi-meet_11146`, JitsiMeetConferenceImpl.java:1647-1652), et l'API IFrame ne retire jamais le rôle.
 * Depuis #1884, le rôle ne vient que du jeton (docs/ops/visio-roles.md).
 *
 * LIMITE DÉCLARÉE : la Captation est lue à l'entrée. Un changement en cours de séance prend effet à l'entrée suivante.
 *
 * Le reste des droits de la gestion (valider, terminer, lire l'enregistrement) suit toujours
 * {@see VisioActorAuthorization::canManage()}.
 */
final class StatutDeModerateur
{
    public function __construct(
        private readonly VisioActorAuthorization $autorisation,
        private readonly RecordingConsentGuard $consents,
    ) {}

    /** L'enseignant propriétaire, ou la gestion de l'établissement qui a accordé sa Captation. */
    public function modere(Seance $seance, User $compte): bool
    {
        if (! $this->autorisation->canManage($seance, $compte)) {
            return false;
        }

        return $this->autorisation->teacherOwns($seance, $compte)
            || $this->consents->grantedAt($compte, ConsentPurpose::Capture, $seance)
            || $compte->isManager();
    }

    /** La gestion qui modère par sa Captation : celle qui peut parler pendant l'enregistrement (#1926). */
    public function gestionEntendue(Seance $seance, User $compte): bool
    {
        return $compte->isManager() && $this->modere($seance, $compte);
    }
}
