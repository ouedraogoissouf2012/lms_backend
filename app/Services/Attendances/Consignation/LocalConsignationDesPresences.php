<?php

declare(strict_types=1);

namespace App\Services\Attendances\Consignation;

use App\Enums\AttendanceOrigin;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Services\Attendances\LigneSansConnexion;
use App\Services\Attendances\Presence\CalculDeLaClasse;
use App\Services\Attendances\Presence\PresencesDeLaClasse;
use App\Services\Seances\ParticipantsDeSeanceLocale;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * École créée depuis le LMS (#1885 lot 2) : à la finalisation, chaque élève ACTIF de la classe SANS marque reçoit la
 * marque calculée ({@see PresencesDeLaClasse}), origine `visio`, sans auteur.
 *
 * - **Une marque existante n'est jamais touchée** : la marque de l'appel l'emporte (`PresenceRetenue`).
 * - Un élève jamais connecté reçoit une ligne de statut visio NUL, marquée absent : sans elle, `PresenceRetenue` ne
 *   compte rien pour lui, ni présent ni absent.
 * - Une justification validée plus tard rend l'absence « Excusé » : la règle existante (`DecisionSurJustificatif`).
 * - **Une fois** : `seances.presences_consignees_at` est posé dans la MÊME transaction que les marques, sous le
 *   verrou de la séance. Une seconde passe, concurrente ou non, n'écrit rien.
 * - Un calcul provisoire n'est jamais écrit : la séance est reprise à la passe suivante, la date reste nulle.
 */
final class LocalConsignationDesPresences implements ConsignationDesPresences
{
    public function __construct(
        private readonly PresencesDeLaClasse $presences,
        private readonly ParticipantsDeSeanceLocale $participants,
        private readonly ConnectionInterface $db,
    ) {}

    public function consigner(Seance $seance): int
    {
        // `transaction()` rend `mixed` : le compte remonte par référence, typé ici.
        $ecrites = 0;
        $this->db->transaction(function () use ($seance, &$ecrites): void {
            $ecrites = $this->consignerSousVerrou($seance);
        });

        return $ecrites;
    }

    private function consignerSousVerrou(Seance $seance): int
    {
        // Un job n'entre pas le tenant : la séance est relue bornée à SON école, sous verrou.
        $verrouillee = Seance::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)
            ->whereKey($seance->getKey())->lockForUpdate()->first();
        if (! $verrouillee instanceof Seance || $verrouillee->presences_consignees_at !== null) {
            return 0;
        }
        $maintenant = now();
        $lignes = $this->lignes($verrouillee);
        $calcul = $this->presences->de($verrouillee, $lignes, $maintenant);
        if ($calcul?->provisoire === true) {
            return 0;
        }
        $ecrites = $calcul === null ? 0 : $this->marquer($verrouillee, $calcul, $lignes);
        $verrouillee->forceFill(['presences_consignees_at' => $maintenant])->save();

        return $ecrites;
    }

    /** @param  Collection<int, ESBTPAttendance>  $lignes  par compte */
    private function marquer(Seance $seance, CalculDeLaClasse $calcul, Collection $lignes): int
    {
        $ecrites = 0;
        foreach ($this->participants->de($seance)['eleves'] as $eleve) {
            $ligne = $lignes->get($eleve->id) ?? LigneSansConnexion::de($seance, $eleve);
            if ($ligne->mark !== null) {
                continue;
            }
            $ligne->forceFill([
                'mark' => $calcul->de($eleve->id)->marque,
                'origin' => AttendanceOrigin::Visio,
                'delegated_by_id' => null,
                'delegated_at' => null,
            ])->save();
            $ecrites++;
        }

        return $ecrites;
    }

    /** @return Collection<int, ESBTPAttendance> les lignes de la séance, par compte */
    private function lignes(Seance $seance): Collection
    {
        return ESBTPAttendance::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)
            ->where('seance_id', $seance->id)
            ->get()->keyBy('user_id');
    }
}
