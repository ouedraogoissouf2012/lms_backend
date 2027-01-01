<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\AttendanceMark;
use App\Enums\EtatDuRappel;
use App\Models\EnvoiDeRappel;
use App\Models\Seance;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * frontend_lms#913 (F4a) : ce que les chiffres des séances lisent, pour les élèves de la classe et les séances
 * chiffrées, chaque fait en UNE requête, quel que soit le nombre de séances ou d'élèves. Jamais un compte hors de la
 * classe (l'enseignant, un élève d'une autre classe), jamais une autre école : chaque lecture est bornée à l'école
 * et aux élèves.
 *
 * - `marques` : la marque retenue ({@see PresencesDeLEleve::marquesDesEleves()}) ; `null` en école KLASSCI.
 * - `connectes` : les élèves dont la ligne de visio est `connected` (la règle de
 *   {@see Seance::scopeWithConnectedParticipantsCount()}), pour les séances en direct.
 * - `ouvertures` : la première ouverture de chaque chapitre (`chapter_progress.created_at`, la définition d'« ouvert »
 *   du décrochage).
 * - `envois` : les rappels à l'état envoyé ; `coupes` : les élèves qui ont coupé leurs rappels, aujourd'hui.
 */
final readonly class FaitsDesSeances
{
    /**
     * @param  array<int, array<int, AttendanceMark>>|null  $marques  par séance puis élève
     * @param  array<int, int>  $connectes  par séance
     * @param  array<int, array<int, string>>  $ouvertures  instant ISO par chapitre puis élève
     * @param  array<int, list<array{eleve: int, palier: int, le: string}>>  $envois  par séance
     */
    private function __construct(
        public ?array $marques,
        public array $connectes,
        public array $ouvertures,
        public array $envois,
        public int $coupes,
    ) {}

    /**
     * @param  list<int>  $eleves
     * @param  list<int>  $seances  ids locaux des séances chiffrées
     * @param  list<int>  $enDirect  parmi elles, celles en direct
     * @param  list<int>  $chapitres  ceux des enregistrements disponibles
     */
    public static function lire(int $ecole, array $eleves, array $seances, array $enDirect, array $chapitres, PresencesDeLEleve $presences, PreferencesDeRappel $preferences): self
    {
        return new self(
            $presences->marquesDesEleves($ecole, $eleves, $seances),
            self::connectes($ecole, $eleves, $enDirect),
            self::ouvertures($ecole, $eleves, $chapitres),
            self::envois($ecole, $eleves, $seances),
            count($preferences->coupesParmi($ecole, $eleves)),
        );
    }

    /**
     * @param  list<int>  $eleves
     * @param  list<int>  $seances
     * @return array<int, int>
     */
    private static function connectes(int $ecole, array $eleves, array $seances): array
    {
        if ($eleves === [] || $seances === []) {
            return [];
        }

        $comptes = DB::table('esbtp_attendance')
            ->where('institution_id', $ecole)
            ->whereIn('seance_id', $seances)
            ->whereIn('user_id', $eleves)
            ->where('status', 'connected')
            ->groupBy('seance_id')
            ->selectRaw('seance_id, count(distinct user_id) as connectes')
            ->pluck('connectes', 'seance_id');

        return Entiers::parCle($comptes->all());
    }

    /**
     * @param  list<int>  $eleves
     * @param  list<int>  $chapitres
     * @return array<int, array<int, string>>
     */
    private static function ouvertures(int $ecole, array $eleves, array $chapitres): array
    {
        $ouvertures = [];
        if ($eleves === [] || $chapitres === []) {
            return $ouvertures;
        }

        $lignes = DB::table('chapter_progress')
            ->where('institution_id', $ecole)
            ->whereIn('chapter_id', $chapitres)
            ->whereIn('user_id', $eleves)
            ->get(['chapter_id', 'user_id', 'created_at']);
        foreach ($lignes as $ligne) {
            if (is_numeric($ligne->chapter_id) && is_numeric($ligne->user_id) && is_string($ligne->created_at)) {
                $ouvertures[(int) $ligne->chapter_id][(int) $ligne->user_id] = CarbonImmutable::parse($ligne->created_at, 'UTC')->utc()->toIso8601String();
            }
        }

        return $ouvertures;
    }

    /**
     * @param  list<int>  $eleves
     * @param  list<int>  $seances
     * @return array<int, list<array{eleve: int, palier: int, le: string}>>
     */
    private static function envois(int $ecole, array $eleves, array $seances): array
    {
        $envois = [];
        if ($eleves === [] || $seances === []) {
            return $envois;
        }

        $lignes = EnvoiDeRappel::query()->withoutGlobalScope('institution')
            ->where('institution_id', $ecole)
            ->whereIn('seance_id', $seances)
            ->whereIn('user_id', $eleves)
            ->where('etat', EtatDuRappel::Envoye->value)
            ->orderBy('id')
            ->get(['seance_id', 'user_id', 'palier_minutes', 'updated_at']);
        foreach ($lignes as $envoi) {
            $le = $envoi->updated_at;
            if ($le !== null) {
                $envois[$envoi->seance_id][] = ['eleve' => $envoi->user_id, 'palier' => $envoi->palier_minutes, 'le' => CarbonImmutable::instance($le)->utc()->toIso8601String()];
            }
        }

        return $envois;
    }
}
