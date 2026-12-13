<?php

declare(strict_types=1);

namespace App\Services\Attendances\Appel;

use App\Enums\AttendanceMark;
use App\Enums\AttendanceOrigin;
use App\Exceptions\BusinessException;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Models\User;
use App\Services\Attendances\LigneSansConnexion;
use App\Services\Attendances\Presence\CalculDeLaClasse;
use App\Services\Attendances\Presence\PresencesDeLaClasse;
use App\Services\Attendances\Presence\ReglagesDeLaPresence;
use App\Services\Audit\AuditLogger;
use App\Services\Seances\LocalSeanceDesignee;
use App\Services\Seances\ParticipantsDeSeanceLocale;
use App\Services\Visio\VisioActorAuthorization;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * L'appel d'une séance d'une école autonome (#1649, ARRÊT 1 validé le 27/11).
 *
 * - Qui : la règle de la modification, {@see VisioActorAuthorization::canManage()} (l'auteur, ou la gestion).
 * - Qui est appelé : les élèves ACTIFS de la classe de la séance ({@see ParticipantsDeSeanceLocale}), une seule
 *   règle déjà lue par le détail. Un autre élève : 422, et rien n'est écrit (une transaction pour le lot).
 * - Quand : dès le DÉBUT de la séance ; l'historique reste corrigeable.
 * - Quoi : la marque (#717), son origine `delegated`, qui l'a posée et quand. La ligne visio d'un élève connecté
 *   garde son statut ; une ligne créée par l'appel a un statut visio NUL, jamais « connecté » (`PresenceRetenue`).
 * - Chaque CORRECTION d'une marque est auditée : qui, quand, avant, après.
 * - #1885 lot 2 : la lecture rend la présence calculée de chaque élève et le seuil de l'école
 *   ({@see PresencesDeLaClasse}), sans rien écrire. À l'écriture, l'ORIGINE est décidée ici, jamais par l'écran :
 *   `visio` quand la marque reçue égale le calcul NON provisoire du moment, sinon `delegated`. Une marque validée
 *   telle que calculée et une marque corrigée se distinguent donc sur la ligne.
 */
final class LocalSaisieDeLAppel implements SaisieDeLAppel
{
    public const NON_COMMENCEE = 'seance_not_started';

    public const HORS_SEANCE = 'student_not_in_seance';

    public function __construct(
        private readonly LocalSeanceDesignee $seances,
        private readonly VisioActorAuthorization $acteurs,
        private readonly ParticipantsDeSeanceLocale $participants,
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly PresencesDeLaClasse $presences,
    ) {}

    public function lire(int $seanceId, User $acteur): array
    {
        $seance = $this->seanceGeree($seanceId, $acteur);
        $eleves = $this->eleves($seance);
        $lignes = $this->lignes($seance)->get()->keyBy('user_id');
        $calcul = $this->presences->de($seance, $lignes, now());

        return [
            'seance_id' => (int) $seance->id,
            'seuil_presence' => $calcul?->seuil ?? ReglagesDeLaPresence::deLEcole($seance->institution_id)->seuilPourcentage,
            'eleves' => array_map(static function (User $eleve) use ($lignes, $calcul): array {
                $ligne = $lignes->get($eleve->id);

                return [
                    'user_id' => $eleve->id,
                    'nom' => (string) $eleve->name,
                    'mark' => $ligne?->mark?->value,
                    'origin' => $ligne?->origin?->value,
                    'delegated_at' => $ligne?->delegated_at?->toIso8601String(),
                    // front#719 : la connexion visio, à côté de la marque ; nulle sans visio.
                    'presence_visio' => $ligne?->status,
                    // #1885 lot 2 : le calcul, montré ; `null` sans visio démarrée.
                    'presence_calculee' => $calcul?->enTableau($eleve->id),
                ];
            }, $eleves),
        ];
    }

    public function saisir(int $seanceId, User $acteur, array $marques): void
    {
        $seance = $this->seanceGeree($seanceId, $acteur);
        if (! $this->commencee($seance)) {
            throw new BusinessException('L\'appel s\'ouvre au début de la séance.', 409, null, self::NON_COMMENCEE);
        }
        $eleves = [];
        foreach ($this->eleves($seance) as $eleve) {
            $eleves[$eleve->id] = $eleve;
        }
        foreach ($marques as $marque) {
            if (! isset($eleves[$marque['user_id']])) {
                throw new BusinessException('Cet élève n\'est pas un élève actif de la classe de la séance.', 422, null, self::HORS_SEANCE);
            }
        }

        $calcul = $this->presences->de($seance, $this->lignes($seance)->get(), now());
        $calculClos = $calcul?->provisoire === false ? $calcul : null;
        $this->db->transaction(function () use ($seance, $acteur, $marques, $eleves, $calculClos): void {
            foreach ($marques as $marque) {
                $this->marquer($seance, $eleves[$marque['user_id']], $marque['mark'], $acteur, $calculClos);
            }
        });
    }

    private function marquer(Seance $seance, User $eleve, AttendanceMark $marque, User $acteur, ?CalculDeLaClasse $calcul): void
    {
        $ligne = $this->lignes($seance)->where('user_id', $eleve->id)->first()
            ?? LigneSansConnexion::de($seance, $eleve);
        $avant = $ligne->exists && $ligne->mark !== null ? $this->etat($ligne) : null;

        $ligne->fill([
            'mark' => $marque,
            'origin' => $calcul?->de($eleve->id)->marque === $marque ? AttendanceOrigin::Visio : AttendanceOrigin::Delegated,
            'delegated_by_id' => $acteur->id,
            'delegated_at' => now(),
        ])->save();

        if ($avant !== null && $avant['mark'] !== $marque->value) {
            $this->audit->logModelEvent('update', $ligne, $avant, $this->etat($ligne));
        }
    }

    /** @return array{mark: ?string, origin: ?string, delegated_by_id: ?int} */
    private function etat(ESBTPAttendance $ligne): array
    {
        return [
            'mark' => $ligne->mark?->value,
            'origin' => $ligne->origin?->value,
            'delegated_by_id' => $ligne->delegated_by_id,
        ];
    }

    public function peutSaisir(Seance $seance, User $lecteur): bool
    {
        return $this->acteurs->canManage($seance, $lecteur) && $this->commencee($seance);
    }

    /** L'appel s'ouvre au début de la séance : avant, il n'y a rien à constater. */
    private function commencee(Seance $seance): bool
    {
        return $seance->date_seance !== null && ! Carbon::parse($seance->date_seance)->isAfter(now());
    }

    /** @throws BusinessException 404 hors de l'école, 403 hors de l'auteur et de la gestion */
    private function seanceGeree(int $seanceId, User $acteur): Seance
    {
        $seance = $this->seances->pour($seanceId, $acteur);
        if (! $seance instanceof Seance) {
            throw new BusinessException('Séance non trouvée', 404);
        }
        if (! $this->acteurs->canManage($seance, $acteur)) {
            throw new BusinessException('Vous ne pouvez pas saisir l\'appel de cette séance.', 403);
        }

        return $seance;
    }

    /** @return list<User> par nom, puis par id : un ordre stable pour l'écran */
    private function eleves(Seance $seance): array
    {
        $eleves = $this->participants->de($seance)['eleves'];
        usort($eleves, static fn (User $a, User $b): int => [(string) $a->name, $a->id] <=> [(string) $b->name, $b->id]);

        return $eleves;
    }

    /** @return Builder<ESBTPAttendance> */
    private function lignes(Seance $seance): Builder
    {
        return ESBTPAttendance::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)
            ->where('seance_id', $seance->id);
    }
}
