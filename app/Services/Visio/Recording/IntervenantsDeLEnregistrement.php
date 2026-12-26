<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\ConsentPurpose;
use App\Enums\SeanceRecordingStatus;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\SeanceRecordingIntervenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Visio\StatutDeModerateur;
use App\Services\Visio\VisioActorAuthorization;

/**
 * #1917, PR-3 — un apprenant peut être ENTENDU dans l'enregistrement s'il a consenti (décision du user).
 *
 * Pendant l'enregistrement, les micros des apprenants sont coupés d'office par le client du modérateur
 * (modération audio de Jitsi). Le modérateur ne rend la parole qu'à un apprenant qui a accordé sa
 * Captation ET sa Diffusion : ce service le vérifie et consigne l'apprenant comme INTERVENANT de
 * l'enregistrement. Ses retraits ultérieurs comptent alors comme ceux du lanceur
 * ({@see ReglesDesEnregistrements}).
 *
 * Le modérateur est celui du jeton de la salle ({@see StatutDeModerateur}, #1926) : l'enseignant de la séance, ou
 * la gestion qui a accordé sa Captation. Lui seul donne la parole ; la liste reste lisible par toute la gestion
 * ({@see VisioActorAuthorization::canManage()}). Un « présent » est un apprenant connecté à la visio
 * (`esbtp_attendance.status = connected`, observateurs exclus).
 */
final class IntervenantsDeLEnregistrement
{
    public function __construct(
        private readonly VisioActorAuthorization $autorisation,
        private readonly RecordingConsentGuard $consents,
        private readonly AuditLogger $audit,
        private readonly StatutDeModerateur $statut,
    ) {}

    /**
     * La Captation et la Diffusion de chaque apprenant présent, pour le modérateur.
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function liste(int $seanceId, User $moderateur): array
    {
        $seance = $this->seance($seanceId);
        $refus = $this->refusDuModerateur($seance, $moderateur);
        if ($refus !== null || $seance === null) {
            return $refus ?? self::refus(404, 'Seance non trouvee', 'seance_introuvable');
        }

        $enCours = $this->enregistrementEnCours($seance);
        $entendus = $enCours === null ? [] : SeanceRecordingIntervenant::query()
            ->where('seance_recording_id', $enCours->id)
            ->pluck('user_id')
            ->all();

        $apprenants = [];
        foreach ($this->presents($seance) as $apprenant) {
            $captation = $this->accorde($apprenant, ConsentPurpose::Capture, $seance);
            $diffusion = $this->accorde($apprenant, ConsentPurpose::Diffusion, $seance);
            $apprenants[] = [
                'user_id' => $apprenant->id,
                'nom' => $apprenant->name,
                'captation' => $captation,
                'diffusion' => $diffusion,
                'peut_parler' => $captation && $diffusion,
                'a_eu_la_parole' => in_array($apprenant->id, $entendus, true),
            ];
        }

        return ['status' => 200, 'payload' => ['success' => true, 'data' => [
            'enregistrement_en_cours' => $enCours !== null,
            'apprenants' => $apprenants,
        ]]];
    }

    /**
     * Les apprenants présents qui peuvent parler (Captation ET Diffusion), servis avec le statut de
     * l'enregistrement (PR-5). Au seul modérateur : `null` pour tout autre lecteur, qui ne lit pas le
     * consentement de ses camarades.
     *
     * @return list<int>|null
     */
    public function pouvantParler(Seance $seance, User $lecteur): ?array
    {
        if (! $this->autorisation->canManage($seance, $lecteur)) {
            return null;
        }

        $comptes = [];
        foreach ($this->presents($seance) as $apprenant) {
            if ($this->refusDuConsentement($apprenant, $seance) === null) {
                $comptes[] = $apprenant->id;
            }
        }

        return $comptes;
    }

