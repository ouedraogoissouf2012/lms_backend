<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\SeanceRecordingStatus;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\SeanceRecordingIntervenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Visio\StatutDeModerateur;

/**
 * #1926 — la gestion qui a accordé sa Captation reste modératrice, donc peut parler pendant l'enregistrement : elle en
 * est consignée INTERVENANTE. Ses retraits de Diffusion ou de Réutilisation comptent alors comme ceux d'un
 * intervenant ({@see ReglesDesEnregistrements}, #1922), comme la décision du user le demande.
 *
 * Deux moments : au démarrage de l'enregistrement, pour la gestion déjà connectée ; à l'entrée (`join`) pendant un
 * enregistrement. La gestion sans Captation n'est jamais consignée : elle entre en `member` et reste coupée. Un
 * apprenant n'est consigné que par « Donner la parole » ({@see IntervenantsDeLEnregistrement}).
 */
final class GestionIntervenante
{
    public function __construct(
        private readonly StatutDeModerateur $statut,
        private readonly AuditLogger $audit,
    ) {}

    /** Au démarrage : chaque compte de la gestion connecté à la visio, avec sa Captation. */
    public function auDemarrage(Seance $seance, SeanceRecording $enregistrement): void
    {
        $connectes = ESBTPAttendance::query()
            ->where('seance_id', $seance->id)
            ->where('status', 'connected')
            ->pluck('user_id')
            ->all();

        $comptes = User::query()
            ->where('institution_id', $seance->institution_id)
            ->whereIn('id', $connectes)
            ->get();

        foreach ($comptes as $compte) {
            if ($this->statut->gestionEntendue($seance, $compte)) {
                $this->consigner($enregistrement, $compte);
            }
        }
    }

    /** À l'entrée : la gestion avec sa Captation, si un enregistrement est en cours. */
    public function aLEntree(Seance $seance, User $compte): void
    {
        if (! $this->statut->gestionEntendue($seance, $compte)) {
            return;
        }

        $enCours = SeanceRecording::query()
            ->where('seance_id', $seance->id)
            ->where('status', SeanceRecordingStatus::Recording->value)
            ->latest('id')
            ->first();

        if ($enCours !== null) {
            $this->consigner($enCours, $compte);
        }
    }

    /** Personne ne lui a donné la parole : `granted_by_user_id` reste nul, l'audit dit pourquoi. */
    private function consigner(SeanceRecording $enregistrement, User $compte): void
    {
        $intervenant = SeanceRecordingIntervenant::query()->createOrFirst(
            ['seance_recording_id' => $enregistrement->id, 'user_id' => $compte->id],
            ['institution_id' => $enregistrement->institution_id, 'granted_by_user_id' => null],
        );

        if ($intervenant->wasRecentlyCreated) {
            $this->audit->logSecurityEvent('visio_recording_floor', $enregistrement, [
                'seance_id' => $enregistrement->seance_id,
                'intervenant_id' => $compte->id,
                'origine' => 'gestion_avec_captation',
            ]);
        }
    }
}
