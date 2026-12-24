<?php

declare(strict_types=1);

use App\Models\SeanceRecording;
use App\Services\Seances\ResponsableDeSeance;
use App\Services\Visio\Recording\DiffusionDesEnregistrements;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #1917 — le LANCEUR d'un enregistrement : le compte qui l'a démarré, dont la case « Diffusion »
 * décide si les élèves revoient la vidéo ({@see DiffusionDesEnregistrements}).
 *
 * ## La reprise des enregistrements déjà faits
 *
 * Avant cette colonne, seul le journal d'audit gardait le lanceur (`visio_recording_start`, écrit
 * par `SeanceRecordingControlService::start`). La reprise le lit d'abord. Le journal est
 * fail-safe : une écriture a pu manquer. À défaut, le responsable de la séance
 * ({@see ResponsableDeSeance::idDe()} : `responsable_id`, sinon `created_by`), c'est-à-dire le seul
 * compte que `canControl` laissait démarrer une séance sans identité KLASSCI.
 *
 * Un enregistrement sans aucun des deux garde un lanceur nul : sa Diffusion ne peut pas se lire, et
 * la vidéo reste cachée aux élèves (déclaré dans l'ADR-1917-01).
 *
 * Rejouable : la colonne n'est créée qu'une fois, seules les lignes SANS lanceur sont lues. `down()`
 * retire la colonne.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seance_recordings', 'started_by_user_id')) {
            Schema::table('seance_recordings', static function (Blueprint $table): void {
                $table->foreignId('started_by_user_id')->nullable()->after('seance_id')
                    ->constrained('users')->nullOnDelete();
            });
        }

        $sansLanceur = DB::table('seance_recordings as r')
            ->join('seances as s', 's.id', '=', 'r.seance_id')
            ->whereNull('r.started_by_user_id')
            ->select(['r.id as id', 's.responsable_id as responsable', 's.created_by as auteur']);

        foreach ($sansLanceur->lazyById(500, 'r.id', 'id') as $ligne) {
            $lanceur = $this->duJournal((int) $ligne->id) ?? $ligne->responsable ?? $ligne->auteur;

            if (is_numeric($lanceur) && DB::table('users')->where('id', $lanceur)->exists()) {
                DB::table('seance_recordings')->where('id', $ligne->id)->whereNull('started_by_user_id')
                    ->update(['started_by_user_id' => (int) $lanceur]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('seance_recordings', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('started_by_user_id');
        });
    }

    /** L'acteur du premier démarrage journalisé de cet enregistrement. */
    private function duJournal(int $enregistrement): mixed
    {
        return DB::table('audit_logs')
            ->where('action', 'visio_recording_start')
            ->where('auditable_type', (new SeanceRecording)->getMorphClass())
            ->where('auditable_id', $enregistrement)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->value('user_id');
    }
};