    /**
     * Le modérateur rend la parole à un apprenant pendant l'enregistrement.
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function donnerLaParole(int $seanceId, User $moderateur, int $apprenantId): array
    {
        $seance = $this->seance($seanceId);
        $refus = $this->refusDuModerateur($seance, $moderateur);
        if ($refus !== null || $seance === null) {
            return $refus ?? self::refus(404, 'Seance non trouvee', 'seance_introuvable');
        }

        // #1926 : donner la parole est un pouvoir de moderation ; il suit le statut du claim `moderator`.
        if (! $this->statut->modere($seance, $moderateur)) {
            return self::refus(403, 'Sans votre Captation, vous ne moderez pas la salle : vous ne pouvez pas donner la parole.', 'moderateur_sans_captation');
        }

        $enCours = $this->enregistrementEnCours($seance);
        if ($enCours === null) {
            return self::refus(409, 'Aucun enregistrement n est en cours.', 'aucun_enregistrement_en_cours');
        }

        $apprenant = $this->presents($seance, $apprenantId)[0] ?? null;
        $refus = $apprenant === null
            ? self::refus(422, 'Cet apprenant n est pas dans la visio.', 'hors_de_la_visio')
            : $this->refusDuConsentement($apprenant, $seance);
        if ($refus !== null || $apprenant === null) {
            return $refus ?? self::refus(422, 'Cet apprenant n est pas dans la visio.', 'hors_de_la_visio');
        }

        return $this->consigner($enCours, $apprenant, $moderateur);
    }

    /** @return array{status:int, payload: array<string, mixed>} */
    private function consigner(SeanceRecording $enCours, User $apprenant, User $moderateur): array
    {
        $intervenant = SeanceRecordingIntervenant::query()->createOrFirst(
            ['seance_recording_id' => $enCours->id, 'user_id' => $apprenant->id],
            ['institution_id' => $enCours->institution_id, 'granted_by_user_id' => $moderateur->id],
        );

        if ($intervenant->wasRecentlyCreated) {
            $this->audit->logSecurityEvent('visio_recording_floor', $enCours, [
                'seance_id' => $enCours->seance_id,
                'intervenant_id' => $apprenant->id,
            ]);
        }

        return ['status' => $intervenant->wasRecentlyCreated ? 201 : 200, 'payload' => ['success' => true, 'data' => [
            'intervenant' => ['user_id' => $apprenant->id, 'seance_recording_id' => $enCours->id],
        ]]];
    }

    /** @return array{status:int, payload: array<string, mixed>}|null */
    private function refusDuConsentement(User $apprenant, Seance $seance): ?array
    {
        if (! $this->accorde($apprenant, ConsentPurpose::Capture, $seance)) {
            return self::refus(422, 'Cet apprenant n a pas accorde la captation.', 'captation_absente');
        }

        return $this->accorde($apprenant, ConsentPurpose::Diffusion, $seance)
            ? null
            : self::refus(422, 'Cet apprenant n a pas accorde la diffusion.', 'diffusion_absente');
    }

    /** @return array{status:int, payload: array<string, mixed>}|null */
    private function refusDuModerateur(?Seance $seance, User $moderateur): ?array
    {
        if ($seance === null) {
            return self::refus(404, 'Seance non trouvee', 'seance_introuvable');
        }

        return $this->autorisation->canManage($seance, $moderateur)
            ? null
            : ['status' => 403, 'payload' => VisioActorAuthorization::managementRefusal()];
    }

    /**
     * Les apprenants connectés à la visio de la séance, de son établissement ; un seul si `$compte` est donné.
     *
     * @return list<User>
     */
    private function presents(Seance $seance, ?int $compte = null): array
    {
        $connexions = ESBTPAttendance::query()
            ->where('seance_id', $seance->id)
            ->where('status', 'connected')
            ->where('is_observer', false);
        if ($compte !== null) {
            $connexions->where('user_id', $compte);
        }
        $connectes = $connexions->pluck('user_id')->all();

        return array_values(User::query()
            ->where('institution_id', $seance->institution_id)
            ->whereIn('id', $connectes)
            ->orderBy('name')
            ->get()
            ->filter(static fn (User $compte): bool => $compte->isStudent())
            ->all());
    }

    private function accorde(User $apprenant, ConsentPurpose $finalite, Seance $seance): bool
    {
        return $this->consents->grantedAt($apprenant, $finalite, $seance);
    }

    private function enregistrementEnCours(Seance $seance): ?SeanceRecording
    {
        return SeanceRecording::query()
            ->where('seance_id', $seance->id)
            ->where('status', SeanceRecordingStatus::Recording->value)
            ->latest('id')
            ->first();
    }

    private function seance(int $seanceId): ?Seance
    {
        return Seance::query()->find($seanceId)
            ?? Seance::query()->where('klassci_seance_id', $seanceId)->first();
    }

    /** @return array{status:int, payload: array<string, mixed>} */
    private static function refus(int $status, string $message, string $raison): array
    {
        return ['status' => $status, 'payload' => ['success' => false, 'message' => $message, 'reason' => $raison]];
    }
}
