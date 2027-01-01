<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Models\Seance;
use App\Services\Visio\Lifecycle\OuvertureDeLaVisio;
use Carbon\Carbon;

/**
 * Une séance de la table `seances`, dans la forme que lisent le calendrier et
 * les écrans Séances et Visio : structures plate ET imbriquée, pour les deux
 * générations de vues.
 *
 * Écrite une fois pour les deux sources : le chemin du gestionnaire d'une
 * école créée depuis KLASSCI ({@see ManagerSeancesLocalFetcher}) et la source
 * locale ({@see LocalSeancesListReader}). Seuls les identifiants diffèrent :
 * ils viennent de {@see SeanceIdentite}.
 */
final class SeanceCalendarProjection
{
    /**
     * Durée SUPPOSÉE d'une séance dont la fin n'est pas connue, non mesurée : une
     * séance locale n'en a pas (`fin_seance` nulle), et le calendrier en exige une
     * (D119). Une séance KLASSCI garde sa fin réelle dans `fin_seance`.
     */
    public const DUREE_SUPPOSEE_HEURES = 2;

    /** @return array<string, mixed> */
    public function project(Seance $seance, SeanceIdentite $identite): array
    {
        $start = $seance->date_seance ? Carbon::parse($seance->date_seance)->copy() : null;
        // La fin RÉELLE si la ligne la garde (`fin_seance`, programmation KLASSCI),
        // sinon la durée supposée.
        $reelle = $seance->fin_seance ? Carbon::parse($seance->fin_seance)->copy() : null;
        $end = $reelle ?? $start?->copy()->addHours(self::DUREE_SUPPOSEE_HEURES);
        $estimee = $reelle === null && $end !== null;
        $participantsCount = $seance->current_participants_count ?? 0;
        $startIso = $start?->toISOString();
        $endIso = $end?->toISOString();

        return [
            'id' => $identite->id,
            'klassci_seance_id' => $seance->klassci_seance_id,
            // Le titre de la LIGNE, dans les deux types d'école ; null s'il est absent
            // ou vide : rien n'est inventé, pas même le nom de la matière.
            'titre' => is_string($seance->titre) && $seance->titre !== '' ? $seance->titre : null,
            'type_seance' => $seance->type_seance?->value, // #1668 : la ligne, ou null
            'facultative' => $identite->facultative, // #913 : selon le type d'école (SeanceIdentite)
            'date_seance' => $start?->format('Y-m-d'),
            'date_debut' => $startIso,
            'date_fin' => $endIso,
            'heure_debut' => $start?->format('H:i'),
            'heure_fin' => $end?->format('H:i'),
            // Le seul lieu qui pose une fin ESTIMÉE : elle le dit, au client.
            'heure_fin_estimee' => $estimee,
            'salle' => null,
            'programmation' => [
                'date' => $start?->format('Y-m-d'),
                'heure_debut' => $startIso,
                'heure_fin' => $endIso,
                'heure_fin_estimee' => $estimee,
                'salle' => null,
            ],
            'matiere' => $this->matiereBlock($identite),
            'classe' => $this->classeBlock($identite),
            'enseignant' => [
                'id' => $identite->enseignantId,
                'nom' => $identite->enseignantNom,
                'prenom' => '',
                // #1941 : le sens de `UserListPresenter` ; booléen pour la gestion d'une école autonome, sinon null.
                'activation_en_attente' => $identite->enseignantActivationEnAttente,
            ],
            'visio' => $this->visioBlock($seance, $participantsCount),
            'statut' => $seance->visio_status ?? 'programme',
        ] + $this->flatVisioFields($seance, $participantsCount);
    }

    /**
     * Champs visio « plats » à la racine (compat frontend legacy) —
     * doublonnent le sous-objet `visio` construit par visioBlock().
     *
     * @return array<string, mixed>
     */
    private function flatVisioFields(Seance $seance, int $participantsCount): array
    {
        return [
            'visio_enabled' => $seance->visio_enabled,
            'visio_type' => $seance->visio_type,
            'visio_room_id' => $seance->visio_room_id,
            'visio_active' => $seance->visio_active,
            'visio_status' => $seance->visio_status,
            'visio_started_at' => $seance->visio_started_at?->toISOString(),
            'visio_ended_at' => $seance->visio_ended_at?->toISOString(),
            'visio_participants_count' => $participantsCount,
            'visio_presences_arretees' => OuvertureDeLaVisio::presencesArretees($seance),
        ];
    }

    /** @return array<string, mixed> */
    private function matiereBlock(SeanceIdentite $identite): array
    {
        return [
            'id' => $identite->matiereId,
            'libelle' => $identite->matiereNom,
            'nom' => $identite->matiereNom,
            'code' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function classeBlock(SeanceIdentite $identite): array
    {
        return [
            'id' => $identite->classeId,
            'libelle' => $identite->classeNom,
            'nom' => $identite->classeNom,
            'name' => $identite->classeNom,
            'effectif' => $identite->classeEffectif,
        ];
    }

    /** @return array<string, mixed> */
    private function visioBlock(Seance $seance, int $participantsCount): array
    {
        return [
            'enabled' => $seance->visio_enabled,
            'active' => $seance->visio_active,
            'status' => $seance->visio_status,
            'room_id' => $seance->visio_room_id,
            'started_at' => $seance->visio_started_at?->toISOString(),
            'ended_at' => $seance->visio_ended_at?->toISOString(),
            'participants_count' => $participantsCount,
            'presences_arretees' => OuvertureDeLaVisio::presencesArretees($seance),
        ];
    }
}
