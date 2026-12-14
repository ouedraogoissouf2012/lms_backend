<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * #1888 — reprise des deux séances restées « active » avec une fin posée (mesure M1 en lecture seule, prod, 14/12).
 *
 * - Séance 6 : fin 09:39:49 AVANT le début 09:39:58 (un redémarrage gardait l'ancienne fin). Sa fin devient la
 *   dernière sortie postérieure au début (`esbtp_attendance.left_at`, 09:56:05 mesuré), ou le début s'il n'y en a
 *   aucune.
 * - Séance 11 : fin 11:45:27 après le début 10:48:00 (la fermeture automatique ne posait pas le statut) : seul le
 *   statut change.
 *
 * Les deux passent à `terminee`, inactives. `presences_consignees_at` n'est PAS touché : la migration de #1898 l'a déjà
 * posé (01:04:56, sans écrire aucune marque), et elles restent marquées consignées. Aucune autre colonne ne change.
 *
 * **Liste fermée** des ids mesurés, et seulement s'ils sont ENCORE dans l'état fautif (« active » avec une fin) : sur
 * une autre base, un id qui ne l'est pas n'est pas touché ; rejouée, la migration ne change rien. Pas de `down()` qui
 * défasse : remettre une séance « active » avec une fin avant son début recréerait le défaut.
 */
return new class extends Migration
{
    /** Les ids mesurés en prod (M1). */
    private const SEANCES = [6, 11];

    public function up(): void
    {
        foreach (self::SEANCES as $id) {
            $seance = DB::table('seances')->where('id', $id)
                ->where('visio_status', 'active')->whereNotNull('visio_ended_at')
                ->first(['visio_started_at', 'visio_ended_at']);
            if ($seance === null) {
                continue;
            }

            DB::table('seances')->where('id', $id)->update([
                'visio_status' => 'terminee',
                'visio_active' => false,
                'visio_ended_at' => $this->fin($id, $seance->visio_started_at, $seance->visio_ended_at),
            ]);
        }
    }

    public function down(): void
    {
        // Rien : voir le bloc de tête.
    }

    /** La fin, jamais avant le début : la dernière sortie d'après le début, sinon le début. */
    private function fin(int $id, ?string $debut, string $fin): string
    {
        if ($debut === null || Carbon::parse($fin)->greaterThanOrEqualTo(Carbon::parse($debut))) {
            return $fin;
        }

        $sortie = DB::table('esbtp_attendance')->where('seance_id', $id)->where('left_at', '>=', $debut)->max('left_at');

        return is_string($sortie) ? $sortie : $debut;
    }
};
